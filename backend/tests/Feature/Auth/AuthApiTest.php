<?php

namespace Tests\Feature\Auth;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BrowsesAsSpa;
use Tests\TestCase;

/**
 * register / login / logout / me through a browser-like client (cookies, SPA origin, database sessions).
 * CSRF itself is covered by StatefulApiTest and the manual curl check (scripts/check-auth-csrf.sh).
 */
class AuthApiTest extends TestCase
{
    use BrowsesAsSpa;
    use RefreshDatabase;

    private const PASSWORD = 'correct-horse-9';

    protected function setUp(): void
    {
        parent::setUp();
        $this->useDatabaseSessions();
    }

    private function register(array $override = []): TestResponse
    {
        return $this->spa('POST', '/api/v1/auth/register', [
            'name' => 'سارا', 'email' => 'sara@example.test', 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD, ...$override,
        ]);
    }

    private function user(string $email = 'ali@example.test'): User
    {
        return User::factory()->create(['email' => $email, 'password' => self::PASSWORD, 'name' => 'علی']);
    }

    /* ---------- register ---------- */

    public function test_register_creates_a_customer_and_signs_in(): void
    {
        $this->spa('GET', '/sanctum/csrf-cookie');
        [$sessionBefore, $tokenBefore] = [$this->sessionId(), $this->csrfToken()];

        $response = $this->register();

        $response->assertCreated()->assertExactJson(['data' => ['id' => User::first()->id, 'name' => 'سارا', 'email' => 'sara@example.test']]);
        $this->assertSame(UserRole::Customer, User::first()->role);
        $this->assertNotSame($sessionBefore, $this->sessionId(), 'a new session id after sign-up');
        $this->assertNotSame($tokenBefore, $this->csrfToken(), 'and a new CSRF token');

        $this->spa('GET', '/api/v1/me')->assertOk()->assertJsonPath('data.email', 'sara@example.test');
    }

    public function test_register_ignores_role_phone_and_other_fields(): void
    {
        $this->register(['role' => 'admin', 'phone' => '09120000000', 'email_verified_at' => now()->toISOString()])->assertCreated();

        $user = User::first();
        $this->assertSame(UserRole::Customer, $user->role);
        $this->assertNull($user->phone);
        $this->assertNull($user->email_verified_at);
    }

    public function test_register_stores_a_hash_and_a_normalised_email(): void
    {
        $this->register(['email' => '  Sara@Example.TEST ', 'name' => '  سارا  '])->assertCreated();

        $user = User::first();
        $this->assertSame('sara@example.test', $user->email);
        $this->assertSame('سارا', $user->name);
        $this->assertNotSame(self::PASSWORD, $user->getRawOriginal('password'));
        $this->assertTrue(password_verify(self::PASSWORD, $user->getRawOriginal('password')));
    }

