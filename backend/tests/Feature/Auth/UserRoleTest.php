<?php

namespace Tests\Feature\Auth;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class UserRoleTest extends TestCase
{
    use RefreshDatabase;

    public function test_users_table_has_role_and_nullable_phone(): void
    {
        $this->assertTrue(Schema::hasColumns('users', ['role', 'phone']));

        $id = DB::table('users')->insertGetId([
            'name' => 'raw', 'email' => 'raw@example.test', 'password' => 'x', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $row = DB::table('users')->find($id);

        $this->assertSame('customer', $row->role, 'database default');
        $this->assertNull($row->phone);
    }

    public function test_a_new_user_is_a_customer(): void
    {
        $user = User::create(['name' => 'Sara', 'email' => 'sara@example.test', 'password' => 'secret-pass-1']);

        $this->assertSame(UserRole::Customer, $user->role);
        $this->assertSame(UserRole::Customer, $user->fresh()->role);
        $this->assertFalse($user->isStaff());
    }

    public function test_role_and_phone_cannot_be_mass_assigned(): void
    {
        $user = User::create([
            'name' => 'Eve', 'email' => 'eve@example.test', 'password' => 'secret-pass-1',
            'role' => 'admin', 'phone' => '09120000000',
        ]);
        $this->assertSame(UserRole::Customer, $user->fresh()->role);
        $this->assertNull($user->fresh()->phone);

        $user->fill(['role' => UserRole::Admin])->save();
        $this->assertSame(UserRole::Customer, $user->fresh()->role);

        $user->update(['role' => 'staff']);
        $this->assertSame(UserRole::Customer, $user->fresh()->role);
    }

    public function test_role_can_only_be_set_explicitly(): void
    {
        $user = User::factory()->create();
        $user->role = UserRole::Staff;
        $user->save();

        $this->assertSame(UserRole::Staff, $user->fresh()->role);
        $this->assertTrue($user->fresh()->isStaff());
    }

    public function test_factory_states(): void
    {
        $this->assertSame(UserRole::Customer, User::factory()->create()->role);
        $this->assertSame(UserRole::Staff, User::factory()->staff()->create()->role);
        $this->assertSame(UserRole::Admin, User::factory()->admin()->create()->role);
        $this->assertSame('مدیر', UserRole::Admin->label());
    }

    public function test_password_and_remember_token_are_hidden_from_arrays(): void
    {
        $array = User::factory()->create()->toArray();

        $this->assertArrayNotHasKey('password', $array);
        $this->assertArrayNotHasKey('remember_token', $array);
    }
}
