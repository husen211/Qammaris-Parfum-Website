<?php

namespace App\Http\Middleware;

use App\Exceptions\OrderApi\OrderApiException;
use App\Models\User;
use App\Support\OrderApi\OrderApiResponse;
use App\Support\OwnerApi\OwnerApi;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * OWNER-API-01: the App account that asks (`actor`, part of the signed URL) must be an App Owner registered on this server.
 * The request then runs as the Website's own Owner account, so every gate and history entry is the one the admin pages use.
 */
class ActAsWebsiteOwner
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! in_array($request->query('actor'), config('orders_api.app_owner_ids'), true)) {
            throw new OrderApiException(403, 'action_not_allowed', 'Akun Owner ini belum terdaftar di Website.');
        }
        $owner = User::query()->where('role', User::ROLE_SUPER_ADMIN)->where('is_active', true)->orderBy('id')->first();
        if ($owner === null) {
            throw new OrderApiException(503, 'unavailable', 'Website belum punya akun Super Admin yang aktif.');
        }
        Auth::guard('web')->setUser($owner);
        OwnerApi::enter($request);
        // A form posts text, so its rules expect an amount as text; here it may be a JSON number.
        if ($request->isJson()) {
            $request->json()->replace(array_map(fn (mixed $value) => is_int($value) || is_float($value) ? (string) $value : $value, $request->json()->all()));
        }

        return OrderApiResponse::headers($next($request), $request);
    }
}
