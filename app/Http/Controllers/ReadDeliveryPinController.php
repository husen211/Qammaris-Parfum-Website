<?php

namespace App\Http\Controllers;

use App\Support\MapsLink;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Card #209: the pin map's paste field on the public pages (checkout, order link). Coordinates and full Google Maps
 * links are read in the browser; only a Sharelok short link comes here, because it carries no coordinates. Anything
 * else is refused before a request leaves the server. Answers only the point, or that it could not be read as a
 * point in Palu.
 */
final class ReadDeliveryPinController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate(['text' => ['required', 'string', 'max:500', function (string $attribute, mixed $value, Closure $fail): void {
            if (! MapsLink::isShortLink(trim((string) $value))) {
                $fail('Hanya link pendek Google Maps yang dibaca di sini.');
            }
        }]]);
        $point = MapsLink::point($data['text']);

        return response()->json($point ? ['readable' => true, 'point' => [$point['latitude'], $point['longitude']]] : ['readable' => false]);
    }
}
