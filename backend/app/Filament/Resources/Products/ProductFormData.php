<?php

namespace App\Filament\Resources\Products;

use App\Enums\CategoryKind;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Catalog\TireSize;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Translates between the product form's state and ProductWriter's payload, and maps the
 * writer's error keys (variants.0.price) back onto the form's fields (data.variants.{key}.price).
 *
 * Variants of a saved product are matched by id, never by the SKU in the form: the SKU of a
 * saved variant is read-only (B-4: it must not change once orders point to it), so it is always
 * taken from the database. A saved variant missing from the form is left as it is: variants
 * are archived (is_active off), never deleted.
 *
 * The purchase cost is only for admins: for staff it is neither put in the form (Livewire sends
 * the whole form state to the browser) nor taken from it, so a saved cost stays as it is.
 */
final class ProductFormData
{
    /** @var array<int, CategoryKind|null> */
    private static array $kinds = [];

    /**
     * The kind of a category, remembered for the request: the form asks for it from many fields.
     */
    public static function kindOf(mixed $categoryId): ?CategoryKind
    {
        if (! is_numeric($categoryId)) {
            return null;
        }

        $id = (int) $categoryId;

        if (! array_key_exists($id, self::$kinds)) {
            self::$kinds[$id] = Category::query()->find($id)?->kind;
        }

        return self::$kinds[$id];
    }

    public static function flushKinds(): void
    {
        self::$kinds = [];
    }

    /**
     * Form state for an existing product.
     *
     * @return array<string, mixed>
     */
    public static function fromProduct(Product $product): array
    {
        $product->loadMissing(['oilSpec', 'variants' => fn ($query) => $query->orderBy('sort_order')->orderBy('id'), 'variants.tireSpec', 'variants.oilVariantSpec']);

        return [
            'category_id' => $product->category_id,
            'brand_id' => $product->brand_id,
            'name' => $product->name,
            'slug' => $product->slug,
            'description' => $product->description,
            'is_active' => $product->is_active,
            'is_featured' => $product->is_featured,
            'specs' => array_values($product->specs ?? []),
            'oil' => $product->oilSpec ? [
                'engine_type' => $product->oilSpec->engine_type?->value,
                'viscosity' => $product->oilSpec->viscosity,
                'api_grade' => $product->oilSpec->api_grade,
                'jaso_grade' => $product->oilSpec->jaso_grade,
                'base_type' => $product->oilSpec->base_type?->value,
            ] : [],
            'variants' => $product->variants->map(fn (ProductVariant $variant) => [
                'id' => $variant->id,
                'sku' => $variant->sku,
                'label' => $variant->label,
                'price' => $variant->price,
                'compare_at_price' => $variant->compare_at_price,
                ...(self::seesCosts() ? ['cost_price' => $variant->cost_price] : []),
                'stock_quantity' => $variant->stock_quantity,
                'is_active' => $variant->is_active,
                'volume_ml' => $variant->oilVariantSpec?->volume_ml,
                'tire' => $variant->tireSpec ? [
                    'width' => self::plainWidth($variant->tireSpec->width, $variant->tireSpec->aspect_ratio),
                    'aspect_ratio' => $variant->tireSpec->aspect_ratio,
                    'rim_diameter' => $variant->tireSpec->rim_diameter,
                    'tube_type' => $variant->tireSpec->tube_type?->value,
                    'production_date' => $variant->tireSpec->production_date,
                    'load_index' => $variant->tireSpec->load_index,
                    'speed_rating' => $variant->tireSpec->speed_rating,
                ] : [],
            ])->all(),
        ];
    }

