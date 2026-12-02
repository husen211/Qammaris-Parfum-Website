<?php

namespace App\Console\Commands;

use App\Models\OnlineOrderItem;
use App\Models\Product;
use App\Models\ProductExternalIdentity;
use App\Services\SpreadsheetSafeCell;
use Illuminate\Console\Command;

/**
 * POS-03 (Owner 2026-12-02): after the move to Qammaris POS the App deducts stock only for order lines whose product
 * has an App UUID. This lists the products customers can order that have none. Read-only: it never writes the
 * database, mappings or media; the Owner decides per product (map with qammaris-app:map, or archive in admin).
 */
class ListUnlinkedPublishedProducts extends Command
{
    protected $signature = 'qammaris-app:unlinked-published
        {--csv= : Also write a new CSV file inside storage/app/private}';

    protected $description = 'Read-only list of published products without a Qammaris App UUID';

    private const HEADERS = ['id', 'name', 'brand', 'size_ml', 'slug', 'availability', 'photo', 'website_orders'];

    private const AVAILABILITY = [
        Product::AVAILABILITY_AVAILABLE => 'tersedia',
        Product::AVAILABILITY_SOLD_OUT => 'habis',
        Product::AVAILABILITY_UNKNOWN => 'belum dicek',
    ];

    public function handle(SpreadsheetSafeCell $safeCell): int
    {
        $csv = (string) $this->option('csv');
        if ($csv !== '' && ! $this->csvPathAllowed($csv)) {
            $this->error('Give a new .csv file in an existing folder inside storage/app/private.');

            return self::FAILURE;
        }

        $rows = Product::query()->select('products.*')->published()
            ->whereDoesntHave('externalIdentities', fn ($identity) => $identity->where('provider', ProductExternalIdentity::PROVIDER_QAMMARIS_APP))
            ->with(['brand:id,name', 'variants' => fn ($variants) => $variants->where('is_active', true)])
            ->withCount('images')
            ->addSelect(['website_orders' => OnlineOrderItem::query()->selectRaw('count(distinct online_order_id)')->whereColumn('product_id', 'products.id')])
            ->orderBy('id')
            ->get()
            ->map(fn (Product $product) => [
                'id' => $product->id,
                'name' => $product->name,
                'brand' => $product->brand?->name,
                'size_ml' => $product->variants->pluck('volume')->filter()->unique()->implode('/'),
                'slug' => $product->slug,
                'availability' => self::AVAILABILITY[$product->effective_availability],
                'photo' => $product->images_count > 0 ? 'ya' : 'tidak',
                'website_orders' => (int) $product->website_orders,
            ])->all();

        if ($rows === []) {
            $this->info('Semua produk yang tayang sudah terhubung ke Qammaris App.');
        } else {
            $this->table(self::HEADERS, $rows);
        }

        if ($csv !== '') {
            $stream = fopen($csv, 'x');
            if ($stream === false) {
                $this->error('Cannot create the CSV file.');

                return self::FAILURE;
            }
            fwrite($stream, "\xEF\xBB\xBF");
            fputcsv($stream, self::HEADERS, escape: '');
            foreach ($rows as $row) {
                fputcsv($stream, array_map(fn ($value) => $safeCell->sanitize($value), array_values($row)), escape: '');
            }
            fclose($stream);
            $this->info('CSV: '.$csv);
        }

        $this->info(count($rows).' produk tayang tanpa UUID Qammaris App. Hanya membaca: tidak ada data yang diubah.');

        return self::SUCCESS;
    }

    private function csvPathAllowed(string $path): bool
    {
        $private = realpath(storage_path('app/private'));
        $parent = realpath(dirname($path));

        return $private !== false && $parent !== false
            && str_starts_with(str_replace('\\', '/', $parent).'/', str_replace('\\', '/', $private).'/')
            && strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'csv'
            && ! file_exists($path);
    }
}
