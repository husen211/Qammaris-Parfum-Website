<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * CAT-GOOGLE-02: the Merchant API (free) as the store's own service account. Only in-store availability is sent;
 * products themselves come from the scheduled product file. The key is a JSON file outside Git whose path is
 * `services.google_merchant.credentials`; its contents are never logged. ensureKey() makes that key on the server
 * itself and leaves only the public certificate for uploading to the service account (Cloud console, Keys, Upload
 * existing key), so the private key never leaves the server.
 */
class GoogleMerchantClient
{
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    private const API = 'https://merchantapi.googleapis.com';

    private const SCOPE = 'https://www.googleapis.com/auth/content';

    private const TIMEOUT = 10;

    /** True when a key file is there but cannot be read or used (wrong owner, broken JSON): worth reporting. */
    public function keyFileUnusable(): bool
    {
        $path = trim((string) config('services.google_merchant.credentials'));

        return $path !== '' && file_exists($path) && $this->key() === null;
    }

    /** True when an account id and a readable key file are configured. */
    public function configured(): bool
    {
        return $this->accountId() !== '' && $this->key() !== null;
    }

    /**
     * Replace the store's availability for one product (Google keeps one entry per store code).
     *
     * @return Response 200 on success; 404 when the product is not in Merchant Center (yet)
     *
     * @throws ConnectionException
     */
    public function putLocalInventory(string $offerId, string $storeCode, bool $inStock): Response
    {
        $product = implode('~', [
            config('services.google_merchant.content_language', 'id'),
            config('services.google_merchant.feed_label', 'ID'),
            $offerId,
        ]);

        return $this->post(sprintf('%s/inventories/v1/accounts/%s/products/%s/localInventories:insert', self::API, $this->accountId(), rawurlencode($product)), [
            'storeCode' => $storeCode,
            'localInventoryAttributes' => ['availability' => $inStock ? 'IN_STOCK' : 'OUT_OF_STOCK'],
        ]);
    }

    /**
     * One-time link of the Cloud project to the Merchant Center account (Google requires it before other calls). The
     * developer email (a Google account, not the service account) gets Merchant Center's API developer role.
     */
    public function registerProject(?string $developerEmail): Response
    {
        return $this->post(sprintf('%s/accounts/v1/accounts/%s/developerRegistration:registerGcp', self::API, $this->accountId()),
            $developerEmail !== null && $developerEmail !== '' ? ['developerEmail' => $developerEmail] : (object) []);
    }

    /** A 401 drops the cached token (key replaced or revoked) and tries once more with a new one. */
    private function post(string $url, array|object $body): Response
    {
        $send = fn () => Http::withToken($this->token())->acceptJson()->timeout(self::TIMEOUT)->post($url, $body);
        $response = $send();
        if ($response->status() === 401) {
            Cache::forget($this->tokenCacheKey());
            $response = $send();
        }

        return $response;
    }

    private function tokenCacheKey(): string
    {
        $key = $this->key();

        return 'google-merchant:token:'.sha1(($key['client_email'] ?? '')."\n".($key['private_key'] ?? ''));
    }

    /**
     * Creates the key pair once when there is no key file and a service account email is configured: the JSON key the
     * client reads (mode 600) and a self-signed certificate of its public half for the Cloud console. A key without
     * its certificate gets the certificate back from the same key.
     *
     * @return bool true when a new key was written
     */
    public function ensureKey(): bool
    {
        $email = trim((string) config('services.google_merchant.client_email'));
        $path = trim((string) config('services.google_merchant.credentials'));
        if ($email === '' || $path === '') {
            return false;
        }
        if (file_exists($path)) {
            $key = $this->key();
            if ($key !== null && ! file_exists(self::certificatePath())) {
                try {
                    $this->writeCertificate($key['private_key'], $key['client_email']);
                } catch (RuntimeException $error) {
                    // The key works without it (it only helps uploading), so sending goes on.
                    if (Cache::add('google-merchant:certificate-error-reported', true, 86400)) {
                        report($error);
                    }
                }
            }

            return false;
        }
        if (file_exists(self::certificatePath())) {
            // A key was issued before (its certificate is still here) and its file is gone: a new one would not match
            // the certificate uploaded to Google. Rotating means deleting the certificate on purpose too.
            throw new RuntimeException('Google Merchant key file is missing although a key was issued; not making another.');
        }
        $directory = dirname($path);
        if (! is_dir($directory)) {
            if (! mkdir($directory, 0711, true) && ! is_dir($directory)) {
                throw new RuntimeException('Google Merchant key folder could not be created.');
            }
            // Only a folder made here: the scheduler may run under umask 077 and the web server must still reach the
            // public certificate.
            if (! chmod($directory, 0711)) {
                throw new RuntimeException('Google Merchant key folder could not be opened to the web server.');
            }
        }
        $private = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        if (! $private || ! openssl_pkey_export($private, $pem)) {
            throw new RuntimeException('Google Merchant key pair could not be created.');
        }
        $json = json_encode(['type' => 'service_account', 'client_email' => $email, 'private_key' => $pem], JSON_THROW_ON_ERROR);
        $aside = $path.'.tmp-'.bin2hex(random_bytes(4));
        $old = umask(077);
        try {
            $written = file_put_contents($aside, $json) === strlen($json) && chmod($aside, 0600) && rename($aside, $path);
        } finally {
            umask($old);
            if (file_exists($aside)) {
                unlink($aside);
            }
        }
        if (! $written) {
            throw new RuntimeException('Google Merchant key could not be stored.');
        }
        $this->writeCertificate($pem, $email);

        return true;
    }

