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
 * The shipping price page (stage 7-6): admin only. Staff get 403 on the address and on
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

    public function test_admin_sees_the_current_prices_and_saves_new_ones(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        Livewire::test(ShippingSettings::class)
            ->assertSchemaStateSet(['shipping_post_tehran' => 340_000, 'shipping_post_other' => 390_000], 'form')
            ->fillForm(['shipping_post_tehran' => '350000', 'shipping_post_other' => '0'])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified('هزینهٔ ارسال ذخیره شد.');

        $this->assertSame([350_000, 0], $this->prices());
    }

    public function test_the_price_fields_are_text_with_a_numeric_keyboard_and_no_arrows(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $html = $this->get('/admin/settings/shipping')->assertOk()->getContent();

        preg_match_all('/<input\b[^>]*shipping_post_[^>]*>/s', $html, $inputs);
        $this->assertCount(2, $inputs[0]);
        foreach ($inputs[0] as $input) {
            $this->assertStringContainsString('type="text"', $input);
            $this->assertStringContainsString('inputmode="numeric"', $input);
        }
        $this->assertStringNotContainsString('type="number"', $html);
    }

    public function test_persian_digits_and_separators_are_saved_as_plain_numbers(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        foreach (['۳۵۰۰۰۰', '٣٥٠٠٠٠', '۳۵۰٬۰۰۰', '350,000', ' 350 000 ', '۳۵۰،۰۰۰'] as $typed) {
            Setting::query()->delete();
            Livewire::test(ShippingSettings::class)->fillForm(['shipping_post_other' => $typed])->call('save')->assertHasNoFormErrors();
            $this->assertSame([340_000, 350_000], $this->prices(), $typed);
        }
    }

    public function test_the_new_price_is_used_by_the_cart_quote(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        Livewire::test(ShippingSettings::class)->fillForm(['shipping_post_other' => '120000'])->call('save');

        $variant = Product::factory()->tire()->create()->variants()->firstOrFail();
        $variant->update(['stock_quantity' => 5]);

        $this->postJson('/api/v1/cart/quote', [
            'items' => [['variant_id' => $variant->id, 'quantity' => 1]],
            'province' => 'فارس', 'city' => 'شیراز', 'shipping_method' => 'post',
        ])
            ->assertOk()
            ->assertJsonPath('data.shipping_total', 120000)
            ->assertJsonPath('data.grand_total', $variant->price + 120000);
    }

    public function test_invalid_prices_are_refused_and_nothing_is_saved(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        foreach (['-1', 'abc', null, '', '100000001', '1.5', '۱۲٫۵', '1e5', ['1']] as $value) {
            Livewire::test(ShippingSettings::class)
                ->fillForm(['shipping_post_tehran' => '1000', 'shipping_post_other' => $value])
                ->call('save')
                ->assertHasFormErrors(['shipping_post_other']);
        }
        $this->assertSame([340_000, 390_000], $this->prices());
    }

    /** @return array{int, int} */
    private function prices(): array
    {
        return [Setting::amount(Setting::SHIPPING_POST_TEHRAN), Setting::amount(Setting::SHIPPING_POST_OTHER)];
    }

    public function test_staff_get_403_and_do_not_see_it_in_the_menu(): void
    {
        $this->actingAs(User::factory()->staff()->create());

        $this->get('/admin/settings/shipping')->assertForbidden();
        Livewire::test(ShippingSettings::class)->assertForbidden();
        $this->assertFalse(ShippingSettings::canAccess());
        $this->get('/admin/orders')->assertOk()->assertDontSee('/admin/settings/shipping');
        $this->assertSame(0, Setting::query()->count());
    }

    public function test_customers_and_guests_get_nothing(): void
    {
        $this->actingAs(User::factory()->create())->get('/admin/settings/shipping')->assertForbidden();
        auth()->logout();
        $this->get('/admin/settings/shipping')->assertRedirect('/admin/login');
    }
}
