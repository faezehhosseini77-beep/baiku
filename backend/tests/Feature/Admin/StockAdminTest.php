<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\Stock\Pages\ListStock;
use App\Filament\Resources\Stock\StockResource;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The stock page (stage 7-6): staff and admin see every variant, filter low stock and set a
 * count; nothing else about a variant can be changed here.
 */
class StockAdminTest extends TestCase
{
    use RefreshDatabase;

    private ProductVariant $empty;

    private ProductVariant $low;

    private ProductVariant $plenty;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        config(['catalog.low_stock_threshold' => 3]);

        $this->empty = Product::factory()->tire()->create()->variants()->firstOrFail();
        $this->empty->update(['stock_quantity' => 0]);
        $this->low = Product::factory()->oil()->create()->variants()->firstOrFail();
        $this->low->update(['stock_quantity' => 3]);
        $this->plenty = Product::factory()->tire()->create()->variants()->firstOrFail();
        $this->plenty->update(['stock_quantity' => 40]);
    }

    public function test_staff_and_admin_open_the_page_customers_do_not(): void
    {
        foreach ([User::factory()->staff()->create(), User::factory()->admin()->create()] as $user) {
            $this->actingAs($user)->get('/admin/stock')->assertOk()->assertSee($this->plenty->sku);
        }

        $this->actingAs(User::factory()->create())->get('/admin/stock')->assertForbidden();
        $this->assertSame(['index'], array_keys(StockResource::getPages()), 'no create or edit page');
    }

    public function test_low_stock_filter_and_kind_filter(): void
    {
        $this->actingAs(User::factory()->staff()->create());

        Livewire::test(ListStock::class)
            ->assertCanSeeTableRecords([$this->empty, $this->low, $this->plenty])
            ->filterTable('low_stock')
            ->assertCanSeeTableRecords([$this->empty, $this->low])
            ->assertCanNotSeeTableRecords([$this->plenty])
            ->resetTableFilters()
            ->filterTable('kind', 'oil')
            ->assertCanSeeTableRecords([$this->low])
            ->assertCanNotSeeTableRecords([$this->empty, $this->plenty]);
    }

    public function test_search_by_sku_or_product_name(): void
    {
        $this->actingAs(User::factory()->staff()->create());

        Livewire::test(ListStock::class)
            ->searchTable($this->low->sku)
            ->assertCanSeeTableRecords([$this->low])
            ->assertCanNotSeeTableRecords([$this->empty, $this->plenty])
            ->searchTable($this->plenty->product->name)
            ->assertCanSeeTableRecords([$this->plenty]);
    }

    public function test_staff_set_a_stock_count(): void
    {
        $this->actingAs(User::factory()->staff()->create());
        $price = $this->low->price;

        Livewire::test(ListStock::class)
            ->callTableAction('adjustStock', $this->low, data: ['stock_quantity' => 25])
            ->assertHasNoTableActionErrors()
            ->assertNotified();

        $fresh = $this->low->fresh();
        $this->assertSame(25, $fresh->stock_quantity);
        $this->assertSame($price, $fresh->price, 'nothing else changes');
    }

    public function test_invalid_counts_are_refused(): void
    {
        $this->actingAs(User::factory()->staff()->create());

        foreach ([-1, 'abc', null, 1_000_001, 2.5] as $value) {
            Livewire::test(ListStock::class)
                ->callTableAction('adjustStock', $this->low, data: ['stock_quantity' => $value])
                ->assertHasTableActionErrors(['stock_quantity']);
        }
        $this->assertSame(3, $this->low->fresh()->stock_quantity);
    }

    public function test_a_sale_made_while_the_form_was_open_is_not_overwritten(): void
    {
        $this->actingAs(User::factory()->staff()->create());

        $page = Livewire::test(ListStock::class)->mountTableAction('adjustStock', $this->low);
        // an order takes a unit meanwhile (the form still says 3)
        ProductVariant::whereKey($this->low->id)->decrement('stock_quantity');

        $page->setTableActionData(['stock_quantity' => 10])
            ->callMountedTableAction()
            ->assertNotified('موجودی ذخیره نشد');

        $this->assertSame(2, $this->low->fresh()->stock_quantity, 'the sale stands');
    }

    public function test_policy_rules(): void
    {
        $admin = User::factory()->admin()->create();
        $staff = User::factory()->staff()->create();
        $customer = User::factory()->create();

        foreach ([$admin, $staff] as $user) {
            $this->assertTrue($user->can('viewAny', ProductVariant::class));
            $this->assertTrue($user->can('updateStock', $this->low));
            $this->assertFalse($user->can('update', $this->low), 'price and the rest stay on the product form');
            $this->assertFalse($user->can('delete', $this->low));
            $this->assertFalse($user->can('create', ProductVariant::class));
        }
        $this->assertFalse($customer->can('viewAny', ProductVariant::class));
        $this->assertFalse($customer->can('updateStock', $this->low));
    }
}
