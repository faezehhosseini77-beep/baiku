<?php

namespace Tests\Feature\Catalog;

use App\Enums\CategoryKind;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Services\Catalog\BrandService;
use App\Services\Catalog\CategoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CategoryServiceTest extends TestCase
{
    use RefreshDatabase;

    private CategoryService $categories;

    protected function setUp(): void
    {
        parent::setUp();

        $this->categories = $this->app->make(CategoryService::class);
    }

    public function test_root_category_needs_a_kind(): void
    {
        $this->assertValidationError('kind', fn () => $this->categories->create(['name' => 'لاستیک', 'slug' => 'tires']));

        $root = $this->categories->create(['name' => 'لاستیک', 'slug' => 'tires', 'kind' => 'tire']);

        $this->assertSame(CategoryKind::Tire, $root->kind);
        $this->assertNull($root->parent_id);
    }

    public function test_child_takes_its_parent_kind(): void
    {
        $root = Category::factory()->tire()->create();

        $child = $this->categories->create(['name' => 'جلو', 'slug' => 'front-tires', 'parent_id' => $root->id]);

        $this->assertSame(CategoryKind::Tire, $child->kind);
        $this->assertSame($root->id, $child->parent_id);
    }

    public function test_child_cannot_have_a_different_kind(): void
    {
        $root = Category::factory()->tire()->create();

        $this->assertValidationError('kind', fn () => $this->categories->create([
            'name' => 'روغن', 'slug' => 'oils', 'parent_id' => $root->id, 'kind' => 'oil',
        ]));
    }

    public function test_depth_is_limited_to_two_levels(): void
    {
        $root = Category::factory()->tire()->create();
        $child = Category::factory()->childOf($root)->create();

        $this->assertValidationError('parent_id', fn () => $this->categories->create([
            'name' => 'نوه', 'slug' => 'grandchild', 'parent_id' => $child->id,
        ]));
    }

    public function test_parent_must_exist_and_slug_must_be_unique(): void
    {
        Category::factory()->create(['slug' => 'taken']);

        $this->assertValidationError('parent_id', fn () => $this->categories->create([
            'name' => 'x', 'slug' => 'x', 'parent_id' => 999_999,
        ]));
        $this->assertValidationError('slug', fn () => $this->categories->create([
            'name' => 'x', 'slug' => 'taken', 'kind' => 'part',
        ]));
    }

    public function test_category_cannot_be_its_own_parent(): void
    {
        $root = Category::factory()->create();

        $this->assertValidationError('parent_id', fn () => $this->categories->update($root, ['parent_id' => $root->id]));
    }

    public function test_category_with_children_cannot_become_a_child(): void
    {
        $root = Category::factory()->create();
        Category::factory()->childOf($root)->create();
        $otherRoot = Category::factory()->create();

        $this->assertValidationError('parent_id', fn () => $this->categories->update($root, ['parent_id' => $otherRoot->id]));
    }

    public function test_empty_root_can_move_under_a_parent_and_take_its_kind(): void
    {
        $tires = Category::factory()->tire()->create();
        $empty = Category::factory()->create();

        $moved = $this->categories->update($empty, ['parent_id' => $tires->id]);

        $this->assertSame($tires->id, $moved->parent_id);
        $this->assertSame(CategoryKind::Tire, $moved->kind);
    }

    public function test_kind_of_an_empty_root_can_change(): void
    {
        $root = Category::factory()->create();

        $updated = $this->categories->update($root, ['kind' => 'accessory']);

        $this->assertSame(CategoryKind::Accessory, $updated->kind);
    }

    public function test_kind_is_immutable_when_the_category_has_products_or_children(): void
    {
        $withProduct = Category::factory()->tire()->create();
        Product::factory()->create(['category_id' => $withProduct->id]);

        $withChild = Category::factory()->oil()->create();
        Category::factory()->childOf($withChild)->create();

        $this->assertValidationError('kind', fn () => $this->categories->update($withProduct, ['kind' => 'oil']));
        $this->assertValidationError('kind', fn () => $this->categories->update($withChild, ['kind' => 'part']));
    }

    public function test_category_with_products_cannot_move_under_a_parent_of_another_kind(): void
    {
        $tires = Category::factory()->tire()->create();
        $parts = Category::factory()->create();
        Product::factory()->create(['category_id' => $parts->id]);

        $this->assertValidationError('kind', fn () => $this->categories->update($parts, ['parent_id' => $tires->id]));
        $this->assertNull($parts->fresh()->parent_id);
    }

    public function test_child_can_move_back_to_root_keeping_its_kind(): void
    {
        $root = Category::factory()->oil()->create();
        $child = Category::factory()->childOf($root)->create();

        $updated = $this->categories->update($child, ['parent_id' => null]);

        $this->assertNull($updated->parent_id);
        $this->assertSame(CategoryKind::Oil, $updated->kind);
    }

    public function test_brand_service_creates_and_validates_brands(): void
    {
        $brands = $this->app->make(BrandService::class);

        $brand = $brands->create(['name' => 'Kenda', 'slug' => 'kenda']);
        $this->assertInstanceOf(Brand::class, $brand);
        $this->assertTrue($brand->fresh()->is_active);

        $this->assertValidationError('slug', fn () => $brands->create(['name' => 'Kenda 2', 'slug' => 'kenda']));

        $updated = $brands->update($brand, ['slug' => 'kenda', 'is_active' => false]);
        $this->assertFalse($updated->is_active);
    }

    private function assertValidationError(string $key, callable $callback): void
    {
        try {
            $callback();
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($key, $exception->errors(), 'Errors: '.json_encode($exception->errors(), JSON_UNESCAPED_UNICODE));

            return;
        }

        $this->fail("Expected a validation error for [{$key}].");
    }
}
