<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Orders\CheckoutStock;
use App\Actions\Orders\CreateOnlineOrder;
use App\Actions\Orders\OnlineOrderWorkflow;
use App\Exceptions\DuplicateOnlineOrderSubmission;
use App\Exceptions\OnlineOrderRejected;
use App\Exceptions\OrderValidationFailed;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\OnlineOrderStoreRequest;
use App\Http\Requests\Admin\OnlineOrderUpdateRequest;
use App\Models\OnlineOrder;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Support\CatalogAvailability;
use App\Support\InquiryWhatsApp;
use App\Support\OnlineOrderMessages;
use App\Support\OnlineOrderTimeline;
use App\Support\Rupiah;
use App\Support\SearchMatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AdminOnlineOrderController extends Controller
{
    /** ADM-02: the three tabs on the list. The other filters stay reachable from the attention banners and old links. */
    public const TABS = ['active' => 'Aktif', 'completed' => 'Selesai', 'cancelled' => 'Dibatalkan'];

    public const FILTERS = [
        'active' => 'Aktif',
        'website' => 'Menunggu konfirmasi website',
        'awaiting_customer' => 'Menunggu customer',
        'needs_payment' => 'Perlu dibayar',
        'needs_shipping' => 'Perlu dikirim/diambil',
        'in_transit' => 'Dalam pengiriman',
        'completed' => 'Selesai',
        'cancelled' => 'Dibatalkan',
        'reimburse' => 'Talangan belum diganti',
        'issues' => 'Ada kendala',
        'keep' => 'Keep aktif',
        'refund' => 'Refund belum selesai',
        'reconcile' => 'Perlu rekonsiliasi',
        'all' => 'Semua',
    ];

    public function __construct(private readonly OnlineOrderWorkflow $workflow) {}

    public function index(Request $request)
    {
        $filter = array_key_exists((string) $request->query('status'), self::FILTERS) ? (string) $request->query('status') : 'active';
        $search = SearchMatcher::term($request->query('search'));
        $query = OnlineOrder::query()->with('items')->withCount(['issues as open_issues_count' => fn ($issues) => $issues->where('status', 'open')])->latest('id');

        // ADM-02: a search looks in every status, so a finished or cancelled order is found from any tab.
        match ($search !== '' ? 'all' : $filter) {
            'active' => $query->whereNotIn('stage', [OnlineOrder::STAGE_COMPLETED, OnlineOrder::STAGE_CANCELLED]),
            'website' => $query->where('lifecycle', 'draft'),
            'awaiting_customer' => $query->where('lifecycle', 'awaiting_customer'),
            'needs_payment' => $query->where('stage', OnlineOrder::STAGE_DETAILS_RECEIVED),
            'needs_shipping' => $query->where('stage', OnlineOrder::STAGE_PAID),
            'in_transit' => $query->where('stage', OnlineOrder::STAGE_SHIPPED),
            'reimburse' => $query->where('driver_funding', 'staff_advance')->whereNotNull('staff_advance_amount')->whereNull('staff_reimbursed_at'),
            'issues' => $query->whereHas('issues', fn ($issues) => $issues->where('status', 'open')),
            'keep' => $query->where('keep_status', 'active'),
            'refund' => $query->where('payment_status', 'refund_pending'),
            'reconcile' => $query->where('refund_status', 'needs_reconciliation'),
            'all' => null,
            default => $query->where('stage', $filter),
        };
        if ($search !== '') {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search).'%';
            // MEMBER-03: numbers are kept as 0812…, 62812… or +62812…, so a whole number is looked up without that start.
            $digits = preg_match('/^[\d\s+().-]+$/', $search) ? preg_replace('/\D+/', '', $search) : '';
            $digits = strlen($digits) >= 8 ? preg_replace('/^(?:0|62)/', '', $digits) : $digits;
            $query->where(fn ($inner) => $inner->where('code', 'like', $like)->orWhere('customer_name', 'like', $like)
                ->orWhere('customer_phone', 'like', $like)->orWhere('buyer_name', 'like', $like)
                ->when(strlen($digits) >= 4, fn ($number) => $number->orWhere('buyer_phone', 'like', '%'.$digits.'%')->orWhere('customer_phone', 'like', '%'.$digits.'%')));
        }

        // ADM-02: the order pages' back link returns to this exact list (tab, search, page).
        $request->session()->put('admin.orders.list_url', $request->fullUrlWithoutQuery(['partial']));

        return view('admin.orders.index', [
            'orders' => $query->paginate(20)->withQueryString(),
            'filter' => $filter,
            'search' => $search,
            'reimburseCount' => OnlineOrder::query()->where('driver_funding', 'staff_advance')->whereNotNull('staff_advance_amount')->whereNull('staff_reimbursed_at')->count(),
            'attention' => [
                'reconcile' => OnlineOrder::query()->where('refund_status', 'needs_reconciliation')->count(),
                'refund' => OnlineOrder::query()->where('payment_status', 'refund_pending')->count(),
                'issues' => OnlineOrder::query()->whereHas('issues', fn ($issues) => $issues->where('status', 'open'))->count(),
                'website' => OnlineOrder::query()->where('lifecycle', 'draft')->count(),
            ],
        ]);
    }

    public function create(Request $request)
    {
        $oldItems = collect($request->old('items', []))->filter(fn ($item) => is_array($item) && isset($item['variant_id']));
        $variants = ProductVariant::with(['product.brand', 'product.primaryImage'])->whereIn('id', $oldItems->pluck('variant_id')->map(fn ($id) => (int) $id))->get()->keyBy('id');
        $selected = $oldItems->map(fn ($item) => ($variant = $variants->get((int) $item['variant_id'])) ? $this->option($variant) + ['quantity' => (int) ($item['quantity'] ?? 1)] : null)->filter()->values();

        return view('admin.orders.create', ['selected' => $selected]);
    }

    public function store(OnlineOrderStoreRequest $request, CreateOnlineOrder $create)
    {
        try {
            [$order] = $create->handle($request->user(), $request->lines(), $request->customer(), $request->submissionToken(), $request->options());
        } catch (OrderValidationFailed $invalid) {
            return back()->withInput()->withErrors($invalid->fields)->with('error', $invalid->getMessage());
        } catch (OnlineOrderRejected $error) {
            return back()->withInput()->with('error', $error->getMessage());
        } catch (DuplicateOnlineOrderSubmission $duplicate) {
            return redirect()->route('admin.orders.show', $duplicate->order)
                ->with('success', 'Pesanan '.$duplicate->order->code.' sudah dibuat sebelumnya. Kiriman ganda tidak membuat pesanan baru.');
        }

        return redirect()->route('admin.orders.show', $order)->with('success', $order->stage === OnlineOrder::STAGE_AWAITING_CUSTOMER
            ? 'Pesanan '.$order->code.' dibuat. Salin link lalu kirim ke customer.'
            : 'Pesanan '.$order->code.' dibuat dengan data lengkap. Customer tidak perlu mengisi form.');
    }

    public function show(OnlineOrder $order, OnlineOrderMessages $messages, InquiryWhatsApp $whatsApp)
    {
        if ($order->isV2()) {
            return app(AdminOnlineOrderV2Controller::class)->show($order, $messages, $whatsApp);
        }
        $order->load(['items', 'events.actor']);
        $customerUrl = route('orders.customer.show', $order->customer_token_encrypted);
        $staffUrl = route('orders.staff.show', $order->staff_token_encrypted);
        $groupMessage = $messages->staffGroup($order, $staffUrl);
        $inviteMessage = $messages->customerInvite($order, $customerUrl);

        return response()->view('admin.orders.show', [
            'order' => $order,
            'timeline' => OnlineOrderTimeline::items($order, 'admin'),
            'customerUrl' => $customerUrl,
            'staffUrl' => $staffUrl,
            'groupMessage' => $groupMessage,
            'groupShareUrl' => $whatsApp->shareUrl($groupMessage),
            'inviteMessage' => $inviteMessage,
            'inviteUrl' => $order->customer_phone ? $whatsApp->textUrl($order->customer_phone, $inviteMessage) : $whatsApp->shareUrl($inviteMessage),
            'customerChatUrl' => $order->customer_phone ? $whatsApp->textUrl($order->customer_phone, $whatsApp->customerGreeting($order->customer_name).', terkait pesanan Qammaris '.$order->code.'.') : null,
        ])->header('Cache-Control', 'no-store, private')->header('Referrer-Policy', 'no-referrer');
    }

    public function update(OnlineOrderUpdateRequest $request, OnlineOrder $order)
    {
        $data = $request->safe()->except('revision');

        return $this->attempt($order, fn () => $this->workflow->update($order, (int) $request->validated('revision'), $data, $request->user()), 'Detail pesanan disimpan.');
    }

    public function advance(Request $request, OnlineOrder $order)
    {
        $data = $request->validate([
            'from' => ['required', 'string', 'max:24'],
            'to' => ['required', 'string', 'max:24'],
            'payment_method' => ['nullable', Rule::in(array_keys(OnlineOrder::PAYMENT_METHODS))],
            'courier' => ['nullable', Rule::in(array_keys(OnlineOrder::COURIERS))],
            'tracking_number' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9-]+$/'],
        ]);

        return $this->attempt($order, fn () => $this->workflow->advance($order, $data['from'], $data['to'], 'admin', $request->user(), extra: $data),
            'Status diperbarui: '.$order->stageLabel($data['to']).'.');
    }

    public function revert(Request $request, OnlineOrder $order)
    {
        $data = $request->validate(['from' => ['required', 'string', 'max:24']]);

        return $this->attempt($order, fn () => $this->workflow->revert($order, $data['from'], $request->user()), 'Langkah terakhir dibatalkan.');
    }

    public function cancel(Request $request, OnlineOrder $order)
    {
        $data = $request->validate(['cancel_reason' => ['required', 'string', 'min:3', 'max:200']], ['cancel_reason.required' => 'Tulis alasan pembatalan.']);

        return $this->attempt($order, fn () => $this->workflow->cancel($order, trim($data['cancel_reason']), $request->user()), 'Pesanan dibatalkan.');
    }

    public function reimburse(Request $request, OnlineOrder $order)
    {
        return $this->attempt($order, fn () => $this->workflow->markReimbursed($order, $request->user()), 'Talangan ditandai sudah diganti.');
    }

    public function regenerateLink(Request $request, OnlineOrder $order)
    {
        $data = $request->validate(['audience' => ['required', Rule::in(['customer', 'staff'])]]);

        return $this->attempt($order, fn () => $this->workflow->regenerateLink($order, $data['audience'], $request->user()),
            $data['audience'] === 'staff' ? 'Link staf baru dibuat; link lama tidak berlaku.' : 'Link customer baru dibuat (berlaku 7 hari); link lama tidak berlaku.');
    }

    public function productSearch(Request $request)
    {
        $term = SearchMatcher::term($request->query('q'));
        if (mb_strlen($term) < 2) {
            return response()->json(['items' => [], 'incomplete' => []]);
        }
        $products = Product::query()->orderableByAdmin()->search($term)
            ->with(['brand', 'primaryImage', 'activeOffer'])
            ->whereHas('activeOffer', fn ($query) => $query->where('price', '>', 0))
            ->limit(12)->get();
        // ORD-12: App drafts still missing a size or price are named with what is missing instead of silently absent.
        $incomplete = Product::query()->orderableByAdmin()->where('publication_status', Product::PUBLICATION_DRAFT)->search($term)
            ->whereDoesntHave('activeOffer', fn ($query) => $query->where('price', '>', 0))
            ->limit(5)->get(['id', 'name', 'base_price']);
        $canEdit = $request->user()->can('catalog.manage');

        return response()->json([
            'items' => $products->map(fn (Product $product) => $this->option($product->activeOffer->setRelation('product', $product)))->values(),
            'incomplete' => $incomplete->map(fn (Product $product) => [
                'name' => $product->name,
                'reason' => (float) $product->base_price > 0 ? 'Ukuran belum diisi' : 'Harga belum ada di aplikasi',
                'edit_url' => $canEdit ? route('admin.products.edit', $product->id) : null,
            ])->values(),
        ]);
    }

    /**
     * What Qammaris App counts for the products staff chose, for the note "Stok di sistem N" beside a quantity above it
     * (Owner 2026-12-24: the shelf can hold more than the system says, so an order is never held back). Asked apart from
     * the search, so a slow App never slows it down. `order` is the order being changed: it does not compete with itself.
     */
    public function productStock(Request $request, CheckoutStock $stock): JsonResponse
    {
        $data = $request->validate([
            'variants' => ['required', 'array', 'max:50'],
            'variants.*' => ['integer', 'min:1'],
            'order' => ['nullable', 'integer', 'min:1'],
        ]);
        $productOf = ProductVariant::query()->whereKey($data['variants'])->pluck('product_id', 'id');
        $order = isset($data['order']) ? OnlineOrder::query()->with('items')->find($data['order']) : null;
        $numbers = $stock->forStaff($productOf->unique()->values()->all(), $order);

        return response()->json(['stock' => (object) $productOf->map(fn ($productId) => $numbers[$productId] ?? null)->filter()->all()])
            ->header('Cache-Control', 'no-store, private');
    }

    private function option(ProductVariant $variant): array
    {
        $product = $variant->product;

        return [
            'variant_id' => $variant->id,
            'name' => $product->name,
            'brand' => $product->brand?->name ?? 'Brand belum diisi',
            'volume' => $variant->volume,
            'price' => Rupiah::format($variant->price),
            'price_value' => (int) round((float) $variant->price),
            'availability' => CatalogAvailability::label($product),
            'published' => $product->isPublished(),
            'image' => $product->primaryImage?->image_url ?? asset('images/product-placeholder.svg'),
        ];
    }

    private function attempt(OnlineOrder $order, \Closure $change, string $success)
    {
        try {
            $change();
        } catch (OnlineOrderRejected $error) {
            return redirect()->route('admin.orders.show', $order)->withInput()->with('error', $error->getMessage());
        }

        return redirect()->route('admin.orders.show', $order)->with('success', $success);
    }
}
