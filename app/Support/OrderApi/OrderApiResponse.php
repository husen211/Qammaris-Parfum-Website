<?php

namespace App\Support\OrderApi;

use App\Exceptions\CourierRequestUnanswered;
use App\Exceptions\ExpenseAlreadyLinked;
use App\Exceptions\InvalidOrderTransition;
use App\Exceptions\MemberRedemptionUnanswered;
use App\Exceptions\OnlineOrderRejected;
use App\Exceptions\OrderActionNotAllowed;
use App\Exceptions\OrderApi\OrderApiException;
use App\Exceptions\OrderRevisionConflict;
use App\Exceptions\OrderValidationFailed;
use App\Exceptions\PaymentRequired;
use App\Exceptions\ProductNotReadyForPublication;
use App\Exceptions\ProofRequired;
use App\Exceptions\TaskAlreadyClaimed;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\OnlineOrder;
use App\Models\Product;
use App\Models\ProductImage;
use App\Support\OwnerApi\OwnerApi;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/** JSON responses and the error envelope for Order API v1 (contract §10) and the Owner API next to it (OWNER-API-01). */
final class OrderApiResponse
{
    public const PATH = 'integrations/qammaris-app/orders/v1';

    /** Whether a request came to one of the two signed doors, which answer every failure with this envelope. */
    public static function handles(Request $request): bool
    {
        return $request->is(self::PATH, self::PATH.'/*') || OwnerApi::owns($request);
    }

    public static function requestId(Request $request): string
    {
        if (! $request->attributes->has('order_api_request_id')) {
            $request->attributes->set('order_api_request_id', (string) Str::ulid());
        }

        return $request->attributes->get('order_api_request_id');
    }

