<?php

namespace App\Support;

use App\Models\OnlineOrder;

/**
 * Card #211 (Owner 2026-12-06): the WhatsApp message staff send to ask a customer for the recipient data, one
 * labelled line per item so the customer copies it and fills it in. "Tempel balasan customer" in the create form
 * reads the same labels back, so the labels and what customers write instead of them live here, with the message.
 */
final class RecipientRequest
{
    /** Form field => its line's label in the message, the short name used in summaries, and other spellings read back. */
    public const FIELDS = [
        'customer_name' => ['label' => 'Nama penerima', 'short' => 'nama',
            'aliases' => ['nama', 'nama lengkap', 'penerima', 'atas nama']],
        'customer_phone' => ['label' => 'No. HP/WA', 'short' => 'nomor HP',
            'aliases' => ['no hp', 'nomor hp', 'hp', 'no wa', 'nomor wa', 'wa', 'whatsapp', 'no whatsapp', 'nomor whatsapp', 'nomor hp wa', 'no handphone', 'nomor handphone', 'no telp', 'no telepon', 'nomor telepon', 'telepon', 'telp']],
        'address' => ['label' => 'Alamat lengkap', 'short' => 'alamat',
            'aliases' => ['alamat', 'alamat rumah', 'alamat pengiriman', 'alamat kirim', 'alamat antar']],
        'postcode' => ['label' => 'Kode pos', 'short' => 'kode pos',
            'aliases' => ['kodepos', 'kode post']],
        'location_url' => ['label' => 'Sharelok', 'short' => 'Sharelok',
            'aliases' => ['share lok', 'shareloc', 'share loc', 'share location', 'lokasi', 'titik lokasi', 'titik antar', 'link lokasi', 'link maps', 'maps', 'google maps']],
    ];

    /** The lines each "cara menerima" asks for. Nothing chosen yet asks like Pengiriman Dalam Kota. */
    public const ASKS = [
        'pickup' => ['customer_name', 'customer_phone'],
        'local_delivery' => ['customer_name', 'customer_phone', 'address', 'location_url'],
        'intercity' => ['customer_name', 'customer_phone', 'address', 'postcode'],
    ];

    /** How far a pasted reply is read. */
    public const REPLY_LIMIT = 2000;

    private const OPENINGS = [
        'pickup' => 'Halo Kak, untuk pesanan yang diambil di toko, mohon lengkapi data berikut ya:',
        'local_delivery' => 'Halo Kak, untuk pengiriman pesanannya, mohon lengkapi data berikut ya:',
        'intercity' => 'Halo Kak, untuk pengiriman pesanan ke luar kota, mohon lengkapi data berikut ya:',
    ];

    private const SHARELOK_HOW = 'Untuk Sharelok, buka Google Maps, tekan lama di lokasi antar, pilih Bagikan, lalu tempel link-nya di baris Sharelok.';

    private const CLOSING = 'Terima kasih, Kak.';

    /** @return list<string> */
    public static function asks(?string $fulfillment): array
    {
        return self::ASKS[$fulfillment] ?? self::ASKS['local_delivery'];
    }

    public static function message(?string $fulfillment = null): string
    {
        $asks = self::asks($fulfillment);
        $lines = [self::OPENINGS[$fulfillment] ?? self::OPENINGS['local_delivery'], ''];
        foreach ($asks as $field) {
            $lines[] = self::FIELDS[$field]['label'].':';
        }
        if (in_array('location_url', $asks, true)) {
            array_push($lines, '', self::SHARELOK_HOW);
        }
        array_push($lines, '', self::CLOSING);

        return implode("\n", $lines);
    }

    /** The message for each choice of "cara menerima" ('' = nothing chosen yet), for the page to show and copy. */
    public static function messages(): array
    {
        return ['' => self::message()] + collect(array_keys(OnlineOrder::FULFILLMENTS))->mapWithKeys(fn (string $key) => [$key => self::message($key)])->all();
    }

    /** A chat with that number holding the message, or null while the number is not a plausible WhatsApp number. */
    public static function whatsappUrl(?string $phone, ?string $fulfillment = null): ?string
    {
        return app(InquiryWhatsApp::class)->textUrl($phone, self::message($fulfillment));
    }

    /**
     * What the reply reader in the page needs: the labels, which of them each "cara menerima" asks for, and the
     * message's own sentences, which a customer often sends back with the answers and which are never an answer.
     */
    public static function reader(): array
    {
        return [
            'fields' => self::FIELDS,
            'asks' => self::ASKS + ['' => self::ASKS['local_delivery']],
            'ignore' => [...array_values(self::OPENINGS), self::SHARELOK_HOW, self::CLOSING],
            'limit' => self::REPLY_LIMIT,
        ];
    }
}
