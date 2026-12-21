<?php

namespace App\Support;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\ProductCatalogImages;
use RuntimeException;

/**
 * CAT-META-01 (Owner 2026-12-17): the WhatsApp Business catalog, filled from the Website without a second place to edit.
 *
 * The scheduler writes this CSV (`qammaris:catalog-feed`) and Meta Commerce Manager fetches it on a schedule. One row per published product that is not a tester (Meta lists
 * only new, unopened cosmetics), with an active offer above zero, a brand and a catalog photo. Name, description,
 * notes, photo, gender and category come from the Website product; price and Tersedia/Habis are the values the
 * Website already shows (both follow Qammaris App for linked products). Anything else stays "out of stock": the
 * feed never claims stock the product page does not show.
 */
final class MetaCatalogFeed
{
    /** Meta catalog field names, in column order. */
    public const COLUMNS = [
        'id', 'title', 'description', 'availability', 'condition', 'price', 'sale_price', 'link', 'image_link',
        'brand', 'gender', 'size', 'product_type', 'google_product_category',
    ];

    public const GOOGLE_CATEGORY = 'Health & Beauty > Personal Care > Cosmetics > Perfume & Cologne';

    /**
     * CAT-GOOGLE-01: the same rows for Google Merchant Center, which reads tab-delimited text (not comma CSV). Products
     * carry no GTIN or MPN in the Website, so `identifier_exists` is "no".
     */
    public const GOOGLE_COLUMNS = [...self::COLUMNS, 'identifier_exists'];

    /**
     * CAT-GOOGLE-02: in-store availability for the one physical store (free local listings on Google Maps). Price and
     * the rest come from the product file. Only App-linked products are listed: their Tersedia/Habis is the store's
     * shelf stock, while a manual Website product's status is set by hand and may not be on the shelf. A linked product
     * whose status is unknown is left out too (CAT-GOOGLE-03): the product page claims nothing for it either.
     */
    public const GOOGLE_LOCAL_COLUMNS = ['store_code', 'id', 'availability'];

    private const GOOGLE_TITLE_MAX = 150;

    private const TITLE_MAX = 200;

    private const DESCRIPTION_MAX = 5000;

    private const BRAND_MAX = 100;

    private const NOTE_LABELS = ['top' => 'Top notes', 'middle' => 'Middle notes', 'base' => 'Base notes'];

    /** Below this share of photo-ready products the new file is refused and the previous one stays (see rows()). */
    private const MIN_PHOTO_SHARE = 0.5;

    /** Otherwise listable products of the current rows() call left out for want of a usable photo. */
    private int $photoMisses = 0;

    public function __construct(private ProductCatalogImages $images) {}

    /** Testers are opened bottles; the Website only knows the main department, so the product name decides. */
    public static function isTester(string $name): bool
    {
        return preg_match('/\btesters?\b/iu', $name) === 1;
    }

    /**
     * @return list<array<string, string>> rows keyed by COLUMNS, plus `in_store` ("1" when availability follows the
     *                                     store's Qammaris App stock) for the local inventory file
     *
     * @throws RuntimeException when fewer than half of the otherwise listable products with a stored photo have a usable
     *                          catalog photo (copies missing after a storage move or right after release, a wrong disk).
     *                          Meta replaces the catalog with each fetch, so the previous file must stay rather than an
     *                          almost empty one. Storage errors throw as well.
     */
    public function rows(): array
    {
        $this->photoMisses = 0;
        $rows = Product::published()
            ->with(['brand:id,name,slug', 'category:id,name', 'activeOffer', 'primaryImage:id,product_id,image_path'])
            ->orderBy('id')
            ->get()
            ->reject(fn (Product $product) => self::isTester((string) $product->name))
            ->map(fn (Product $product) => $this->row($product))
            ->filter()
            ->values()
            ->all();
        $candidates = count($rows) + $this->photoMisses;
        if ($candidates > 0 && count($rows) < $candidates * self::MIN_PHOTO_SHARE) {
            throw new RuntimeException(sprintf('Meta catalog feed: only %d of %d products have a catalog photo.', count($rows), $candidates));
        }

        return $rows;
    }