    public static function json(Request $request, mixed $body, int $status = 200): JsonResponse
    {
        return self::headers(new JsonResponse($body, $status, [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $request);
    }

    /** @param  array<string, mixed>  $details */
    public static function error(Request $request, int $status, string $code, string $message, array $details = []): JsonResponse
    {
        $error = ['code' => $code, 'message' => $message];
        if ($details !== []) {
            $error['details'] = $details;
        }

        return self::json($request, ['error' => $error, 'request_id' => self::requestId($request)], $status);
    }

    public static function fromThrowable(Request $request, Throwable $error): JsonResponse
    {
        return match (true) {
            $error instanceof OrderApiException => self::error($request, $error->status, $error->errorCode, $error->getMessage(), $error->details),
            $error instanceof TaskAlreadyClaimed => self::error($request, 409, 'task_already_claimed', $error->getMessage(), [
                'task' => $error->task, 'holder' => ['app_user_id' => $error->holderAppUserId, 'display_name' => $error->holderName], 'claimed_at' => $error->claimedAt,
            ]),
            $error instanceof OrderRevisionConflict => self::error($request, 409, 'revision_conflict', 'Order sudah berubah.', ['current_revision' => $error->currentRevision]),
            $error instanceof ExpenseAlreadyLinked => self::error($request, 409, 'expense_already_linked', $error->getMessage()),
            $error instanceof ProofRequired => self::error($request, 422, 'proof_required', $error->getMessage()),
            $error instanceof OrderValidationFailed => self::error($request, 422, 'validation_failed', $error->getMessage(), ['fields' => (object) $error->fields]),
            $error instanceof OrderActionNotAllowed => self::error($request, 403, 'action_not_allowed', $error->getMessage(), $error->details),
            $error instanceof PaymentRequired => self::error($request, 409, 'invalid_transition', $error->getMessage(), ['reason' => 'payment_required']),
            // Not a refusal: what was asked of Biteship or Qammaris App may have happened after all.
            $error instanceof CourierRequestUnanswered, $error instanceof MemberRedemptionUnanswered => self::error($request, 503, 'outcome_unknown', $error->getMessage()),
            $error instanceof InvalidOrderTransition, $error instanceof OnlineOrderRejected => self::error($request, 409, 'invalid_transition', $error->getMessage()),
            $error instanceof ValidationException => self::invalid($request, $error->errors()),
            $error instanceof ProductNotReadyForPublication => self::error($request, 422, 'validation_failed',
                $error->getMessage().' '.implode(' ', $error->blockers()), ['fields' => (object) $error->blockers()]),
            $error instanceof ModelNotFoundException, $error instanceof NotFoundHttpException => self::notFound($request, $error),
            $error instanceof MethodNotAllowedHttpException => self::error($request, 400, 'bad_request', 'Metode tidak didukung untuk path ini.'),
            $error instanceof AuthorizationException => self::error($request, 403, 'action_not_allowed', 'Aksi tidak diizinkan.'),
            $error instanceof HttpExceptionInterface && $error->getStatusCode() < 500 => self::refused($request, $error),
            // The catalog's own refusals, for example "maksimum tiga gambar".
            $error instanceof DomainException => self::error($request, 409, 'invalid_transition', $error->getMessage()),
            default => self::serverError($request, $error),
        };
    }

    /** @param  array<string, list<string>>  $errors */
    private static function invalid(Request $request, array $errors): JsonResponse
    {
        return self::error($request, 422, 'validation_failed', Str::limit(implode(' ', array_unique(Arr::flatten($errors))), 600),
            ['fields' => (object) array_map(fn (array $messages) => $messages[0], $errors)]);
    }

    private static function notFound(Request $request, Throwable $error): JsonResponse
    {
        $missing = $error instanceof ModelNotFoundException ? $error : $error->getPrevious();
        $what = match ($missing instanceof ModelNotFoundException ? $missing->getModel() : null) {
            Product::class => 'Produk',
            ProductImage::class => 'Foto produk',
            Brand::class => 'Merek',
            Category::class => 'Kategori',
            Customer::class => 'Pelanggan',
            CustomerAddress::class => 'Alamat',
            OnlineOrder::class => null,
            default => OwnerApi::owns($request) ? 'Data' : null,
        };

        return $what === null
            ? self::error($request, 404, 'order_not_found', 'Order tidak ditemukan.')
            : self::error($request, 404, 'not_found', $what.' tidak ditemukan.');
    }

    private static function refused(Request $request, HttpExceptionInterface $error): JsonResponse
    {
        $response = match ($error->getStatusCode()) {
            403 => self::error($request, 403, 'action_not_allowed', 'Aksi tidak diizinkan.'),
            409 => self::error($request, 409, 'invalid_transition', $error->getMessage() ?: 'Tidak bisa dilakukan untuk data ini sekarang.'),
            429 => self::error($request, 429, 'rate_limited', 'Terlalu banyak permintaan. Tunggu sebentar, lalu ulangi.'),
            default => self::error($request, $error->getStatusCode(), 'bad_request', $error->getMessage() ?: 'Permintaan tidak bisa diproses.'),
        };
        if (isset($error->getHeaders()['Retry-After'])) {
            $response->headers->set('Retry-After', (string) $error->getHeaders()['Retry-After']);
        }

        return $response;
    }

    private static function serverError(Request $request, Throwable $error): JsonResponse
    {
        // No request body, headers or secrets in the log: only the class, a short message and the correlation IDs.
        Log::error('Order API failure', [
            'request_id' => self::requestId($request), 'app_request_id' => $request->attributes->get('order_api_app_request_id'),
            'exception' => $error::class, 'message' => Str::limit($error->getMessage(), 200),
        ]);

        return self::error($request, 500, 'server_error', 'Terjadi kesalahan di Website. Coba lagi dengan Idempotency-Key yang sama.');
    }

    /**
     * @template T of Response
     *
     * @param  T  $response
     * @return T
     */
    public static function headers(Response $response, Request $request): Response
    {
        $response->headers->set('X-Qammaris-Api-Version', '1');
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Qammaris-Request-Id', self::requestId($request));

        return $response;
    }
}
