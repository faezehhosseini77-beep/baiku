<?php

namespace App\Services\Catalog;

use App\Enums\CategoryKind;
use App\Models\Product;
use App\Models\ProductVariant;
use Closure;
use Illuminate\Database\Eloquent\Builder;

/**
 * Builds and stores products.search_text and products.search_compact.
 *
 * The normalization mirrors normalizeText() and compactText() in
 * src/js/utils.js, and the source fields mirror searchText in
 * src/js/tires-page.js and src/js/oils-page.js, so server search behaves
 * like the current frontend search.
 */
class SearchTextBuilder
{
    private const DIGITS = [
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
        '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
        '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
    ];

    public static function normalize(string $text): string
    {
        $text = strtr($text, self::DIGITS);
        $text = str_replace(['ي', 'ك'], ['ی', 'ک'], $text);
        $text = preg_replace('/[\x{2010}\x{2011}\x{2013}\x{2014}\x{2212}]/u', '-', $text);
        $text = mb_strtolower($text);
        $text = preg_replace('/\s+/u', ' ', $text);

        return trim($text);
    }

    public static function compact(string $normalized): string
    {
        return preg_replace('/[\s\-\/.]/u', '', $normalized);
    }

    /**
     * The search text a product should have, as [search_text, search_compact].
     *
     * @return array{0: string, 1: string}
     */
    public function expected(Product $product): array
    {
        $product->load([
            'category',
            'brand',
            'oilSpec',
            'activeVariants.tireSpec',
            'activeVariants.oilVariantSpec',
        ]);

        $text = self::normalize(implode(' ', array_filter(
            $this->parts($product),
            fn ($part) => $part !== null && $part !== '',
        )));

        return [$text, self::compact($text)];
    }

    public function isStale(Product $product): bool
    {
        [$text, $compact] = $this->expected($product);

        return $product->search_text !== $text || $product->search_compact !== $compact;
    }

    public function rebuild(Product $product): void
    {
        [$text, $compact] = $this->expected($product);

        $product->forceFill(['search_text' => $text, 'search_compact' => $compact])->saveQuietly();
    }

    /**
     * Rebuild every product matched by the given query constraint, in chunks.
     */
    public function rebuildWhere(Closure $constraint): int
    {
        $count = 0;

        Product::query()->where($constraint)->chunkById(200, function ($products) use (&$count) {
            foreach ($products as $product) {
                $this->rebuild($product);
                $count++;
            }
        });

        return $count;
    }

    public function rebuildAll(): int
    {
        return $this->rebuildWhere(fn (Builder $query) => $query);
    }

    /**
     * @return array<int, string|null>
     */
    private function parts(Product $product): array
    {
        $kind = $product->category->kind;

        $parts = [
            $product->name,
            $product->brand?->name,
            $product->category->name,
            match ($kind) {
                CategoryKind::Tire => 'لاستیک',
                // A subcategory says which oil it is («روغن گیربکس»), so a gear oil is not found as an engine oil.
                CategoryKind::Oil => $product->category->isRoot() ? 'روغن موتور' : 'روغن',
                default => null,
            },
        ];

        if ($kind === CategoryKind::Oil && $product->oilSpec !== null) {
            $oil = $product->oilSpec;
            $parts[] = $oil->engine_type?->value;
            $parts[] = $oil->viscosity;
            $parts[] = $oil->api_grade !== null ? 'API '.$oil->api_grade : null;
            $parts[] = $oil->jaso_grade !== null ? 'JASO '.$oil->jaso_grade : null;
            $parts[] = $oil->base_type?->label();
        }

        foreach ($product->activeVariants as $variant) {
            array_push($parts, ...$this->variantParts($variant));
        }

        return $parts;
    }

    /**
     * @return array<int, string|null>
     */
    private function variantParts(ProductVariant $variant): array
    {
        $parts = [$variant->label];

        if ($variant->tireSpec !== null) {
            $tire = $variant->tireSpec;
            array_push(
                $parts,
                $tire->size,
                $tire->displayWidth(),
                $tire->aspect_ratio !== null ? (string) $tire->aspect_ratio : null,
                'رینگ '.$tire->rim_diameter,
                $tire->tube_type->label(),
            );
        }

        if ($variant->oilVariantSpec !== null) {
            $parts[] = $variant->oilVariantSpec->displayVolume();
        }

        return $parts;
    }
}
