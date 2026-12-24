<?php

namespace App\Support;

final class PhoneNumber
{
    /** What people may type, once spaces and dashes are gone: every match can be normalized (a leading 0 becomes 62). */
    public const TYPED_PATTERN = '/^\+?(?:0[0-9]{7,13}|[1-9][0-9]{7,14})$/';

    /** Indonesian WhatsApp number as digits with country code (0812… → 62812…), or null when implausible. */
    public static function normalize(?string $number): ?string
    {
        $normalized = preg_replace('/\D+/', '', (string) $number);
        if ($normalized === '') {
            return null;
        }
        if (str_starts_with($normalized, '0')) {
            $normalized = '62'.substr($normalized, 1);
        }

        return strlen($normalized) >= 8 && strlen($normalized) <= 15 ? $normalized : null;
    }

    /** The way people type it: 62812… or +62 812… becomes 0812…; anything else is returned as given. */
    public static function local(?string $number): string
    {
        $normalized = self::normalize($number);

        return $normalized === null ? (string) $number : (str_starts_with($normalized, '62') ? '0'.substr($normalized, 2) : $normalized);
    }

    /** `local` in groups of four (0812-3456-7890), to compare with a number on another screen. */
    public static function grouped(?string $number): string
    {
        $local = self::local($number);

        return str_starts_with($local, '0') ? implode('-', str_split($local, 4)) : $local;
    }
}