    /** Self-signed certificate of the key's public half, readable by the web server (it is not secret). */
    private function writeCertificate(string $privatePem, string $email): void
    {
        $private = openssl_pkey_get_private($privatePem);
        $csr = $private ? openssl_csr_new(['commonName' => $email], $private, ['digest_alg' => 'sha256']) : false;
        $certificate = $csr ? openssl_csr_sign($csr, null, $private, 3650, ['digest_alg' => 'sha256'], random_int(1, PHP_INT_MAX)) : false;
        if (! $certificate || ! openssl_x509_export($certificate, $certificatePem)) {
            throw new RuntimeException('Google Merchant certificate could not be created.');
        }
        $path = self::certificatePath();
        $aside = $path.'.tmp-'.bin2hex(random_bytes(4));
        try {
            $written = file_put_contents($aside, $certificatePem) === strlen($certificatePem) && chmod($aside, 0644) && rename($aside, $path);
        } finally {
            if (file_exists($aside)) {
                unlink($aside);
            }
        }
        if (! $written) {
            throw new RuntimeException('Google Merchant certificate could not be stored.');
        }
    }

    /** Public certificate of the key, beside the key file (not secret). */
    public static function certificatePath(): string
    {
        return dirname((string) config('services.google_merchant.credentials')).'/public-certificate.pem';
    }

    private function accountId(): string
    {
        return trim((string) config('services.google_merchant.account_id'));
    }

    /** @return array{client_email: string, private_key: string, token_uri?: string}|null */
    private function key(): ?array
    {
        $path = trim((string) config('services.google_merchant.credentials'));
        if ($path === '' || ! is_file($path) || ! is_readable($path)) {
            return null;
        }
        $key = json_decode((string) file_get_contents($path), true);

        $valid = is_array($key) && is_string($key['client_email'] ?? null) && is_string($key['private_key'] ?? null)
            && openssl_pkey_get_private($key['private_key']) !== false;

        return $valid ? $key : null;
    }

    /** Access token from a signed service account assertion, cached a little under its hour. */
    private function token(): string
    {
        $key = $this->key() ?? throw new RuntimeException('Google Merchant key is not configured.');

        return Cache::remember($this->tokenCacheKey(), 3300, function () use ($key) {
            $now = time();
            $segments = [
                $this->base64Url(json_encode(['alg' => 'RS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR)),
                $this->base64Url(json_encode([
                    'iss' => $key['client_email'], 'scope' => self::SCOPE, 'aud' => self::TOKEN_URL,
                    'iat' => $now, 'exp' => $now + 3600,
                ], JSON_THROW_ON_ERROR)),
            ];
            $signature = '';
            if (! openssl_sign(implode('.', $segments), $signature, $key['private_key'], OPENSSL_ALGO_SHA256)) {
                throw new RuntimeException('Google Merchant key could not sign the token request.');
            }
            $segments[] = $this->base64Url($signature);
            $response = Http::asForm()->acceptJson()->timeout(self::TIMEOUT)->post(self::TOKEN_URL, [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => implode('.', $segments),
            ]);
            $token = $response->json('access_token');
            if (! $response->successful() || ! is_string($token) || $token === '') {
                throw new RuntimeException('Google Merchant token request failed with HTTP '.$response->status().'.');
            }

            return $token;
        });
    }

    private function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
