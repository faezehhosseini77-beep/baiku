<?php

namespace Tests\Feature\Admin;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

/**
 * B-7-5 and stage 6 decision 2: staff only look at categories and brands, admin changes them;
 * staff and admin both manage products.
 * Checked through the real URLs, since a hidden button is not a permission.
 */
class CatalogAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_every_panel_resource_has_a_policy(): void
    {
        $resources = Filament::getPanel('admin')->getResources();
        $this->assertNotEmpty($resources);

        foreach ($resources as $resource) {
            $this->assertNotNull(Gate::getPolicyFor($resource::getModel()), "{$resource} has no policy");
        }
    }

    public function test_staff_can_open_the_lists_but_not_create_or_edit_by_direct_url(): void
    {
        $category = Category::factory()->create();
        $brand = Brand::factory()->create();
        $this->actingAs(User::factory()->staff()->create());

        $this->get('/admin/categories')->assertOk()->assertSee($category->name);
        $this->get('/admin/brands')->assertOk()->assertSee($brand->name);

        $this->get('/admin/categories/create')->assertForbidden();
        $this->get("/admin/categories/{$category->id}/edit")->assertForbidden();
        $this->get('/admin/brands/create')->assertForbidden();
        $this->get("/admin/brands/{$brand->id}/edit")->assertForbidden();
    }

    public function test_staff_manage_products_and_customers_get_403(): void
    {
        $product = Product::factory()->tire()->create();

        $this->actingAs(User::factory()->staff()->create());
        foreach (['/admin/products', '/admin/products/create', "/admin/products/{$product->id}/edit"] as $url) {
            $this->get($url)->assertOk();
        }

        $this->actingAs(User::factory()->create());
        foreach (['/admin/products', '/admin/products/create', "/admin/products/{$product->id}/edit"] as $url) {
            $this->get($url)->assertForbidden();
        }
    }

    public function test_admin_can_open_every_page(): void
    {
        $category = Category::factory()->create();
        $brand = Brand::factory()->create();
        $this->actingAs(User::factory()->admin()->create());

        foreach (['/admin/categories', '/admin/categories/create', "/admin/categories/{$category->id}/edit",
            '/admin/brands', '/admin/brands/create', "/admin/brands/{$brand->id}/edit"] as $url) {
            $this->get($url)->assertOk();
        }
    }

    public function test_a_customer_gets_403_everywhere(): void
    {
        $category = Category::factory()->create();
        $this->actingAs(User::factory()->create());

        $this->get('/admin/categories')->assertForbidden();
        $this->get("/admin/categories/{$category->id}/edit")->assertForbidden();
        $this->get('/admin/brands')->assertForbidden();
    }

    public function test_policy_rules(): void
    {
        $admin = User::factory()->admin()->create();
        $staff = User::factory()->staff()->create();
        $customer = User::factory()->create();

        $empty = Category::factory()->create();
        $used = Product::factory()->create()->category;
        $parent = Category::factory()->create();
        Category::factory()->create(['parent_id' => $parent->id, 'kind' => $parent->kind]);
        $brandEmpty = Brand::factory()->create();
        $brandUsed = Product::factory()->create(['brand_id' => Brand::factory()])->brand;

        foreach ([$empty, $brandEmpty] as $model) {
            $this->assertTrue($staff->can('view', $model));
            $this->assertFalse($staff->can('update', $model));
            $this->assertFalse($staff->can('delete', $model));
            $this->assertFalse($customer->can('view', $model));
            $this->assertTrue($admin->can('update', $model));
            $this->assertTrue($admin->can('delete', $model));
        }

        $this->assertFalse($staff->can('create', Category::class));
        $this->assertFalse($staff->can('create', Brand::class));
        $this->assertTrue($admin->can('create', Category::class));

        $this->assertFalse($admin->can('delete', $used), 'category with products');
        $this->assertFalse($admin->can('delete', $parent), 'category with subcategories');
        $this->assertFalse($admin->can('delete', $brandUsed), 'brand with products');
        $this->assertFalse($admin->can('deleteAny', Category::class));
    }
}
