<?php

namespace App\Http\Controllers\Integrations;

use App\Exceptions\OrderApi\OrderApiException;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\OnlineOrder;
use App\Support\OrderApi\OrderApiResponse;
use App\Support\PhoneNumber;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * MEMBER-02 step 5 (Owner 2026-12-13): the one-off copy of old Website customers into Qammaris App, read by an App script
 * (preview first, written only on the Owner's go). It hands out every remembered name and number, so it is off unless
 * `QAMMARIS_ORDER_API_CUSTOMERS` is on for the import. Read-only, outside the frozen OpenAPI baseline; no addresses, no
 * notes, anonymized customers left out. Orders count only V2 orders (the ones the Order API knows).
 */
class CustomerExportApiController extends Controller
{
    private const OPEN = ['awaiting_customer', 'active'];

    public function __invoke(Request $request): JsonResponse
    {
        if (! config('orders_api.customers_export')) {
            throw new OrderApiException(503, 'customers_export_disabled', 'Ekspor pelanggan sedang tidak aktif.');
        }
        [$after, $limit] = $this->parameters($request);

        $v2 = fn (string ...$lifecycles) => fn (Builder $query) => $query->where('state_model', OnlineOrder::STATE_V2)->whereIn('lifecycle', $lifecycles);
        $rows = Customer::query()
            ->whereNull('anonymized_at')
            ->when($after, fn ($query) => $query->where('id', '>', $after))
            ->withCount([
                'orders as completed_count' => $v2('completed'),
                'orders as open_count' => $v2(...self::OPEN),
                'orders as cancelled_count' => $v2('cancelled'),
                'orders as draft_count' => $v2('draft'),
            ])
            ->withMax(['orders as last_order_at' => fn (Builder $query) => $query->where('state_model', OnlineOrder::STATE_V2)], 'created_at')
            ->orderBy('id')->limit($limit + 1)->get(['id', 'name', 'phone', 'created_at']);

        $more = $rows->count() > $limit;
        $rows = $rows->take($limit);

        return OrderApiResponse::json($request, [
            'data' => $rows->map(fn (Customer $customer) => [
                'id' => (string) $customer->id,
                'name' => $customer->name,
                // Stored normalized (62…); a number that no longer passes is sent as null and skipped by the App.
                'phone' => PhoneNumber::normalize($customer->phone),
                'created_at' => $customer->created_at?->toIso8601ZuluString(),
                'last_order_at' => $customer->last_order_at ? Carbon::parse($customer->last_order_at)->toIso8601ZuluString() : null,
                'orders' => [
                    'completed' => (int) $customer->completed_count, 'open' => (int) $customer->open_count,
                    'cancelled' => (int) $customer->cancelled_count, 'draft' => (int) $customer->draft_count,
                ],
            ])->values()->all(),
            'next_cursor' => $more ? rtrim(strtr(base64_encode(json_encode(['i' => $rows->last()->id])), '+/', '-_'), '=') : null,
            'has_more' => $more,
        ]);
    }

    /** @return array{0: ?int, 1: int} */
    private function parameters(Request $request): array
    {
        $fields = [];
        $after = null;
        if ($request->filled('cursor')) {
            $decoded = json_decode((string) base64_decode(strtr((string) $request->query('cursor'), '-_', '+/'), true), true);
            if (is_array($decoded) && is_int($decoded['i'] ?? null) && $decoded['i'] > 0) {
                $after = $decoded['i'];
            } else {
                $fields['cursor'] = 'Cursor tidak dikenal; kirim kembali next_cursor apa adanya';
            }
        }
        $limit = $request->query('limit', 100);
        if (! is_numeric($limit) || (int) $limit != $limit || $limit < 1 || $limit > 200) {
            $fields['limit'] = '1–200';
        }
        if ($fields) {
            throw new OrderApiException(422, 'validation_failed', 'Parameter tidak valid.', ['fields' => $fields]);
        }

        return [$after, (int) $limit];
    }
}
