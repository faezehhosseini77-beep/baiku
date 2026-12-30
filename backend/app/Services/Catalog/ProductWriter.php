<?php

namespace App\Services\Catalog;

use App\Enums\CategoryKind;
use App\Enums\OilBaseType;
use App\Enums\OilEngineType;
use App\Enums\TubeType;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator as ValidatorInstance;

/**
 * The only write path for products, their variants and their specs
 * (admin panel, seeders and imports all go through it).
 *
 * Payload:
 *   category_id, brand_id, name, slug, description, specs, is_active,
 *   is_featured, is_demo, sales_count, created_at (optional)
 *   oil: {engine_type, viscosity, api_grade, jaso_grade, base_type}   (oil products)
 *   variants: [{sku, label, price, compare_at_price, cost_price, stock_quantity,
 *               is_active, sort_order, tire: {...} (tires) | volume_ml (oils)}]
 *
 * Each variant entry is a full payload. Variants are matched by SKU;
 * variants missing from an update are left untouched (archive them
 * explicitly with is_active = false).
 *
 * cost_price is what the shop paid; null = not known. Without the key a saved cost stays as it
 * is (staff do not see it, so their form does not send it).
 *
 * stock_quantity is only the starting stock of a new variant. A saved variant's stock is
 * never written here: orders take and return stock at any moment (OrderPlacer,
 * OrderStatusChanger), so it changes only through StockAdjuster, which checks the count it
 * overwrites (stage 7-7).
 */
class ProductWriter
{
    private const PRODUCT_FIELDS = [
        'category_id',
        'brand_id',
        'name',
        'slug',
        'description',
        'specs',
        'is_active',
        'is_featured',
        'is_demo',
        'sales_count',
    ];

    private const VARIANT_FIELDS = [
        'label',
        'price',
        'compare_at_price',
        'cost_price',
        'stock_quantity',
        'is_active',
        'sort_order',
    ];

    private const TIRE_FIELDS = [
        'size',
        'width',
        'aspect_ratio',
        'rim_diameter',
        'tube_type',
        'production_date',
        'load_index',
        'speed_rating',
    ];

    private const OIL_FIELDS = ['engine_type', 'viscosity', 'api_grade', 'jaso_grade', 'base_type'];

    /** Field names in the writer's messages (shown in the panel under each field). */
    private const ATTRIBUTES = [
        'category_id' => 'دسته',
        'brand_id' => 'برند',
        'name' => 'نام',
        'slug' => 'نامک (slug)',
        'variants' => 'تنوع‌ها',
        'variants.*.sku' => 'SKU',
        'variants.*.label' => 'عنوان تنوع',
        'variants.*.price' => 'قیمت',
        'variants.*.compare_at_price' => 'قیمت قبل از تخفیف',
        'variants.*.cost_price' => 'قیمت خرید',
        'variants.*.stock_quantity' => 'موجودی',
        'variants.*.volume_ml' => 'حجم',
        'variants.*.tire' => 'مشخصات لاستیک',
        'variants.*.tire.size' => 'سایز',
        'variants.*.tire.width' => 'پهنا',
        'variants.*.tire.aspect_ratio' => 'نسبت ابعاد',
        'variants.*.tire.rim_diameter' => 'قطر رینگ',
        'variants.*.tire.tube_type' => 'نوع لاستیک',
        'variants.*.tire.production_date' => 'تاریخ تولید',
        'oil.engine_type' => 'نوع موتور',
        'oil.base_type' => 'پایه',
    ];

    public function __construct(private SearchTextBuilder $searchText) {}

    public function create(array $data): Product
    {
        $category = $this->findCategory($data['category_id'] ?? null);

        $this->validate($data, $category->kind, null);

        return DB::transaction(function () use ($data, $category) {
            $product = new Product(Arr::only($data, self::PRODUCT_FIELDS));
            $product->forceFill(['search_text' => '', 'search_compact' => '']);

            if (isset($data['created_at'])) {
                $product->created_at = $data['created_at'];
            }

            $product->save();

            $this->writeOilSpecs($product, $category->kind, $data);
            $this->writeVariants($product, $category->kind, $data['variants']);
            $this->searchText->rebuild($product);

            return $product->fresh();
        });
    }

