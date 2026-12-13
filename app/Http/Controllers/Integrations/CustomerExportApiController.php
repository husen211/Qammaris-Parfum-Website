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
use Illuminate\Support\Facades\Log;

/**
 * MEMBER-02 step 5 (Owner 2026-12-13): the one-off copy of old Website customers into Qammaris App, read by an App script
 * (preview first, written only on the Owner's go). An Owner-approved exception to the 30-day recipient rule (Order API
 * contract 6.1), so it is off unless `QAMMARIS_ORDER_API_CUSTOMERS` is on for the import. Only what the copy needs: customers
 * with a completed or running V2 order (the ones the Order API knows), name, number, those two counts and the latest of those orders;
 * no addresses, no notes, anonymized customers left out. Read-only, outside the frozen OpenAPI baseline.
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
            ->select(['id', 'name', 'phone'])
            ->whereNull('anonymized_at')
            ->whereHas('orders', $v2('completed', ...self::OPEN))
            ->when($after, fn ($query) => $query->where('id', '>', $after))
            ->withCount([
                'orders as completed_count' => $v2('completed'),
                'orders as open_count' => $v2(...self::OPEN),
            ])
            ->withMax(['orders as last_order_at' => $v2('completed', ...self::OPEN)], 'created_at')
            ->orderBy('id')->limit($limit + 1)->get();

        $more = $rows->count() > $limit;
        $rows = $rows->take($limit);
        // When the bulk copy ran, without any customer data.
        Log::notice('order_api.customers_export', ['request_id' => OrderApiResponse::requestId($request), 'rows' => $rows->count(), 'has_more' => $more]);

        return OrderApiResponse::json($request, [
            'data' => $rows->map(fn (Customer $customer) => [
                'id' => (string) $customer->id,
                'name' => $customer->name,
                // Stored normalized (62…); a number that no longer passes is sent as null and skipped by the App.
                'phone' => PhoneNumber::normalize($customer->phone),
                'last_order_at' => $customer->last_order_at ? Carbon::parse($customer->last_order_at)->toIso8601ZuluString() : null,
                'orders' => ['completed' => (int) $customer->completed_count, 'open' => (int) $customer->open_count],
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
        $cursor = $request->query('cursor');
        if ($cursor !== null && $cursor !== '') {
            $decoded = is_string($cursor) ? json_decode((string) base64_decode(strtr($cursor, '-_', '+/'), true), true) : null;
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
