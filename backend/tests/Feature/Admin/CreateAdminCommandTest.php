<?php

namespace Tests\Feature\Admin;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\PendingCommand;
use Tests\TestCase;

class CreateAdminCommandTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Strong-admin-pass-42';

    private function run_(array $answers, array $options = []): PendingCommand
    {
        $command = $this->artisan('baiku:create-admin', $options);
        foreach ($answers as $question => $answer) {
            $command->expectsQuestion($question, $answer);
        }

        return $command;
    }

    private function answers(array $override = []): array
    {
        return [
            'Name' => 'مدیر فروشگاه',
            'Email' => 'boss@example.test',
            'Password (at least 12 characters, letters and numbers)' => self::PASSWORD,
            'Password again' => self::PASSWORD,
            ...$override,
        ];
    }

    public function test_creates_an_admin_with_a_hashed_password(): void
    {
        $this->run_($this->answers())->doesntExpectOutputToContain(self::PASSWORD)->assertSuccessful();

        $user = User::sole();
        $this->assertSame(UserRole::Admin, $user->role);
        $this->assertSame('مدیر فروشگاه', $user->name);
        $this->assertSame('boss@example.test', $user->email);
        $this->assertNotNull($user->email_verified_at);
        $this->assertNotSame(self::PASSWORD, $user->getRawOriginal('password'));
        $this->assertTrue(Hash::check(self::PASSWORD, $user->password));
    }

    public function test_staff_option_creates_staff(): void
    {
        $this->run_($this->answers(['Email' => 'clerk@example.test']), ['--staff' => true])->assertSuccessful();

        $this->assertSame(UserRole::Staff, User::sole()->role);
    }

    public function test_email_is_trimmed_and_lowercased(): void
    {
        $this->run_($this->answers(['Email' => '  Boss@Example.TEST ']))->assertSuccessful();

        $this->assertSame('boss@example.test', User::sole()->email);
    }

    public function test_an_existing_email_is_refused_and_left_unchanged(): void
    {
        $customer = User::factory()->create(['email' => 'boss@example.test']);

        $this->run_($this->answers(['Email' => 'BOSS@example.test']))
            ->expectsOutputToContain('already exists')
            ->expectsOutputToContain('Nothing was created.')
            ->assertFailed();

        $this->assertSame(1, User::count());
        $this->assertSame(UserRole::Customer, $customer->fresh()->role, 'no silent promotion to admin');
    }

    public function test_weak_or_mismatched_passwords_are_refused(): void
    {
        $cases = [
            'too short' => ['short-1', 'short-1'],
            'no numbers' => ['only-letters-here', 'only-letters-here'],
            'no letters' => ['1234567890123', '1234567890123'],
            'too long' => [str_repeat('a1', 37), str_repeat('a1', 37)],
            'mismatch' => [self::PASSWORD, self::PASSWORD.'x'],
        ];

        foreach ($cases as $case => [$password, $again]) {
            $this->run_($this->answers([
                'Password (at least 12 characters, letters and numbers)' => $password,
                'Password again' => $again,
            ]))->assertFailed();
            $this->assertSame(0, User::count(), $case);
        }
    }

    public function test_invalid_name_or_email_is_refused(): void
    {
        $this->run_($this->answers(['Email' => 'not-an-email']))->assertFailed();
        $this->run_($this->answers(['Name' => 'x']))->assertFailed();
        $this->assertSame(0, User::count());
    }

    public function test_it_refuses_to_run_without_interaction(): void
    {
        $this->artisan('baiku:create-admin', ['--no-interaction' => true])
            ->expectsOutputToContain('only runs interactively')
            ->assertFailed();

        $this->assertSame(0, User::count());
    }

    public function test_the_new_admin_can_open_the_panel(): void
    {
        $this->run_($this->answers())->assertSuccessful();

        $this->actingAs(User::sole())->get('/admin')->assertOk();
    }
}
