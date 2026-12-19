<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Filament\Auth\Pages\Login;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * B-7-5: only admin and staff reach /admin; customers get 403, guests the login page.
 */
class PanelAccessTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'panel-pass-1234';

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_a_guest_is_sent_to_the_panel_login(): void
    {
        $this->get('/admin')->assertRedirect('/admin/login');
    }

    public function test_the_login_page_is_persian_and_right_to_left(): void
    {
        $this->assertSame('en', app()->getLocale(), 'the app itself stays on its own locale');

        $this->get('/admin/login')
            ->assertOk()
            ->assertSee('lang="fa"', false)
            ->assertSee('dir="rtl"', false)
            ->assertSee('BAIKU — پنل مدیریت');
    }

    public function test_a_customer_gets_403(): void
    {
        $this->actingAs(User::factory()->create())->get('/admin')->assertForbidden();
    }

    public function test_staff_and_admin_get_in(): void
    {
        $this->actingAs(User::factory()->staff()->create())->get('/admin')->assertOk();
        $this->actingAs(User::factory()->admin()->create())->get('/admin')->assertOk()->assertSee('dir="rtl"', false);
    }

    public function test_can_access_panel_follows_the_role(): void
    {
        $panel = Filament::getPanel('admin');

        $this->assertFalse(User::factory()->make()->canAccessPanel($panel));
        $this->assertTrue(User::factory()->staff()->make()->canAccessPanel($panel));
        $this->assertTrue(User::factory()->admin()->make()->canAccessPanel($panel));
    }

    public function test_panel_login_signs_in_staff(): void
    {
        $staff = User::factory()->staff()->create(['email' => 'staff@example.test', 'password' => self::PASSWORD]);

        Livewire::test(Login::class)
            ->fillForm(['email' => 'staff@example.test', 'password' => self::PASSWORD])
            ->call('authenticate')
            ->assertHasNoFormErrors()
            ->assertRedirect('/admin');

        $this->assertAuthenticatedAs($staff);
    }

    public function test_panel_login_answers_a_customer_like_a_wrong_password(): void
    {
        User::factory()->create(['email' => 'customer@example.test', 'password' => self::PASSWORD]);
        User::factory()->admin()->create(['email' => 'boss@example.test', 'password' => self::PASSWORD]);

        $customer = Livewire::test(Login::class)
            ->fillForm(['email' => 'customer@example.test', 'password' => self::PASSWORD])
            ->call('authenticate')
            ->assertHasFormErrors(['email']);
        $this->assertGuest();

        $wrong = Livewire::test(Login::class)
            ->fillForm(['email' => 'boss@example.test', 'password' => 'not-the-password-1'])
            ->call('authenticate')
            ->assertHasFormErrors(['email']);
        $this->assertGuest();

        $this->assertSame($wrong->errors()->get('data.email'), $customer->errors()->get('data.email'));
    }

    public function test_the_panel_sends_no_user_names_to_outside_services(): void
    {
        $this->actingAs(User::factory()->admin()->create(['name' => 'Secret Person']))
            ->get('/admin')
            ->assertOk()
            ->assertDontSee('ui-avatars.com')
            ->assertSee('data:image/svg+xml;base64,', false);
    }

    public function test_the_panel_has_no_public_registration_or_password_reset(): void
    {
        $panel = Filament::getPanel('admin');

        $this->assertFalse($panel->hasRegistration());
        $this->assertFalse($panel->hasPasswordReset());
        $this->get('/admin/register')->assertNotFound();
    }
}
