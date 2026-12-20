<?php

namespace Tests\Feature\Admin;

use App\Filament\Pages\ShippingSettings;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The shipping fee page (D12, stage 7-6): admin only. Staff get 403 on the address and on
 * Livewire requests, and do not see it in the menu.
 */
class ShippingSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_admin_sees_the_current_fee_and_saves_a_new_one(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $this->get('/admin/settings/shipping')->assertOk()->assertSee('هزینهٔ ثابت ارسال');

        Livewire::test(ShippingSettings::class)
            ->assertSchemaStateSet(['shipping_fee' => 0], 'form')
            ->fillForm(['shipping_fee' => 85000])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified('هزینهٔ ارسال ۸۵٬۰۰۰ تومان شد.');

        $this->assertSame(85000, Setting::shippingFee());
    }

    public function test_the_new_fee_is_used_by_the_cart_quote(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        Livewire::test(ShippingSettings::class)->fillForm(['shipping_fee' => 120000])->call('save');

        $variant = Product::factory()->tire()->create()->variants()->firstOrFail();
        $variant->update(['stock_quantity' => 5]);

        $this->postJson('/api/v1/cart/quote', ['items' => [['variant_id' => $variant->id, 'quantity' => 1]]])
            ->assertOk()
            ->assertJsonPath('data.shipping_total', 120000)
            ->assertJsonPath('data.grand_total', $variant->price + 120000);
    }

    public function test_invalid_fees_are_refused(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        Setting::put(Setting::SHIPPING_FEE, '5000');

        foreach ([-1, 'abc', null, 100_000_001, 1.5] as $value) {
            Livewire::test(ShippingSettings::class)
                ->fillForm(['shipping_fee' => $value])
                ->call('save')
                ->assertHasFormErrors(['shipping_fee']);
        }
        $this->assertSame(5000, Setting::shippingFee());
    }

    public function test_staff_get_403_and_do_not_see_it_in_the_menu(): void
    {
        $this->actingAs(User::factory()->staff()->create());

        $this->get('/admin/settings/shipping')->assertForbidden();
        Livewire::test(ShippingSettings::class)->assertForbidden();
        $this->assertFalse(ShippingSettings::canAccess());
        $this->get('/admin/orders')->assertOk()->assertDontSee('/admin/settings/shipping');
        $this->assertSame('0', Setting::value(Setting::SHIPPING_FEE));
    }

    public function test_customers_and_guests_get_nothing(): void
    {
        $this->actingAs(User::factory()->create())->get('/admin/settings/shipping')->assertForbidden();
        auth()->logout();
        $this->get('/admin/settings/shipping')->assertRedirect('/admin/login');
    }
}
