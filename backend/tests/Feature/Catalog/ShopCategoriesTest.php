<?php

namespace Tests\Feature\Catalog;

use App\Enums\CategoryKind;
use App\Filament\Resources\Products\Pages\CreateProduct;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Catalog\CategoryService;
use Database\Seeders\CatalogSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The categories of the site menu: the migration that adds the missing ones to a running shop,
 * choosing them in the panel, and what each category page then gets from the API.
 */
class ShopCategoriesTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_migration_completes_a_running_shop_and_moves_nothing(): void
    {
        $oils = Category::factory()->oil()->create(['slug' => 'oils', 'name' => 'روغن', 'sort_order' => 2]);
        $oil = Product::factory()->oil()->create(['category_id' => $oils->id, 'name' => 'بهران']);

        $this->migrateCategories();
        $this->migrateCategories(); // a second run adds nothing

        $this->assertSame('روغن‌ها', $oils->fresh()->name);
        $this->assertSame(['روغن موتور', 'روغن گیربکس'], $oils->children()->orderBy('sort_order')->pluck('name')->all());
        $this->assertSame(['engine-oils', 'gear-oils'], $oils->children()->where('kind', 'oil')->where('is_active', true)->orderBy('sort_order')->pluck('slug')->all());
        $this->assertSame(CategoryKind::Other, Category::query()->where('slug', 'others')->sole()->kind);
        $this->assertSame(4, Category::query()->count());
        $this->assertSame($oils->id, $oil->fresh()->category_id);
        $this->assertStringContainsString('روغن‌ها', $oil->fresh()->search_text);
    }

    public function test_the_migration_keeps_what_the_shop_has_set_and_leaves_an_empty_database_empty(): void
    {
        $this->migrateCategories();
        $this->assertSame(0, Category::query()->count());

        $oils = Category::factory()->oil()->create(['slug' => 'oils', 'name' => 'روغن و روانکار']);
        Category::factory()->create(['slug' => 'others', 'name' => 'متفرقه', 'kind' => CategoryKind::Accessory]);
        $this->migrateCategories();

        $this->assertSame('روغن و روانکار', $oils->fresh()->name);
        $this->assertSame('متفرقه', Category::query()->where('slug', 'others')->sole()->name);
    }

    public function test_the_site_menu_uses_the_same_slugs_and_names(): void
    {
        $this->seed(CatalogSeeder::class);
        $menu = (string) file_get_contents(base_path('../src/js/categories.js'));

        foreach (CatalogSeeder::CATEGORIES as $slug => [$kind, $name]) {
            $this->assertMatchesRegularExpression('/kind: "'.$kind->value.'",\s+slug: "'.$slug.'",\s+label: "'.$name.'"/u', $menu);
        }
        foreach (CatalogSeeder::OIL_SUBCATEGORIES as $slug => [$name]) {
            $this->assertStringContainsString("\"{$slug}\", \"{$name}\"", $menu);
        }
    }

    public function test_a_product_goes_straight_to_an_oil_subcategory_or_others_in_the_panel(): void
    {
        $this->seed(CatalogSeeder::class);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->admin()->create());

        $gear = $this->category('gear-oils');
        $this->createInPanel($gear, 'gear-oil');
        $this->createInPanel($this->category('others'), 'phone-holder');

        $this->assertSame(['gear-oil'], $this->slugs('gear-oils'));
        $this->assertSame(['phone-holder'], $this->slugs('others'));
        $this->assertContains('gear-oil', $this->slugs('oils'), 'the main category lists its subcategories too');
        $this->assertNotContains('gear-oil', $this->slugs('engine-oils'));

        // An oil that was added before the subcategories is moved by editing it.
        $old = Product::factory()->oil()->create(['category_id' => $this->category('oils')->id, 'slug' => 'old-oil']);
        $this->assertNotContains('old-oil', $this->slugs('engine-oils'));
        Livewire::test(EditProduct::class, ['record' => $old->getRouteKey()])
            ->fillForm(['category_id' => $this->category('engine-oils')->id])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertContains('old-oil', $this->slugs('engine-oils'));
    }

    public function test_the_parts_page_gets_its_products_and_filters(): void
    {
        $this->seed(CatalogSeeder::class);
        Product::factory()->has(ProductVariant::factory(), 'variants')->create(['category_id' => $this->category('parts')->id, 'slug' => 'brake-shoe']);

        $this->assertSame(['brake-shoe'], $this->slugs('parts'));
        $this->getJson('/api/v1/categories/parts/filters')->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.groups.0.key', 'brand');
    }

    public function test_a_gear_oil_is_not_found_as_an_engine_oil(): void
    {
        $this->seed(CatalogSeeder::class);
        $oil = Product::factory()->oil()->create(['category_id' => $this->category('gear-oils')->id, 'name' => 'بهران', 'slug' => 'gear']);
        $categories = app(CategoryService::class);
        $categories->update($this->category('gear-oils'), ['name' => 'گیربکس']);
        $categories->update($this->category('gear-oils'), ['name' => 'روغن گیربکس']);

        $this->assertStringContainsString('روغن گیربکس', $oil->fresh()->search_text);
        $this->assertStringNotContainsString('روغن موتور', $oil->fresh()->search_text);

        $categories->update($this->category('gear-oils'), ['parent_id' => null]);
        $this->assertStringContainsString('روغن موتور', $oil->fresh()->search_text, 'moving the category rebuilds it');
    }

    private function migrateCategories(): void
    {
        (require database_path('migrations/2027_01_01_100001_add_others_and_oil_subcategories.php'))->up();
    }

    private function category(string $slug): Category
    {
        return Category::query()->where('slug', $slug)->sole();
    }

    private function createInPanel(Category $category, string $slug): void
    {
        Livewire::test(CreateProduct::class)
            ->fillForm([
                'category_id' => $category->id,
                'name' => 'کالای آزمایشی',
                'slug' => $slug,
                'variants' => [['sku' => strtoupper($slug), 'price' => '450000', 'is_active' => true]],
            ])
            ->call('create')
            ->assertHasNoFormErrors();
    }

    /**
     * @return list<string> the products the site lists for a category
     */
    private function slugs(string $category): array
    {
        return $this->getJson("/api/v1/products?category={$category}&per_page=48")->assertOk()->json('data.*.slug');
    }
}
