<?php

namespace App\Support\OwnerApi;

use App\Support\Rupiah;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * OWNER-API-01 (ADR-074): the Owner's own assistant works on the Website through Qammaris App, with requests signed like
 * the Order API. Both doors run the same operations; a controller answers with data instead of a page only for a request
 * that came in through this one, never because of an Accept header.
 */
final class OwnerApi
{
    public const PATH = 'integrations/qammaris-app/owner/v1';

    private const ATTRIBUTE = 'owner_api';

    /** Whether a request came to this door, let in or not. */
    public static function owns(Request $request): bool
    {
        return $request->is(self::PATH, self::PATH.'/*');
    }

    public static function enter(Request $request): void
    {
        $request->attributes->set(self::ATTRIBUTE, true);
    }

    /** Whether it was let in: signed by the App and asked by its Owner. */
    public static function handles(Request $request): bool
    {
        return $request->attributes->get(self::ATTRIBUTE) === true;
    }

    /**
     * The admin forms always post every field, while the assistant names only what changes. What it left out gets the stored
     * value here, so the form's own rules see the same whole picture and nothing it did not mention is cleared.
     *
     * @param  array<string, mixed>  $stored
     */
    public static function fillUnnamed(Request $request, array $stored): void
    {
        if (self::handles($request)) {
            $request->merge(array_diff_key($stored, $request->all()));
        }
    }

    /** Whole rupiah, as amounts are read everywhere in this API. */
    public static function rupiah(int|float|string|null $amount): ?int
    {
        return $amount === null ? null : intdiv(Rupiah::minorUnits((string) $amount), 100);
    }

    /** Store time (WITA), so a date never reads as another day than on the admin pages. */
    public static function time(?CarbonInterface $at): ?string
    {
        return $at?->copy()->setTimezone('Asia/Makassar')->toIso8601String();
    }

    /**
     * What the App contract writes in UTC, in store time.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function storeTimes(array $data): array
    {
        array_walk_recursive($data, function (mixed &$value): void {
            if (is_string($value) && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/D', $value) === 1) {
                $value = self::time(Carbon::parse($value));
            }
        });

        return $data;
    }
}
