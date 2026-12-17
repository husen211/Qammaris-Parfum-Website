<?php

namespace App\Support;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\ProductCatalogImages;

/**
 * CAT-META-01 (Owner 2026-12-17): the WhatsApp Business catalog, filled from the Website without a second place to edit.
 *
 * Meta Commerce Manager fetches this CSV on a schedule. One row per published product that is not a tester (Meta lists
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

    private const TITLE_MAX = 200;

    private const DESCRIPTION_MAX = 5000;

    private const BRAND_MAX = 100;

    private const NOTE_LABELS = ['top' => 'Top notes', 'middle' => 'Middle notes', 'base' => 'Base notes'];

    public function __construct(private ProductCatalogImages $images) {}

    /** Testers are opened bottles; the Website only knows the main department, so the product name decides. */
    public static function isTester(string $name): bool
    {
        return preg_match('/\btesters?\b/iu', $name) === 1;
    }

    /** @return list<array<string, string>> rows keyed by COLUMNS */
    public function rows(): array
    {
        return Product::published()
            ->with(['brand:id,name,slug', 'category:id,name', 'activeOffer', 'primaryImage:id,product_id,image_path'])
            ->orderBy('id')
            ->get()
            ->reject(fn (Product $product) => self::isTester((string) $product->name))
            ->map(fn (Product $product) => $this->row($product))
            ->filter()
            ->values()
            ->all();
    }

    public function csv(): string
    {
        $handle = fopen('php://temp', 'r+b');
        fputcsv($handle, self::COLUMNS, ',', '"', '');
        foreach ($this->rows() as $row) {
            fputcsv($handle, array_map(fn (string $column) => $row[$column], self::COLUMNS), ',', '"', '');
        }
        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }

    /** @return array<string, string>|null */
    private function row(Product $product): ?array
    {
        $offer = $product->activeOffer;
        $price = $offer ? (int) round((float) $offer->price) : 0;
        $brand = $this->brandName($product);
        $title = $this->text((string) $product->name, self::TITLE_MAX);
        $image = $this->images->url($product->primaryImage?->image_path);
        if ($price <= 0 || $brand === '' || $title === '' || $image === null) {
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
            'link' => route('products.show', $product->slug),
            'image_link' => $image,
            'brand' => $brand,
            'gender' => match ($product->gender) {
                'Pria' => 'male', 'Wanita' => 'female', 'Unisex' => 'unisex', default => '',
            },
            'size' => $offer->volume > 0 ? $offer->volume.' ml' : '',
            'product_type' => $this->text((string) $product->category?->name, 750),
            'google_product_category' => self::GOOGLE_CATEGORY,
        ];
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
     * Stored text as plain feed text: no markup or control characters, one line unless $keepLines (then at most one
     * empty line in a row), and no leading = + @ that a spreadsheet would read as a formula.
     */
    private function text(string $value, int $max, bool $keepLines = false): string
    {
        $value = html_entity_decode(strip_tags(str_replace(["\r\n", "\r"], "\n", $value)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $value = (string) preg_replace('/[^\P{C}\n]+/u', ' ', $value);
        if ($keepLines) {
            $value = (string) preg_replace(['/[ \t]+/u', '/ *\n */u', '/\n{3,}/u'], [' ', "\n", "\n\n"], $value);
        } else {
            $value = (string) preg_replace('/\s+/u', ' ', $value);
        }
        $value = ltrim(trim($value), '=+@');

        return trim(mb_substr($value, 0, $max));
    }
}