    /**
     * ProductWriter payload from the form state.
     *
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    public static function toPayload(array $state, ?Product $product = null): array
    {
        $kind = $product?->category->kind ?? self::kindOf($state['category_id'] ?? null);

        $payload = [
            'category_id' => $state['category_id'] ?? null,
            'brand_id' => $state['brand_id'] ?? null,
            'name' => self::text($state['name'] ?? null),
            'slug' => self::text($state['slug'] ?? null),
            'description' => self::text($state['description'] ?? null),
            'is_active' => (bool) ($state['is_active'] ?? false),
            'is_featured' => (bool) ($state['is_featured'] ?? false),
            'specs' => self::specs($state['specs'] ?? []),
        ];

        if ($kind === CategoryKind::Oil) {
            $payload['oil'] = array_map(self::text(...), array_intersect_key(
                (array) ($state['oil'] ?? []),
                array_flip(['engine_type', 'viscosity', 'api_grade', 'jaso_grade', 'base_type']),
            ));
        }

        $saved = $product?->variants()->pluck('sku', 'id')->all() ?? [];
        $payload['variants'] = [];

        foreach (array_values((array) ($state['variants'] ?? [])) as $position => $item) {
            $id = $item['id'] ?? null;

            // An id that is not one of this product's variants is ignored, so a tampered form
            // cannot take over another product's variant.
            $sku = ($id !== null && isset($saved[$id])) ? $saved[$id] : self::text($item['sku'] ?? null);

            $variant = [
                'sku' => $sku,
                'label' => self::text($item['label'] ?? null),
                'price' => self::integer($item['price'] ?? null),
                'compare_at_price' => self::integer($item['compare_at_price'] ?? null),
                'stock_quantity' => self::integer($item['stock_quantity'] ?? null) ?? 0,
                'is_active' => (bool) ($item['is_active'] ?? false),
                'sort_order' => $position,
            ];

            if (self::seesCosts()) {
                $variant['cost_price'] = self::integer($item['cost_price'] ?? null);
            }

            if ($kind === CategoryKind::Tire) {
                $tire = (array) ($item['tire'] ?? []);
                $aspect = self::integer($tire['aspect_ratio'] ?? null);

                $variant['tire'] = [
                    'size' => self::tireSize($tire['width'] ?? null, $aspect, $tire['rim_diameter'] ?? null),
                    'width' => $tire['width'] ?? null,
                    'aspect_ratio' => $aspect,
                    'rim_diameter' => self::integer($tire['rim_diameter'] ?? null),
                    'tube_type' => $tire['tube_type'] ?? null,
                    'production_date' => self::text($tire['production_date'] ?? null),
                    'load_index' => self::text($tire['load_index'] ?? null),
                    'speed_rating' => self::text($tire['speed_rating'] ?? null),
                ];

                $variant['label'] ??= TireSize::format($variant['tire']['width'], $aspect, $variant['tire']['rim_diameter']);
            }

            if ($kind === CategoryKind::Oil) {
                $variant['volume_ml'] = self::integer($item['volume_ml'] ?? null);
            }

            $payload['variants'][] = $variant;
        }

        return $payload;
    }

    /**
     * Rethrows the writer's errors under the form field each one belongs to.
     *
     * @param  array<string, mixed>  $state
     */
    public static function mapErrors(ValidationException $exception, array $state): ValidationException
    {
        $variantKeys = array_keys((array) ($state['variants'] ?? []));
        $specKeys = array_keys((array) ($state['specs'] ?? []));
        $messages = [];

        foreach ($exception->errors() as $field => $fieldMessages) {
            $target = preg_replace_callback(
                '/^(variants|specs)\.(\d+)\./',
                function (array $match) use ($variantKeys, $specKeys) {
                    $keys = $match[1] === 'variants' ? $variantKeys : $specKeys;

                    return $match[1].'.'.($keys[(int) $match[2]] ?? $match[2]).'.';
                },
                $field,
            );

            // The size label is built from width, aspect ratio and rim; its errors show under width.
            $target = preg_replace('/\.tire\.size$/', '.tire.width', $target);
            // The writer reports a variant's tire block as a whole; show it on the first tire field.
            $target = preg_replace('/\.tire$/', '.tire.width', $target);

            $messages["data.{$target}"] = array_merge($messages["data.{$target}"] ?? [], $fieldMessages);
        }

        return ValidationException::withMessages($messages);
    }

    /**
     * The size label for the writer. When the parts do not make a size (90.5/90-17), the raw
     * parts are passed on so the writer reports what is wrong with them instead of "size required".
     */
    private static function tireSize(mixed $width, mixed $aspect, mixed $rim): ?string
    {
        if (! is_numeric($width) || ! is_numeric($rim)) {
            return null;
        }

        return TireSize::format($width, $aspect, $rim) ?? $width.($aspect === null ? '' : '/'.$aspect).'-'.$rim;
    }

    public static function seesCosts(): bool
    {
        return auth()->user()?->canSeeCosts() ?? false;
    }

    public static function newSku(): string
    {
        return 'BK-'.Str::upper(Str::random(8));
    }

    private static function plainWidth(mixed $width, ?int $aspect): string
    {
        return $aspect === null
            ? number_format((float) $width, 2, '.', '')
            : (string) (int) round((float) $width);
    }

    /**
     * @return list<array{label: string, value: string}>|null
     */
    private static function specs(mixed $specs): ?array
    {
        $rows = [];

        foreach ((array) $specs as $row) {
            $label = self::text($row['label'] ?? null);
            $value = self::text($row['value'] ?? null);

            if ($label !== null || $value !== null) {
                $rows[] = ['label' => $label, 'value' => $value];
            }
        }

        return $rows === [] ? null : $rows;
    }

    private static function text(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private static function integer(mixed $value): mixed
    {
        $value = self::text($value);

        if ($value === null) {
            return null;
        }

        return ctype_digit($value) ? (int) $value : $value; // anything else is left for the writer to reject
    }
}
