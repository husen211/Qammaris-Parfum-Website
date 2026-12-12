<?php

namespace App\Http\Middleware;

use App\Support\CartBackup;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * UI-FIT-01: a new session (the old one expired) gets the cart back from the backup cookie; every response then keeps
 * the cookie equal to the session cart, so emptying the cart or placing the order also clears the backup.
 */
class KeepCartBackup
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession()) {
            return $next($request);
        }
        $session = $request->session();
        $stored = CartBackup::stored($request);
        if (! $session->has('cart') && $stored !== []) {
            $restored = CartBackup::restore($stored);
            if ($restored !== []) {
                $session->put('cart', $restored);
            }
        }

        $response = $next($request);

        $current = CartBackup::compact((array) $session->get('cart', []));
        if ($current !== $stored || ($current === [] && $request->cookies->has(CartBackup::COOKIE))) {
            $response->headers->setCookie(CartBackup::cookie($current));
        }

        return $response;
    }
}