    public function update(Product $product, array $data): Product
    {
        $kind = $product->category->kind;

        if (array_key_exists('category_id', $data) && (int) $data['category_id'] !== $product->category_id) {
            $target = $this->findCategory($data['category_id']);

            if ($target->kind !== $kind) {
                throw ValidationException::withMessages([
                    'category_id' => 'محصول فقط به دسته‌ای با همان نوع منتقل می‌شود.',
                ]);
            }
        }

        $this->validate($data, $kind, $product);

        return DB::transaction(function () use ($product, $kind, $data) {
            $product->fill(Arr::only($data, self::PRODUCT_FIELDS))->save();

            if (array_key_exists('oil', $data)) {
                $this->writeOilSpecs($product, $kind, $data);
            }

            $this->writeVariants($product, $kind, $data['variants'] ?? []);
            $this->searchText->rebuild($product);

            return $product->fresh();
        });
    }

    /**
     * Archive a product: hidden from the store, kept for order history.
     */
    public function archive(Product $product): Product
    {
        $product->forceFill(['is_active' => false])->save();

        return $product->fresh();
    }

    private function findCategory(mixed $id): Category
    {
        $category = is_numeric($id) ? Category::query()->find($id) : null;

        if ($category === null) {
            throw ValidationException::withMessages(['category_id' => 'دستهٔ انتخاب‌شده وجود ندارد.']);
        }

        return $category;
    }

