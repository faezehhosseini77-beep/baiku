<?php

namespace App\Services\Catalog;

use App\Models\Brand;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * The only write path for brands. Renaming a brand rebuilds the search
 * text of all its products in the same transaction.
 */
class BrandService
{
    public function __construct(private SearchTextBuilder $searchText) {}

    public function create(array $data): Brand
    {
        $this->validate($data, null);

        return Brand::query()->create(Arr::only($data, ['name', 'slug', 'is_active']));
    }

    public function update(Brand $brand, array $data): Brand
    {
        $this->validate($data, $brand);

        $renamed = array_key_exists('name', $data) && $data['name'] !== $brand->name;

        return DB::transaction(function () use ($brand, $data, $renamed) {
            $brand->fill(Arr::only($data, ['name', 'slug', 'is_active']))->save();

            if ($renamed) {
                $this->searchText->rebuildWhere(fn (Builder $query) => $query->where('brand_id', $brand->id));
            }

            return $brand->fresh();
        });
    }

    private function validate(array $data, ?Brand $brand): void
    {
        $required = $brand === null ? 'required' : 'sometimes';

        Validator::make($data, [
            'name' => [$required, 'string', 'max:255'],
            'slug' => [$required, 'string', 'max:255', 'alpha_dash:ascii', Rule::unique('brands', 'slug')->ignore($brand?->id)],
            'is_active' => ['sometimes', 'boolean'],
        ])->validate();
    }
}
