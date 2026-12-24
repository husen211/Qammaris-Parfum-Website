<?php

namespace App\Http\Middleware;

use App\Support\OrderApi\OrderApiIdempotency;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * OWNER-API-01: a change is made once per Idempotency-Key, in one transaction, like every Order API change. Operations that
 * call an outside service halfway (Biteship, member points) leave this middleware off: they keep their own reservation.
 */
class IdempotentOwnerWrite
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethodSafe()) {
            return $next($request);
        }

        return OrderApiIdempotency::run($request, function () use ($request, $next): JsonResponse {
            $response = $next($request);
            // The router already turned a refusal into a response; thrown again, it rolls the transaction back.
            if (($response->exception ?? null) instanceof Throwable) {
                throw $response->exception;
            }

            return $response;
        });
    }
}