    public function test_register_validation_in_persian(): void
    {
        $this->register(['name' => '', 'email' => 'not-an-email', 'password' => 'short', 'password_confirmation' => 'other'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.name.0', 'نام را وارد کنید.')
            ->assertJsonPath('errors.email.0', 'ایمیل معتبر نیست.')
            ->assertJsonPath('errors.password', ['کلمه عبور باید حداقل ۸ نویسه باشد.', 'تکرار کلمه عبور با خودش یکی نیست.']);

        $this->register(['password' => str_repeat('a', 73), 'password_confirmation' => str_repeat('a', 73)])
            ->assertUnprocessable()->assertJsonPath('errors.password.0', 'کلمه عبور حداکثر ۷۲ نویسه است.');

        $this->assertSame(0, User::count());
    }

    public function test_register_rejects_an_email_that_already_has_an_account(): void
    {
        $this->user('sara@example.test');

        $this->register(['email' => 'SARA@example.test'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.email.0', 'با این ایمیل قبلاً حساب ساخته شده است.');
        $this->assertSame(1, User::count());
    }

    /* ---------- login ---------- */

    public function test_login_signs_in_with_a_new_session_id(): void
    {
        $user = $this->user();
        $this->spa('GET', '/sanctum/csrf-cookie');
        [$sessionBefore, $tokenBefore] = [$this->sessionId(), $this->csrfToken()];

        $this->spa('POST', '/api/v1/auth/login', ['email' => ' ALI@example.test ', 'password' => self::PASSWORD])
            ->assertOk()->assertExactJson(['data' => ['id' => $user->id, 'name' => 'علی', 'email' => 'ali@example.test']]);

        $this->assertNotNull($sessionBefore);
        $this->assertNotSame($sessionBefore, $this->sessionId(), 'session fixation: the id changes on login');
        $this->assertNotSame($tokenBefore, $this->csrfToken(), 'and so does the CSRF token');
        $this->assertSame(0, DB::table('sessions')->where('id', $sessionBefore)->whereNotNull('user_id')->count());
        $this->spa('GET', '/api/v1/me')->assertOk()->assertJsonPath('data.id', $user->id);
    }

    public function test_wrong_password_and_unknown_email_get_the_same_answer(): void
    {
        $this->user();

        $wrong = $this->spa('POST', '/api/v1/auth/login', ['email' => 'ali@example.test', 'password' => 'nope-nope-1']);
        $unknown = $this->spa('POST', '/api/v1/auth/login', ['email' => 'nobody@example.test', 'password' => 'nope-nope-1']);

        $wrong->assertUnprocessable();
        $unknown->assertUnprocessable();
        $this->assertSame($wrong->json(), $unknown->json());
        $this->assertSame('ایمیل یا کلمه عبور درست نیست.', $wrong->json('errors.email.0'));
        $this->spa('GET', '/api/v1/me')->assertUnauthorized();
    }

    public function test_login_validation_in_persian(): void
    {
        $this->spa('POST', '/api/v1/auth/login', [])
            ->assertUnprocessable()
            ->assertJsonPath('errors.email.0', 'ایمیل را وارد کنید.')
            ->assertJsonPath('errors.password.0', 'کلمه عبور را وارد کنید.');
    }

    /* ---------- me / logout ---------- */

    public function test_me_needs_a_signed_in_user(): void
    {
        $this->spa('GET', '/api/v1/me')->assertUnauthorized()->assertJson(['message' => 'Unauthenticated.']);
        $this->get('/api/v1/me')->assertUnauthorized(); // no Accept header: still JSON 401, never a redirect
    }

    public function test_me_shows_no_role_phone_or_password_data(): void
    {
        $admin = User::factory()->admin()->create(['email' => 'boss@example.test', 'password' => self::PASSWORD]);
        $this->spa('POST', '/api/v1/auth/login', ['email' => 'boss@example.test', 'password' => self::PASSWORD])->assertOk();

        $data = $this->spa('GET', '/api/v1/me')->assertOk()->json('data');
        $this->assertSame(['id', 'name', 'email'], array_keys($data));
        $this->assertSame($admin->id, $data['id']);
    }

    public function test_logout_ends_the_session_for_good(): void
    {
        $this->user();
        $this->spa('POST', '/api/v1/auth/login', ['email' => 'ali@example.test', 'password' => self::PASSWORD])->assertOk();
        $signedIn = $this->jar;
        [$sessionBefore, $tokenBefore] = [$this->sessionId(), $this->csrfToken()];

        $this->spa('POST', '/api/v1/auth/logout')->assertNoContent();
        $this->spa('GET', '/api/v1/me')->assertUnauthorized();

        // The old session is gone (not just emptied), with a new id and a new CSRF token.
        $this->assertSame(0, DB::table('sessions')->where('id', $sessionBefore)->count(), 'old session row deleted');
        $this->assertNotSame($sessionBefore, $this->sessionId());
        $this->assertNotSame($tokenBefore, $this->csrfToken());

        // Even the old cookie (e.g. copied before logout) no longer works.
        $this->jar = $signedIn;
        $this->spa('GET', '/api/v1/me')->assertUnauthorized();
    }

    public function test_logout_needs_a_signed_in_user(): void
    {
        $this->spa('POST', '/api/v1/auth/logout')->assertUnauthorized();
    }

    public function test_two_browsers_are_separate(): void
    {
        $this->user();
        $this->spa('POST', '/api/v1/auth/login', ['email' => 'ali@example.test', 'password' => self::PASSWORD])->assertOk();

        $this->newBrowser();
        $this->spa('GET', '/api/v1/me')->assertUnauthorized();
    }

    /* ---------- only the site itself ---------- */

    public function test_sign_in_routes_refuse_other_origins(): void
    {
        $this->user();

        foreach ([['/api/v1/auth/login', ['email' => 'ali@example.test', 'password' => self::PASSWORD]], ['/api/v1/auth/register', []]] as [$uri, $data]) {
            $this->newBrowser();
            $this->spa('POST', $uri, $data, 'https://evil.example')
                ->assertForbidden()->assertJson(['message' => 'ورود و ثبت‌نام فقط از خود سایت ممکن است.']);
            $this->assertSame([], $this->jar, 'no cookies for a foreign origin');
        }

        // logout: auth:sanctum runs first, and a foreign origin is never signed in
        $this->newBrowser();
        $this->spa('POST', '/api/v1/auth/logout', [], 'https://evil.example')->assertUnauthorized();
        $this->assertSame([], $this->jar);

        // and without any Origin (a plain script)
        $this->postJson('/api/v1/auth/login', ['email' => 'ali@example.test', 'password' => self::PASSWORD])->assertForbidden();
        $this->assertSame(0, DB::table('sessions')->whereNotNull('user_id')->count(), 'nobody got signed in');
    }

    /* ---------- rate limits ---------- */

    public function test_login_is_limited_to_5_per_minute_per_email_and_ip(): void
    {
        $this->user();
        for ($i = 0; $i < 5; $i++) {
            $this->spa('POST', '/api/v1/auth/login', ['email' => 'ali@example.test', 'password' => 'wrong-pass-'.$i])->assertUnprocessable();
        }

        $this->spa('POST', '/api/v1/auth/login', ['email' => 'ALI@example.test', 'password' => self::PASSWORD])
            ->assertTooManyRequests()->assertHeader('Retry-After');

        // another email from the same IP is a different bucket
        $this->user('other@example.test');
        $this->spa('POST', '/api/v1/auth/login', ['email' => 'other@example.test', 'password' => self::PASSWORD])->assertOk();

        $this->travel(61)->seconds();
        $this->newBrowser();
        $this->spa('POST', '/api/v1/auth/login', ['email' => 'ali@example.test', 'password' => self::PASSWORD])->assertOk();
    }

    public function test_register_is_limited_to_10_per_hour_per_ip(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->newBrowser();
            $this->register(['email' => "user{$i}@example.test"])->assertCreated();
        }

        $this->newBrowser();
        $this->register(['email' => 'user10@example.test'])->assertTooManyRequests();
        $this->assertSame(10, User::count());

        $this->travel(61)->minutes();
        $this->register(['email' => 'user10@example.test'])->assertCreated();
    }
}
