<?php

namespace App\Http\Middleware;

use App\Support\OwnerApi\OwnerApi;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * OWNER-API-01: an image arrives as the whole request body, because PHP does not keep the signed bytes of a multipart POST.
 * It becomes an ordinary upload in the field the admin form uses, so the same validation and storage follow.
 */
class RawImageBody
{
    public function handle(Request $request, Closure $next, string $field): Response
    {
        if (! OwnerApi::handles($request) || ! self::isImage($request)) {
            return $next($request);
        }
        $path = (string) tempnam(sys_get_temp_dir(), 'owner-image-');
        file_put_contents($path, $request->getContent());
        // "Test mode" only skips is_uploaded_file(); size and type are still checked from the file itself.
        $image = new UploadedFile($path, 'image', null, null, true);
        // As in a form, a name that ends in [] is a list.
        $request->files->set(Str::before($field, '[]'), str_ends_with($field, '[]') ? [$image] : $image);

        try {
            return $next($request);
        } finally {
            @unlink($path);
        }
    }

    public static function isImage(Request $request): bool
    {
        return str_starts_with(strtolower((string) $request->header('Content-Type')), 'image/');
    }
}