    private function validate(array $data, CategoryKind $kind, ?Product $product): void
    {
        $creating = $product === null;
        $required = $creating ? 'required' : 'sometimes';

        $rules = [
            'category_id' => [$required, 'integer', Rule::exists('categories', 'id')],
            'brand_id' => ['sometimes', 'nullable', 'integer', Rule::exists('brands', 'id')],
            'name' => [$required, 'string', 'max:255'],
            'slug' => [$required, 'string', 'max:255', 'alpha_dash:ascii', Rule::unique('products', 'slug')->ignore($product?->id)],
            'description' => ['sometimes', 'nullable', 'string'],
            'specs' => ['sometimes', 'nullable', 'array'],
            'specs.*.label' => ['required', 'string', 'max:100'],
            'specs.*.value' => ['required', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
            'is_featured' => ['sometimes', 'boolean'],
            'is_demo' => ['sometimes', 'boolean'],
            'sales_count' => ['sometimes', 'integer', 'min:0'],
            'created_at' => ['sometimes', 'date'],

            'variants' => $creating ? ['required', 'array', 'min:1'] : ['sometimes', 'array'],
            'variants.*.sku' => ['required', 'string', 'max:64', 'distinct'],
            'variants.*.label' => ['sometimes', 'nullable', 'string', 'max:255'],
            'variants.*.price' => ['required', 'integer', 'min:0'],
            'variants.*.compare_at_price' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'variants.*.cost_price' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'variants.*.stock_quantity' => ['sometimes', 'integer', 'min:0'],
            'variants.*.is_active' => ['required', 'boolean'],
            'variants.*.sort_order' => ['sometimes', 'integer', 'min:0'],
        ];

        $rules += match ($kind) {
            CategoryKind::Tire => [
                'oil' => ['prohibited'],
                'variants.*.volume_ml' => ['prohibited'],
                'variants.*.tire' => ['required', 'array'],
                'variants.*.tire.size' => ['required', 'string', 'max:20'],
                'variants.*.tire.width' => ['required', 'numeric', 'gt:0', 'max:999.99'],
                'variants.*.tire.aspect_ratio' => ['present', 'nullable', 'integer', 'between:1,255'],
                'variants.*.tire.rim_diameter' => ['required', 'integer', 'between:1,255'],
                'variants.*.tire.tube_type' => ['required', Rule::enum(TubeType::class)],
                'variants.*.tire.production_date' => ['sometimes', 'nullable', 'string', 'max:30'],
                'variants.*.tire.load_index' => ['sometimes', 'nullable', 'string', 'max:5'],
                'variants.*.tire.speed_rating' => ['sometimes', 'nullable', 'string', 'max:3'],
            ],
            CategoryKind::Oil => [
                'oil' => [$required, 'array'],
                'oil.engine_type' => ['sometimes', 'nullable', Rule::enum(OilEngineType::class)],
                'oil.viscosity' => ['sometimes', 'nullable', 'string', 'max:20'],
                'oil.api_grade' => ['sometimes', 'nullable', 'string', 'max:10'],
                'oil.jaso_grade' => ['sometimes', 'nullable', 'string', 'max:10'],
                'oil.base_type' => ['sometimes', 'nullable', Rule::enum(OilBaseType::class)],
                'variants.*.tire' => ['prohibited'],
                'variants.*.volume_ml' => ['sometimes', 'nullable', 'integer', 'min:1'],
            ],
            default => [
                'oil' => ['prohibited'],
                'variants.*.tire' => ['prohibited'],
                'variants.*.volume_ml' => ['prohibited'],
            ],
        };

        $validator = Validator::make($data, $rules, attributes: self::ATTRIBUTES);

        $validator->after(function (ValidatorInstance $validator) use ($data, $product) {
            foreach ($data['variants'] ?? [] as $index => $variant) {
                if (! is_array($variant)) {
                    continue;
                }

                $price = $variant['price'] ?? null;
                $compareAt = $variant['compare_at_price'] ?? null;

                if (! empty($variant['is_active']) && is_numeric($price) && (int) $price <= 0) {
                    $validator->errors()->add("variants.{$index}.price", 'برای فعال‌کردن تنوع، قیمت بزرگ‌تر از صفر لازم است.');
                }

                if (is_numeric($price) && is_numeric($compareAt) && (int) $compareAt <= (int) $price) {
                    $validator->errors()->add("variants.{$index}.compare_at_price", 'قیمت قبل از تخفیف باید از قیمت بیشتر باشد.');
                }

                if (is_array($variant['tire'] ?? null)) {
                    $this->checkTireSize($validator, $index, $variant['tire']);
                }

                if (isset($variant['sku']) && is_string($variant['sku'])) {
                    $owner = ProductVariant::query()->where('sku', $variant['sku'])->value('product_id');

                    if ($owner !== null && (int) $owner !== $product?->id) {
                        $validator->errors()->add("variants.{$index}.sku", 'این SKU متعلق به محصول دیگری است.');
                    }
                }
            }
        });

        $validator->validate();
    }

    /**
     * The size label must be the one its parts make (TireSize), so filters on width, aspect
     * ratio and rim and the label a customer sees can never disagree.
     *
     * @param  array<string, mixed>  $tire
     */
    private function checkTireSize(ValidatorInstance $validator, int|string $index, array $tire): void
    {
        $width = $tire['width'] ?? null;
        $aspect = $tire['aspect_ratio'] ?? null;

        if (($problem = TireSize::problem($width, $aspect)) !== null) {
            $validator->errors()->add("variants.{$index}.tire.width", $problem);

            return;
        }

        $expected = TireSize::format($width, $aspect, $tire['rim_diameter'] ?? null);

        if ($expected !== null && ($tire['size'] ?? null) !== $expected) {
            $validator->errors()->add("variants.{$index}.tire.size", "سایز با پهنا، نسبت ابعاد و قطر رینگ نمی‌خواند؛ باید {$expected} باشد.");
        }
    }

    private function writeOilSpecs(Product $product, CategoryKind $kind, array $data): void
    {
        if ($kind !== CategoryKind::Oil) {
            return;
        }

        $product->oilSpec()->updateOrCreate([], Arr::only($data['oil'], self::OIL_FIELDS));
    }

    private function writeVariants(Product $product, CategoryKind $kind, array $variants): void
    {
        foreach ($variants as $data) {
            $variant = $product->variants()->firstOrNew(['sku' => $data['sku']]);
            $fields = $variant->exists ? array_diff(self::VARIANT_FIELDS, ['stock_quantity']) : self::VARIANT_FIELDS;
            $variant->fill(Arr::only($data, $fields))->save();

            if ($kind === CategoryKind::Tire) {
                $variant->tireSpec()->updateOrCreate([], Arr::only($data['tire'], self::TIRE_FIELDS));
            }

            // An oil without a volume has no row, so it is in no volume filter.
            if ($kind === CategoryKind::Oil && array_key_exists('volume_ml', $data)) {
                $data['volume_ml'] === null
                    ? $variant->oilVariantSpec()->delete()
                    : $variant->oilVariantSpec()->updateOrCreate([], ['volume_ml' => $data['volume_ml']]);
            }
        }
    }
}
