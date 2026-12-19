<?php

namespace Tests\Feature\Admin;

use App\Enums\CategoryKind;
use App\Filament\Resources\Categories\Pages\CreateCategory;
use App\Filament\Resources\Categories\Pages\EditCategory;
use App\Filament\Resources\Categories\Pages\ListCategories;
use App\Filament\Support\ServiceErrors;
use App\Http\Middleware\UsePanelLocale;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Filament\Actions\DeleteAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class CategoryAdminTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->admin()->create());
    }

    public function test_admin_creates_a_main_category(): void
    {
        Livewire::test(CreateCategory::class)
            ->fillForm(['name' => 'کلاه کاسکت', 'slug' => 'helmets', 'kind' => 'accessory', 'sort_order' => 5, 'is_active' => true])
            ->call('create')
            ->assertHasNoFormErrors();

        $category = Category::where('slug', 'helmets')->sole();
        $this->assertSame(CategoryKind::Accessory, $category->kind);
        $this->assertNull($category->parent_id);
        $this->assertSame(5, $category->sort_order);
    }

    public function test_a_subcategory_takes_its_parents_kind(): void
    {
        $parent = Category::factory()->create(['kind' => CategoryKind::Tire]);

        Livewire::test(CreateCategory::class)
            ->fillForm(['name' => 'لاستیک جلو', 'slug' => 'front-tires', 'parent_id' => $parent->id])
            ->assertFormFieldIsDisabled('kind')
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame(CategoryKind::Tire, Category::where('slug', 'front-tires')->sole()->kind);
    }

    public function test_validation_errors_show_under_their_fields(): void
    {
        Category::factory()->create(['slug' => 'taken']);

        Livewire::test(CreateCategory::class)
            ->fillForm(['name' => '', 'slug' => 'taken', 'kind' => null])
            ->call('create')
            ->assertHasFormErrors(['name' => 'required', 'slug' => 'unique', 'kind' => 'required']);

        Livewire::test(CreateCategory::class)
            ->fillForm(['name' => 'x', 'slug' => 'با فاصله', 'kind' => 'tire'])
            ->call('create')
            ->assertHasFormErrors(['slug']);
    }

    public function test_panel_validation_messages_are_persian(): void
    {
        $this->assertContains(UsePanelLocale::class, Livewire::getPersistentMiddleware(), 'Livewire updates must run it too');
        app()->setLocale('fa'); // what UsePanelLocale does on every panel request
        Category::factory()->create(['slug' => 'taken']);

        $errors = Livewire::test(CreateCategory::class)
            ->fillForm(['name' => '', 'slug' => 'taken', 'kind' => 'tire'])
            ->call('create')
            ->errors();

        $this->assertSame(['نام را وارد کنید.'], $errors->get('data.name'));
        $this->assertSame(['این نامک (slug) قبلاً استفاده شده است.'], $errors->get('data.slug'));
    }

    public function test_the_kind_of_a_category_with_products_cannot_change(): void
    {
        $category = Product::factory()->create()->category; // kind Part
        $this->assertSame(CategoryKind::Part, $category->kind);

        Livewire::test(EditCategory::class, ['record' => $category->getRouteKey()])
            ->assertFormFieldIsDisabled('kind')
            ->fillForm(['kind' => 'tire', 'name' => 'نام تازه'])
            ->call('save')
            ->assertHasNoFormErrors();

        $category->refresh();
        $this->assertSame(CategoryKind::Part, $category->kind, 'a disabled field is not saved');
        $this->assertSame('نام تازه', $category->name, 'the rest of the form still saves');
    }

    public function test_the_kind_of_an_empty_category_can_change(): void
    {
        $category = Category::factory()->create(['kind' => CategoryKind::Part]);

        Livewire::test(EditCategory::class, ['record' => $category->getRouteKey()])
            ->assertFormFieldIsEnabled('kind')
            ->fillForm(['kind' => 'oil'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(CategoryKind::Oil, $category->fresh()->kind);
    }

    public function test_a_category_with_subcategories_cannot_become_a_subcategory(): void
    {
        $parent = Category::factory()->create();
        Category::factory()->create(['parent_id' => $parent->id, 'kind' => $parent->kind]);

        Livewire::test(EditCategory::class, ['record' => $parent->getRouteKey()])
            ->assertFormFieldIsDisabled('parent_id')
            ->assertFormFieldIsDisabled('kind');
    }

    public function test_service_errors_are_moved_under_the_form_state(): void
    {
        try {
            ServiceErrors::forForm(fn () => throw ValidationException::withMessages(['kind' => 'پیام']));
            $this->fail('expected a ValidationException');
        } catch (ValidationException $e) {
            $this->assertSame(['data.kind' => ['پیام']], $e->errors());
        }

        $this->assertSame(7, ServiceErrors::forForm(fn () => 7));
    }

    public function test_only_an_empty_category_offers_delete(): void
    {
        $empty = Category::factory()->create();
        $used = Product::factory()->create()->category;

        Livewire::test(EditCategory::class, ['record' => $used->getRouteKey()])->assertActionHidden(DeleteAction::class);

        Livewire::test(EditCategory::class, ['record' => $empty->getRouteKey()])
            ->assertActionVisible(DeleteAction::class)
            ->callAction(DeleteAction::class);
        $this->assertModelMissing($empty);
    }

    public function test_the_list_shows_categories_with_product_counts(): void
    {
        $category = Product::factory()->count(2)->create(['category_id' => Category::factory()->create(['name' => 'دستهٔ پر'])])->first()->category;

        Livewire::test(ListCategories::class)
            ->assertCanSeeTableRecords([$category])
            ->assertTableColumnStateSet('products_count', 2, $category);
    }
}