    /** @param  list<array<string, string>>|null  $rows  from rows(); built here when omitted */
    public function csv(?array $rows = null): string
    {
        $handle = fopen('php://temp', 'r+b');
        fputcsv($handle, self::COLUMNS, ',', '"', '');
        foreach ($rows ?? $this->rows() as $row) {
            fputcsv($handle, array_map(fn (string $column) => $row[$column], self::COLUMNS), ',', '"', '');
        }
        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }

    /**
     * Tab-delimited Google Merchant Center file from rows(): Google's availability values, a title of at most 150
     * characters, every value on one line (description lines become sentences, tabs become spaces). Only a value with a
     * double quote is quoted, with the quote doubled (Google's quoted attributes), so the file reads the same whether
     * quoted fields are on or off for everything else.
     *
     * @param  list<array<string, string>>  $rows  from rows()
     */
    public function googleTsv(array $rows): string
    {
        $lines = [implode("\t", self::GOOGLE_COLUMNS)];
        foreach ($rows as $row) {
            $row['availability'] = str_replace(' ', '_', $row['availability']);
            $row['title'] = rtrim(mb_substr($row['title'], 0, self::GOOGLE_TITLE_MAX));
            $row['description'] = implode(' ', array_map(
                fn (string $line) => preg_match('/[.!?:;,]$/u', $line) === 1 ? $line : $line.'.',
                preg_split('/\s*\n\s*/u', trim($row['description']), -1, PREG_SPLIT_NO_EMPTY) ?: [],
            ));
            $row['identifier_exists'] = 'no';
            $lines[] = implode("\t", array_map(function (string $column) use ($row) {
                $value = trim((string) preg_replace('/\s+/u', ' ', $row[$column]));

                return str_contains($value, '"') ? '"'.str_replace('"', '""', $value).'"' : $value;
            }, self::GOOGLE_COLUMNS));
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * CAT-GOOGLE-02: one line per product of the Google file for the given Business Profile store code.
     *
     * @param  list<array<string, string>>  $rows  from rows()
     */
    public function googleLocalTsv(array $rows, string $storeCode): string
    {
        $lines = [implode("\t", self::GOOGLE_LOCAL_COLUMNS)];
        foreach ($rows as $row) {
            if (($row['in_store'] ?? '') !== '1') {
                continue;
            }
            $lines[] = implode("\t", [$storeCode, $row['id'], str_replace(' ', '_', $row['availability'])]);
        }

        return implode("\n", $lines)."\n";
    }

    /** @return array<string, string>|null */
    private function row(Product $product): ?array
    {
        $offer = $product->activeOffer;
        $price = $offer ? (int) round((float) $offer->price) : 0;
        $brand = $this->brandName($product);
        $title = $this->text((string) $product->name, self::TITLE_MAX);
        if ($price <= 0 || $brand === '' || $title === '' || $product->primaryImage === null) {
            return null;
        }
        $path = (string) $product->primaryImage->image_path;
        $image = $this->photoUrl($path);
        if ($image === null) {
            // Legacy remote photo URLs are not files of ours and never get a copy; anything else counts against the share.
            if ($this->images->pathFor($path) !== null) {
                $this->photoMisses++;
            }

            return null;
        }
        // Same rule as the product page: the compare price is shown struck through only when it is above the price.
        $compare = $product->compare_at_price !== null ? (int) round((float) $product->compare_at_price) : 0;
        $onSale = $compare > $price;

        return [
            'id' => (string) $product->id,
            'title' => $title,
            'description' => $this->description($product, $brand, $offer),
            'availability' => $product->effective_availability === Product::AVAILABILITY_AVAILABLE ? 'in stock' : 'out of stock',
            'condition' => 'new',
            'price' => ($onSale ? $compare : $price).' IDR',
            'sale_price' => $onSale ? $price.' IDR' : '',
            // From APP_URL, not the request host: the cached file must not carry whatever Host the rebuilding request sent.
            'link' => rtrim((string) config('app.url'), '/').route('products.show', $product->slug, false),
            'image_link' => $image,
            'brand' => $brand,
            'gender' => match ($product->gender) {
                'Pria' => 'male', 'Wanita' => 'female', 'Unisex' => 'unisex', default => '',
            },
            'size' => $offer->volume > 0 ? $offer->volume.' ml' : '',
            'product_type' => $this->text((string) $product->category?->name, 750),
            'google_product_category' => self::GOOGLE_CATEGORY,
            'in_store' => CatalogAvailability::storeStatus($product) !== null ? '1' : '',
        ];
    }

    /**
     * The square JPEG copy; until it exists (new photo, not generated yet) an original that is already JPEG or PNG.
     * Storage failures throw, so they never read as "no photo".
     */
    private function photoUrl(string $path): ?string
    {
        if ($path === '') {
            return null;
        }
        $copy = $this->images->existingUrl($path);
        if ($copy !== null || preg_match('/\.(jpe?g|png)$/i', $path) !== 1) {
            return $copy;
        }

        return $this->images->originalUrl($path);
    }

    /** The display name of the brand page where there is one ("mykonos" is stored, "Mykonos" is shown). */
    private function brandName(Product $product): string
    {
        $brand = $product->brand;
        if ($brand === null) {
            return '';
        }
        $configured = $brand->slug ? config("catalog_collections.brands.{$brand->slug}.name") : null;

        return $this->text(is_string($configured) ? $configured : (string) $brand->name, self::BRAND_MAX);
    }

    /** Brand and size first, so the text always differs from the title; then the page description and notes. */
    private function description(Product $product, string $brand, ProductVariant $offer): string
    {
        $parts = [$offer->volume > 0 ? "{$brand}, {$offer->volume} ml." : "{$brand}."];
        $body = $this->text((string) $product->description, self::DESCRIPTION_MAX, keepLines: true);
        if ($body !== '') {
            $parts[] = $body;
        }
        $stored = is_array($product->fragrance_notes) ? $product->fragrance_notes : [];
        $notes = [];
        foreach (self::NOTE_LABELS as $group => $label) {
            $values = collect(is_array($stored[$group] ?? null) ? $stored[$group] : [$stored[$group] ?? null])
                ->filter(fn ($value) => is_string($value))
                ->map(fn (string $value) => $this->text($value, 200))
                ->filter()
                ->implode(', ');
            if ($values !== '') {
                $notes[] = "{$label}: {$values}";
            }
        }
        if ($notes !== []) {
            $parts[] = implode("\n", $notes);
        }

        return mb_substr(implode("\n\n", $parts), 0, self::DESCRIPTION_MAX);
    }

    /**
     * Stored plain text (the product page shows it escaped, as written) as feed text: no control characters, one line
     * unless $keepLines (then at most one empty line in a row), and no leading = + - @ that a spreadsheet would read as
     * a formula.
     */
    private function text(string $value, int $max, bool $keepLines = false): string
    {
        $value = str_replace(["\r\n", "\r"], "\n", $value);
        $value = (string) preg_replace('/[^\P{C}\n]+/u', ' ', $value);
        if ($keepLines) {
            $value = (string) preg_replace(['/[ \t]+/u', '/ *\n */u', '/\n{3,}/u'], [' ', "\n", "\n\n"], $value);
        } else {
            $value = (string) preg_replace('/\s+/u', ' ', $value);
        }
        $value = (string) preg_replace('/^[\s=+\-@]+/u', '', $value);

        return rtrim(mb_substr($value, 0, $max));
    }
}
