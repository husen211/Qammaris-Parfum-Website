<?php

namespace App\Http\Requests\Admin;

use App\Support\Wilayah;
use Closure;

/**
 * ORD-33 (Owner 2026-12-08): "Kirim ke luar kota" in the staff forms names its destination with "Daerah pengiriman",
 * a kelurahan from the same list as the checkout (`wilayah_kode`). The server reads the kelurahan's postcode from its
 * own table; a postcode typed or posted by the browser is never kept. An order or saved address from before ORD-33
 * keeps its postcode and saves without a kelurahan until its address changes.
 */
trait StaffDestinationRules
{
    /**
     * Run after the customer details are normalised. `$stored` is the order or saved address being edited (null for a
     * new order): its fulfillment ('intercity' for a luar kota address), address, postcode and wilayah_kode.
     *
     * @param  array{fulfillment: ?string, address: ?string, postcode: ?string, wilayah_kode: ?string}|null  $stored
     */
    protected function prepareDestination(?array $stored): void
    {
        $kode = is_string($this->input('wilayah_kode')) ? trim($this->input('wilayah_kode')) : null;
        $kode = $kode === '' ? null : $kode;
        if ($this->input('fulfillment') !== 'intercity') {
            // Dalam Kota keeps the kelurahan and postcode the checkout stored (neither is sent on, so both stay as they are,
            // and a staff note still saves after handover); Ambil di toko, and a destination picked for luar kota, are cleared.
            if ($this->input('fulfillment') === 'local_delivery' && $stored !== null && $stored['fulfillment'] !== 'intercity') {
                foreach (['wilayah_kode', 'postcode'] as $field) {
                    $this->getInputSource()->remove($field);
                    $this->query->remove($field);
                }

                return;
            }
            $this->merge(['wilayah_kode' => null, 'postcode' => null]);

            return;
        }
        $place = Wilayah::find($kode);
        $this->merge([
            'wilayah_kode' => $kode,
            // The kelurahan's own postcode; without one, an older destination keeps what it had.
            'postcode' => $place !== null ? $place['kodepos'] : ($kode === null && $this->keepsOlderDestination($stored) ? $stored['postcode'] : null),
        ]);
    }

    /** @param  array{fulfillment: ?string, address: ?string, postcode: ?string, wilayah_kode: ?string}|null  $stored */
    protected function destinationRules(?array $stored): array
    {
        $required = $this->input('fulfillment') === 'intercity' && ! $this->keepsOlderDestination($stored);

        return [
            'wilayah_kode' => [$required ? 'required' : 'nullable', 'string', function (string $attribute, mixed $value, Closure $fail): void {
                if (Wilayah::find(is_string($value) ? $value : null) === null) {
                    $fail('Pilih daerah pengiriman dari daftar.');
                }
            }],
            'postcode' => ['nullable', 'string', 'regex:/^[0-9]{5}$/'],
        ];
    }

    protected function destinationMessages(): array
    {
        return ['wilayah_kode.required' => 'Pilih daerah pengiriman.'];
    }

    /**
     * A luar kota destination saved before ORD-33 (no kelurahan) is kept while its address stays the same; a changed
     * address, or another way of receiving, asks for a kelurahan.
     */
    private function keepsOlderDestination(?array $stored): bool
    {
        $text = fn ($value) => trim(preg_replace('/\s+/u', ' ', (string) $value) ?? '');

        return $stored !== null && $stored['fulfillment'] === 'intercity' && blank($stored['wilayah_kode'])
            && $text($this->input('address')) === $text($stored['address']);
    }
}
