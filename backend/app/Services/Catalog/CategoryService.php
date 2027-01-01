<?php

namespace App\Services\Catalog;

use App\Enums\CategoryKind;
use App\Models\Category;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The only write path for categories.
 *
 * Rules (architecture B-4-7): a child takes its parent's kind (also enforced
 * by the composite foreign key), at most two levels, a category cannot be its
 * own parent, and the kind of a category that has products or children is
 * immutable. Renaming or moving rebuilds the search text of the category's products.
 */
class CategoryService
{
    public function __construct(private SearchTextBuilder $searchText) {}

    public function create(array $data): Category
    {
        $this->validateFields($data, null);

        $parent = $this->resolveParent($data['parent_id'] ?? null, null);
        $kind = $this->resolveKind($data, $parent);

        return DB::transaction(fn () => Category::query()->create([
            ...Arr::only($data, ['slug', 'name', 'sort_order', 'is_active']),
            'parent_id' => $parent?->id,
            'kind' => $kind,
        ]));
    }

    public function update(Category $category, array $data): Category
    {
        $this->validateFields($data, $category);

        $parentId = array_key_exists('parent_id', $data) ? $data['parent_id'] : $category->parent_id;
        $parent = $this->resolveParent($parentId, $category);

        if ($parent !== null && $category->children()->exists()) {
            throw ValidationException::withMessages([
                'parent_id' => 'دسته‌ای که زیردسته دارد نمی‌تواند زیردستهٔ دستهٔ دیگری شود (حداکثر دو سطح).',
            ]);
        }

        // Without an explicit kind, a child takes its parent's kind and a root keeps its own.
        $kindData = array_key_exists('kind', $data) ? $data : ($parent !== null ? [] : ['kind' => $category->kind]);
        $kind = $this->resolveKind($kindData, $parent);

        if ($kind !== $category->kind && ($category->products()->exists() || $category->children()->exists())) {
            throw ValidationException::withMessages([
                'kind' => 'نوع دسته‌ای که محصول یا زیردسته دارد قابل تغییر نیست.',
            ]);
        }

        // The search text has the category's name, and for oils whether it is a subcategory.
        $searchChanged = (array_key_exists('name', $data) && $data['name'] !== $category->name)
            || $category->isRoot() !== ($parent === null);

        return DB::transaction(function () use ($category, $data, $parent, $kind, $searchChanged) {
            $category->fill([
                ...Arr::only($data, ['slug', 'name', 'sort_order', 'is_active']),
                'parent_id' => $parent?->id,
                'kind' => $kind,
            ])->save();

            if ($searchChanged) {
                $this->searchText->rebuildWhere(fn (Builder $query) => $query->where('category_id', $category->id));
            }

            return $category->fresh();
        });
    }

    private function validateFields(array $data, ?Category $category): void
    {
        $required = $category === null ? 'required' : 'sometimes';

        Validator::make($data, [
            'name' => [$required, 'string', 'max:255'],
            'slug' => [$required, 'string', 'max:255', 'alpha_dash:ascii', Rule::unique('categories', 'slug')->ignore($category?->id)],
            'parent_id' => ['sometimes', 'nullable', 'integer'],
            'kind' => ['sometimes', 'nullable', Rule::enum(CategoryKind::class)],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
        ])->validate();
    }

    private function resolveParent(mixed $parentId, ?Category $category): ?Category
    {
        if ($parentId === null) {
            return null;
        }

        if ($category !== null && (int) $parentId === $category->id) {
            throw ValidationException::withMessages(['parent_id' => 'دسته نمی‌تواند والد خودش باشد.']);
        }

        $parent = Category::query()->find($parentId);

        if ($parent === null) {
            throw ValidationException::withMessages(['parent_id' => 'دستهٔ والد وجود ندارد.']);
        }

        if (! $parent->isRoot()) {
            throw ValidationException::withMessages(['parent_id' => 'حداکثر دو سطح دسته مجاز است.']);
        }

        return $parent;
    }

    private function resolveKind(array $data, ?Category $parent): CategoryKind
    {
        $given = $data['kind'] ?? null;
        $given = $given instanceof CategoryKind ? $given : ($given !== null ? CategoryKind::from($given) : null);

        if ($parent !== null) {
            if ($given !== null && $given !== $parent->kind) {
                throw ValidationException::withMessages(['kind' => 'نوع زیردسته باید با نوع دستهٔ والد یکی باشد.']);
            }

            return $parent->kind;
        }

        if ($given === null) {
            throw ValidationException::withMessages(['kind' => 'نوع دستهٔ اصلی لازم است.']);
        }

        return $given;
    }
}
