<?php

namespace App\Http\Controllers\Integrations;

use App\Actions\Orders\CreateOnlineOrder;
use App\Actions\Orders\ShippingQuotes;
use App\Actions\Orders\StaffShippingQuotes;
use App\Exceptions\DuplicateOnlineOrderSubmission;
use App\Exceptions\InvalidOrderTransition;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ChangeOrderRequest;
use App\Http\Requests\Admin\OnlineOrderStoreRequest;
use App\Models\OnlineOrder;
use App\Support\MapsLink;
use App\Support\OnlineOrderList;
use App\Support\OwnerApi\OrderData;
use App\Support\SearchMatcher;
use App\Support\Wilayah;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** OWNER-API-01: online orders for the Owner's assistant. Changing an order goes through routes/order-actions.php. */
class OwnerOrderController extends Controller
{
    private const NO_PRICE = [
        'cart' => 'Ada produk yang sudah berubah di pesanan ini. Baca ulang pesanannya, lalu hitung lagi.',
        'area' => 'Daerah pengiriman belum dipilih dari daftar.',
        'outside_area' => 'Titik antar di luar jangkauan kurir instan Palu.',
        'store_pin' => 'Titik antar berada di toko.',
        'no_courier' => 'Tidak ada kurir yang menjangkau tujuan ini. Isi ongkir manual.',
        'unavailable' => 'Biteship belum menjawab. Coba lagi sebentar, atau isi ongkir manual.',
    ];

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(array_keys(OnlineOrderList::FILTERS))],
            'search' => ['nullable', 'string', 'max:100'],
        ]);
        $orders = OnlineOrderList::query($data['status'] ?? 'active', SearchMatcher::term($data['search'] ?? null))->paginate(20);

        return response()->json([
            'orders' => $orders->map(fn (OnlineOrder $order) => OrderData::row($order))->values(),
            'total' => $orders->total(), 'page' => $orders->currentPage(), 'pages' => $orders->lastPage(),
            'waiting' => OnlineOrderList::attention(),
        ]);
    }

    public function show(OnlineOrder $order): JsonResponse
    {
        return response()->json(['order' => OrderData::detail($order) + OrderData::extras($order)]);
    }

    public function store(OnlineOrderStoreRequest $request, CreateOnlineOrder $create): JsonResponse
    {
        try {
            [$order] = $create->handle($request->user(), $request->lines(), $request->customer(), $request->submissionToken(), $request->options());
        } catch (DuplicateOnlineOrderSubmission $duplicate) {
            return OrderData::changed($duplicate->order, 'Pesanan '.$duplicate->order->code.' sudah dibuat sebelumnya. Kiriman ganda tidak membuat pesanan baru.');
        }

        return OrderData::changed($order->fresh(), $order->stage === OnlineOrder::STAGE_AWAITING_CUSTOMER
            ? 'Pesanan '.$order->code.' dibuat. Customer mengisi data lewat link pesanan.'
            : 'Pesanan '.$order->code.' dibuat dengan data lengkap.', ['messages' => OrderData::messages($order)], 201);
    }

    /** Courier prices for the order as it stands, or for what it would be after "Ubah pesanan" when a change is named. */
    public function shippingQuotes(Request $request, OnlineOrder $order, StaffShippingQuotes $quotes): JsonResponse
    {
        $data = $request->validate([
            'items' => ['nullable', 'array', 'min:1', 'max:30'],
            'fulfillment' => ['nullable', Rule::in(['local_delivery', 'intercity'])],
            'location_url' => ['nullable', 'string', 'max:500'],
            'wilayah_kode' => ['nullable', 'string', 'regex:'.Wilayah::KODE_PATTERN],
        ] + StaffShippingQuotes::LINE_RULES);
        if (array_filter($data) === []) {
            return response()->json(['for' => 'order', 'options' => $quotes->forOrder($order, $request->user())]);
        }
        if (! $order->isV2() || ! ShippingQuotes::pricesOrders()) {
            throw new InvalidOrderTransition('Ongkir pesanan ini tidak bisa dihitung otomatis.');
        }
        $lines = ChangeOrderRequest::linesOf($data['items'] ?? $order->items->map(fn ($item) => $item->only(['line_id', 'quantity']))->all());
        $instant = ($data['fulfillment'] ?? $order->fulfillment) === 'local_delivery';
        $pin = $instant ? (filled($data['location_url'] ?? null) ? MapsLink::point($data['location_url']) : $order->deliveryPin()) : null;
        if ($instant && $pin === null) {
            throw new InvalidOrderTransition('Titik antar belum ada atau tidak terbaca. Kirim link Google Maps atau koordinatnya.');
        }
        $answer = $quotes->forChange($order, $lines, $pin, $data['wilayah_kode'] ?? $order->wilayah_kode);

        return response()->json(['for' => 'change', 'options' => $answer['options'], 'message' => self::NO_PRICE[$answer['reason']] ?? null]);
    }
}
