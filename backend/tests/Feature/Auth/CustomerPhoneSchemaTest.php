<?php

namespace Tests\Feature\Auth;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/**
 * Stage 9-4 schema: a customer can exist with only a name and a mobile number.
 */
class CustomerPhoneSchemaTest extends TestCase
{
    use RefreshDatabase;

    private function customer(?string $phone, ?string $email = null): User
    {
        $user = new User(['name' => 'مشتری']);
        $user->phone = $phone; // not fillable: only the login flow sets it
        $user->email = $email;
        $user->save();

        return $user->fresh();
    }

    public function test_a_customer_needs_no_email_and_no_password(): void
    {
        $user = $this->customer('09121234567');

        $this->assertSame(UserRole::Customer, $user->role);
        $this->assertSame('09121234567', $user->phone);
        $this->assertNull($user->email);
        $this->assertNull($user->password);
    }

    public function test_a_mobile_number_belongs_to_one_account(): void
    {
        $this->customer('09121234567');

        $this->expectException(UniqueConstraintViolationException::class);

        $this->customer('09121234567');
    }

    public function test_many_accounts_may_have_no_email_or_no_phone(): void
    {
        $this->customer('09121111111');
        $this->customer('09122222222');
        User::factory()->staff()->create();
        User::factory()->admin()->create();

        $this->assertSame(2, User::query()->whereNull('email')->count());
        $this->assertSame(2, User::query()->whereNull('phone')->count());
    }

    public function test_email_stays_unique_when_present(): void
    {
        $this->customer('09121111111', 'same@example.test');

        $this->expectException(UniqueConstraintViolationException::class);

        $this->customer('09122222222', 'same@example.test');
    }

    public function test_phone_and_role_cannot_be_mass_assigned(): void
    {
        $user = new User(['name' => 'x', 'phone' => '09121234567', 'role' => 'admin']);

        $this->assertNull($user->phone);
        $this->assertSame(UserRole::Customer, $user->role);
    }

    public function test_an_account_without_a_password_can_never_pass_a_password_check(): void
    {
        $user = $this->customer('09121234567', 'nopass@example.test');

        foreach (['', 'anything', '0'] as $password) {
            $this->assertFalse(Auth::guard('web')->validate(['email' => 'nopass@example.test', 'password' => $password]));
        }
        $this->assertNull($user->fresh()->password);
    }
}
