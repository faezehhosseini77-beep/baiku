<?php

use App\Enums\CategoryKind;
use App\Models\Category;
use App\Services\Catalog\CategoryService;
use Illuminate\Database\Migrations\Migration;

/**
 * Brings the categories of a running shop in line with the site menu: «روغن» becomes «روغن‌ها»
 * with «روغن موتور» and «روغن گیربکس» under it, and «سایر کالاها» exists.
 *
 * Data only, and only what is missing: a category the shop already has (by slug) is left as it
 * is, no product is moved, and an empty database stays empty (CatalogSeeder fills that one).
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Category::query()->doesntExist()) {
            return;
        }

        $categories = app(CategoryService::class);
        $add = function (array $data) use ($categories): void {
            if (Category::query()->where('slug', $data['slug'])->doesntExist()) {
                $categories->create($data);
            }
        };

        $add(['slug' => 'others', 'name' => 'سایر کالاها', 'kind' => CategoryKind::Other->value, 'sort_order' => 5]);

        $oils = Category::query()->where('slug', 'oils')->where('kind', CategoryKind::Oil)->whereNull('parent_id')->first();

        if ($oils === null) {
            return;
        }

        if (in_array($oils->name, ['روغن', 'روغن موتور'], true)) {
            $categories->update($oils, ['name' => 'روغن‌ها']); // also rebuilds the products' search text
        }

        $add(['slug' => 'engine-oils', 'name' => 'روغن موتور', 'parent_id' => $oils->id, 'sort_order' => 1]);
        $add(['slug' => 'gear-oils', 'name' => 'روغن گیربکس', 'parent_id' => $oils->id, 'sort_order' => 2]);
    }

    /**
     * Nothing to undo: the categories may have products by now.
     */
    public function down(): void {}
};
