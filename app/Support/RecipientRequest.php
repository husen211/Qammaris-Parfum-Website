<?php

namespace App\Support;

use App\Models\OnlineOrder;

/**
 * Card #211 (Owner 2026-12-06): the WhatsApp message staff send to ask a customer for the recipient data. One short
 * labelled line per item, so the customer copies it and fills it in; it is read by a person, not by the form.
 * Staff type the answers, the paperbag choice included, into the fields below it.
 */
final class RecipientRequest
{
    /** The lines each "cara menerima" asks for. Nothing chosen yet asks like Pengiriman Dalam Kota. */
    public const ASKS = [
        'pickup' => ['Nama penerima', 'No. HP/WA'],
        'local_delivery' => ['Nama penerima', 'No. HP/WA', 'Alamat lengkap'],
        'intercity' => ['Nama penerima', 'No. HP/WA', 'Alamat lengkap', 'Kode pos'],
    ];

    private const OPENINGS = [
        'pickup' => 'Halo Kak, untuk pesanan yang diambil di toko, mohon lengkapi data berikut ya:',
        'local_delivery' => 'Halo Kak, untuk pengiriman pesanannya, mohon lengkapi data berikut ya:',
        'intercity' => 'Halo Kak, untuk pengiriman pesanan ke luar kota, mohon lengkapi data berikut ya:',
    ];

    /** Owner 2026-12-06: customers share their location straight from WhatsApp, so the message only asks for it. */
    private const CLOSINGS = [
        'pickup' => 'Terima kasih, Kak.',
        'local_delivery' => 'Sekalian kirim Sharelok lokasinya ya, Kak. Terima kasih.',
        'intercity' => 'Terima kasih, Kak.',
    ];

    public static function message(?string $fulfillment = null): string
    {
        $kind = isset(self::ASKS[$fulfillment]) ? $fulfillment : 'local_delivery';
        $lines = [self::OPENINGS[$kind], ''];
        foreach (self::ASKS[$kind] as $label) {
            $lines[] = $label.':';
        }
        $lines[] = self::paperbagAsk();
        array_push($lines, '', self::CLOSINGS[$kind]);

        return implode("\n", $lines);
    }

    /** ORD-36 (Owner 2026-12-21): every order needs the paperbag choice, so the customer is asked it with its price. */
    private static function paperbagAsk(): string
    {
        $fee = (int) config('orders.paperbag_fee');

        return 'Paperbag'.($fee > 0 ? ' '.Rupiah::format($fee) : '').' (pakai/tidak):';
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
}
