<?php

namespace Tests\Feature\Auth;

use App\Enums\UserRole;
use App\Models\OtpCode;
use App\Models\User;
use App\Services\Sms\FakeSmsSender;
use App\Services\Sms\SmsMessage;
use App\Services\Sms\SmsSender;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\Concerns\BrowsesAsSpa;
use Tests\TestCase;

/**
 * Customer sign-in with mobile number + SMS code (stage 9-5), logout and /me, through a
 * browser-like client (cookies, SPA origin, database sessions). CSRF itself is covered by
 * StatefulApiTest and the manual curl check (scripts/check-auth-csrf.sh).
 */
class AuthApiTest extends TestCase
{
    use BrowsesAsSpa;
    use RefreshDatabase;

    private const PHONE = '09121234567';

    protected function setUp(): void
    {
        parent::setUp();
        $this->useDatabaseSessions();
    }

    private function sms(): FakeSmsSender
    {
        return app(SmsSender::class);
    }

    private function sendCode(string $phone = self::PHONE): TestResponse
    {
        return $this->spa('POST', '/api/v1/auth/otp/send', ['phone' => $phone]);
    }

    private function codeFor(string $phone = self::PHONE): string
    {
        $this->assertSame(1, preg_match('/BAIKU: (\d{6})\n/u', (string) $this->sms()->lastMessageTo($phone), $match), 'no code texted to '.$phone);

        return $match[1];
    }

    private function wrong(string $code): string
    {
        return sprintf('%06d', ((int) $code + 1) % 1_000_000);
    }

    private function verify(array $data): TestResponse
    {
        return $this->spa('POST', '/api/v1/auth/otp/verify', ['phone' => self::PHONE, ...$data]);
    }

    private function customer(string $phone = self::PHONE, string $name = 'علی'): User
    {
        $user = new User(['name' => $name]);
        $user->phone = $phone;
        $user->save();

        return $user;
    }

    private function signIn(string $phone = self::PHONE): TestResponse
    {
        $this->sendCode($phone)->assertOk();

        return $this->spa('POST', '/api/v1/auth/otp/verify', ['phone' => $phone, 'code' => $this->codeFor($phone), 'name' => 'سارا']);
    }

    /** A different browser: no cookies. */
    protected function newBrowser(): void
    {
        $this->jar = [];
    }

    /* ---------- sending the code ---------- */

    public function test_a_code_is_texted_and_the_answer_gives_the_timers(): void
    {
        $this->freezeSecond();

        $this->sendCode('+98 912 123 4567')
            ->assertOk()
            ->assertExactJson(['data' => ['expires_in' => 120, 'resend_in' => 60]]);

        $this->sms()->assertSentTo(self::PHONE, fn (string $message) => str_contains($message, 'کد ورود شما به BAIKU'));
        $this->assertSame(0, User::count(), 'asking for a code creates no account');
    }

    public function test_the_answer_does_not_tell_whether_the_number_has_an_account(): void
    {
        $this->customer('09121111111');

        $known = $this->sendCode('09121111111')->assertOk()->getContent();
        $unknown = $this->sendCode('09122222222')->assertOk()->getContent();

        $this->assertSame($known, $unknown);
    }

    public function test_a_number_that_is_not_an_iranian_mobile_is_refused_in_persian(): void
    {
        foreach (['', '02112345678', '+12025550123', '0912123456', 'abc'] as $phone) {
            $this->sendCode($phone)->assertUnprocessable()->assertJsonValidationErrors('phone');
        }
        $this->spa('POST', '/api/v1/auth/otp/send', ['phone' => ['09121234567']])->assertUnprocessable();

        $this->sendCode('021')->assertJsonPath('errors.phone.0', 'شمارهٔ موبایل درست نیست؛ مثلاً ۰۹۱۲۳۴۵۶۷۸۹.');
        $this->spa('POST', '/api/v1/auth/otp/send', [])->assertJsonPath('errors.phone.0', 'شمارهٔ موبایل را وارد کنید.');
        $this->sms()->assertNothingSent();
    }

    public function test_one_minute_between_codes_with_a_countdown(): void
    {
        $this->freezeSecond();
        $this->sendCode()->assertOk();
        $this->travel(20)->seconds();

        $this->sendCode()
            ->assertTooManyRequests()
            ->assertHeader('Retry-After', '40')
            ->assertExactJson(['message' => 'برای کد تازه 40 ثانیه صبر کنید.', 'reason' => 'cooldown', 'retry_after' => 40]);

        $this->sms()->assertSentTo(self::PHONE, times: 1);
    }

    public function test_too_many_codes_for_one_number(): void
    {
        config(['otp.per_phone_hourly' => 2]);
        $this->sendCode()->assertOk();
        $this->travel(61)->seconds();
        $this->sendCode()->assertOk();
        $this->travel(61)->seconds();

        $this->sendCode()->assertTooManyRequests()->assertJsonPath('reason', 'phone_hourly')
            ->assertJsonPath('message', 'برای این شماره کد زیادی خواسته شده است؛ کمی بعد دوباره تلاش کنید.');
    }

    public function test_the_shop_wide_limit_gets_its_own_message(): void
    {
        config(['otp.global_daily' => 1]);
        $this->sendCode('09121111111')->assertOk();

        $this->sendCode('09122222222')->assertTooManyRequests()->assertJsonPath('reason', 'global_daily')
            ->assertJsonPath('message', 'ارسال پیامک موقتاً ممکن نیست؛ کمی بعد دوباره تلاش کنید.');
    }

    public function test_a_failing_sms_provider_is_a_persian_503_without_details(): void
    {
        $this->app->instance(SmsSender::class, new class implements SmsSender
        {
            public function send(string $phone, SmsMessage $message): void
            {
                throw new RuntimeException('provider secret: api-key-123');
            }
        });

        $response = $this->sendCode()->assertStatus(503)
            ->assertExactJson(['message' => 'ارسال پیامک ممکن نشد؛ چند دقیقهٔ دیگر دوباره تلاش کنید.']);

        $this->assertStringNotContainsString('api-key', (string) $response->getContent());
        $this->assertSame(0, OtpCode::count());
    }

    public function test_one_ip_may_ask_for_ten_codes_an_hour(): void
    {
        foreach (range(0, 9) as $i) {
            $this->sendCode(sprintf('091200000%02d', $i))->assertOk();
        }

        $this->sendCode('09129999999')
            ->assertTooManyRequests()
            ->assertHeader('Retry-After')
            ->assertJsonPath('reason', 'ip_limit')
            ->assertJsonPath('message', 'درخواست‌های زیادی از این اتصال آمده است؛ کمی بعد دوباره تلاش کنید.');
        $this->sms()->assertSentTo('09129999999', times: 0);

        // another address is not held up
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9']);
        $this->sendCode('09129999999')->assertOk();

        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);
        $this->travel(61)->minutes();
        $this->sendCode('09128888888')->assertOk();
    }

    /* ---------- checking the code ---------- */

    public function test_a_new_number_is_asked_for_a_name_and_the_code_survives_that(): void
    {
        $this->sendCode()->assertOk();
        $code = $this->codeFor();

        $this->verify(['code' => $code])
            ->assertUnprocessable()
            ->assertJsonPath('reason', 'name_required')
            ->assertJsonPath('errors.name.0', 'نام و نام خانوادگی را وارد کنید.');
        $this->assertSame(0, User::count());
        $this->assertNull(OtpCode::query()->sole()->consumed_at, 'the code still works');

        $this->spa('GET', '/sanctum/csrf-cookie');
        [$sessionBefore, $tokenBefore] = [$this->sessionId(), $this->csrfToken()];

        $response = $this->verify(['code' => $code, 'name' => '  سارا محمدی  ']);

        $user = User::query()->sole();
        $response->assertCreated()->assertExactJson(['data' => ['id' => $user->id, 'name' => 'سارا محمدی', 'phone' => self::PHONE, 'email' => null]]);
        $this->assertSame(UserRole::Customer, $user->role);
        $this->assertNull($user->email);
        $this->assertNull($user->password);
        $this->assertNotSame($sessionBefore, $this->sessionId(), 'a new session id after sign-in');
        $this->assertNotSame($tokenBefore, $this->csrfToken(), 'and a new CSRF token');

        $this->spa('GET', '/api/v1/me')->assertOk()->assertJsonPath('data.phone', self::PHONE);
        $this->verify(['code' => $code, 'name' => 'سارا'])->assertUnprocessable()->assertJsonPath('reason', 'expired');
    }

    public function test_an_existing_customer_signs_in_and_keeps_their_name(): void
    {
        $user = $this->customer(name: 'علی رضایی');
        $this->sendCode()->assertOk();

        $this->verify(['code' => $this->codeFor(), 'name' => 'نام دیگر'])
            ->assertOk()
            ->assertExactJson(['data' => ['id' => $user->id, 'name' => 'علی رضایی', 'phone' => self::PHONE, 'email' => null]]);

        $this->assertSame(1, User::count());
        $this->assertSame('علی رضایی', $user->fresh()->name);
        $this->spa('GET', '/api/v1/me')->assertOk()->assertJsonPath('data.id', $user->id);
    }

    public function test_the_number_and_code_may_be_typed_with_persian_digits(): void
    {
        $this->customer();
        $this->sendCode('۰۹۱۲ ۱۲۳ ۴۵۶۷')->assertOk();
        $persian = strtr($this->codeFor(), ['0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹']);

        $this->spa('POST', '/api/v1/auth/otp/verify', ['phone' => '+۹۸۹۱۲۱۲۳۴۵۶۷', 'code' => $persian])->assertOk();
    }

    public function test_a_wrong_code_then_five_wrong_codes_lock_it(): void
    {
        $this->customer();
        $this->sendCode()->assertOk();
        $code = $this->codeFor();

        $this->verify(['code' => $this->wrong($code)])
            ->assertUnprocessable()
            ->assertExactJson(['message' => 'کد درست نیست.', 'reason' => 'wrong_code', 'errors' => ['code' => ['کد درست نیست.']]]);

        foreach (range(2, 4) as $_) {
            $this->verify(['code' => $this->wrong($code)])->assertJsonPath('reason', 'wrong_code');
        }
        $this->verify(['code' => $this->wrong($code)])->assertJsonPath('reason', 'locked')
            ->assertJsonPath('message', 'چند بار کد اشتباه وارد شد؛ کد تازه بگیرید.');

        $this->verify(['code' => $code])->assertUnprocessable()->assertJsonPath('reason', 'locked');
        $this->spa('GET', '/api/v1/me')->assertUnauthorized();
    }

    public function test_wrong_codes_count_even_on_the_ask_for_a_name_step(): void
    {
        $this->sendCode()->assertOk();
        $code = $this->codeFor();

        foreach (range(1, 5) as $_) {
            $this->verify(['code' => $this->wrong($code)]);
        }

        $this->verify(['code' => $code, 'name' => 'سارا'])->assertJsonPath('reason', 'locked');
        $this->assertSame(0, User::count());
    }

    public function test_an_expired_code_and_no_code_at_all_get_the_same_answer(): void
    {
        $this->sendCode()->assertOk();
        $this->travel(121)->seconds();

        $expired = $this->verify(['code' => $this->codeFor(), 'name' => 'سارا'])->assertUnprocessable()->json();
        $none = $this->spa('POST', '/api/v1/auth/otp/verify', ['phone' => '09351234567', 'code' => '123456', 'name' => 'سارا'])->json();

        $this->assertSame('expired', $expired['reason']);
        $this->assertSame($expired, $none);
    }

    public function test_a_wrong_code_looks_the_same_for_numbers_with_and_without_an_account(): void
    {
        $this->customer('09121111111');
        $this->sendCode('09121111111');
        $this->sendCode('09122222222');

        $known = $this->spa('POST', '/api/v1/auth/otp/verify', ['phone' => '09121111111', 'code' => $this->wrong($this->codeFor('09121111111'))])->json();
        $unknown = $this->spa('POST', '/api/v1/auth/otp/verify', ['phone' => '09122222222', 'code' => $this->wrong($this->codeFor('09122222222'))])->json();

        $this->assertSame($known, $unknown);
    }

    public function test_a_malformed_code_is_a_validation_error_not_a_wrong_try(): void
    {
        $this->sendCode()->assertOk();

        $this->verify(['code' => '12345'])->assertUnprocessable()->assertJsonPath('errors.code.0', 'کد باید ۶ رقم باشد.');
        $this->verify([])->assertJsonPath('errors.code.0', 'کد ۶ رقمی پیامک‌شده را وارد کنید.');
        $this->verify(['code' => $this->codeFor(), 'name' => 'س'])->assertJsonPath('errors.name.0', 'نام باید دست‌کم ۲ حرف باشد.');

        $this->assertSame(0, OtpCode::query()->sole()->attempts);
    }

    public function test_a_code_never_opens_an_admin_or_staff_account(): void
    {
        foreach ([UserRole::Admin, UserRole::Staff] as $i => $role) {
            $phone = '0912000000'.$i;
            $staff = User::factory()->create(['role' => $role]);
            $staff->forceFill(['phone' => $phone])->save(); // never done by the app; set by hand here

            $this->newBrowser();
            $this->sendCode($phone)->assertOk();
            $this->spa('POST', '/api/v1/auth/otp/verify', ['phone' => $phone, 'code' => $this->codeFor($phone)])
                ->assertForbidden()
                ->assertExactJson(['message' => 'این شماره برای ورود به فروشگاه قابل استفاده نیست.', 'reason' => 'not_a_customer']);

            $this->spa('GET', '/api/v1/me')->assertUnauthorized();
        }
    }

    public function test_extra_fields_cannot_choose_a_role_or_an_email(): void
    {
        $this->sendCode()->assertOk();

        $this->verify(['code' => $this->codeFor(), 'name' => 'سارا', 'role' => 'admin', 'email' => 'x@example.test', 'email_verified_at' => now()->toISOString(), 'password' => 'secret-123456'])
            ->assertCreated();

        $user = User::query()->sole();
        $this->assertSame(UserRole::Customer, $user->role);
        $this->assertNull($user->email);
        $this->assertNull($user->password);
        $this->assertNull($user->email_verified_at);
    }

    public function test_the_same_new_number_created_by_another_request_meanwhile_is_reused(): void
    {
        $this->sendCode()->assertOk();

        // The other request creates the account right after this one used the code.
        $done = false;
        DB::listen(function (QueryExecuted $query) use (&$done) {
            if (! $done && str_starts_with(strtolower($query->sql), 'update') && str_contains($query->sql, '`otp_codes`')) {
                $done = true;
                $this->customer(name: 'از درخواست دیگر');
            }
        });

        $this->verify(['code' => $this->codeFor(), 'name' => 'سارا'])->assertOk()->assertJsonPath('data.name', 'از درخواست دیگر');
        $this->assertTrue($done);
        $this->assertSame(1, User::count());
    }

    public function test_one_ip_may_check_ten_codes_a_minute(): void
    {
        $this->sendCode()->assertOk();
        foreach (range(1, 10) as $_) {
            $this->verify(['code' => '000000'])->assertUnprocessable();
        }

        $this->verify(['code' => $this->codeFor()])->assertTooManyRequests()->assertJsonPath('reason', 'ip_limit');
    }

    /* ---------- staying signed in, me, logout ---------- */

    public function test_the_customer_stays_signed_in_after_the_session_ends(): void
    {
        $this->signIn()->assertCreated();

        $remember = array_values(array_filter(array_keys($this->jar), fn (string $name) => str_starts_with($name, 'remember_web_')));
        $this->assertCount(1, $remember, 'a remember-me cookie');

        // The session cookie is gone (browser closed, session expired): the cookie signs back in.
        unset($this->jar[config('session.cookie')]);
        DB::table('sessions')->delete();

        $this->spa('GET', '/api/v1/me')->assertOk()->assertJsonPath('data.phone', self::PHONE);
    }

    public function test_the_remember_me_cookie_lasts_thirty_days(): void
    {
        $this->sendCode()->assertOk();
        $response = $this->verify(['code' => $this->codeFor(), 'name' => 'سارا'])->assertCreated();

        $cookie = collect($response->headers->getCookies())->first(fn ($c) => str_starts_with($c->getName(), 'remember_web_'));
        $this->assertNotNull($cookie);
        $this->assertEqualsWithDelta(now()->addDays(30)->getTimestamp(), $cookie->getExpiresTime(), 5);
        $this->assertTrue($cookie->isHttpOnly());
    }

    public function test_me_needs_a_signed_in_user(): void
    {
        $this->spa('GET', '/api/v1/me')->assertUnauthorized()->assertJson(['message' => 'Unauthenticated.']);
        $this->get('/api/v1/me')->assertUnauthorized(); // no Accept header: still JSON 401, never a redirect
    }

    public function test_me_shows_no_role_or_password_data(): void
    {
        $this->signIn();

        $data = $this->spa('GET', '/api/v1/me')->assertOk()->json('data');
        $this->assertSame(['id', 'name', 'phone', 'email'], array_keys($data));
    }

    public function test_logout_ends_the_session_and_the_remember_me_cookie_for_good(): void
    {
        $this->signIn();
        $signedIn = $this->jar;
        [$sessionBefore, $tokenBefore] = [$this->sessionId(), $this->csrfToken()];

        $this->spa('POST', '/api/v1/auth/logout')->assertNoContent();
        $this->spa('GET', '/api/v1/me')->assertUnauthorized();

        $this->assertSame(0, DB::table('sessions')->where('id', $sessionBefore)->count(), 'old session row deleted');
        $this->assertNotSame($sessionBefore, $this->sessionId());
        $this->assertNotSame($tokenBefore, $this->csrfToken());
        $this->assertSame([], array_filter(array_keys($this->jar), fn (string $name) => str_starts_with($name, 'remember_web_')));

        // Even the old cookies (copied before logout, remember-me included) no longer work.
        $this->jar = $signedIn;
        $this->spa('GET', '/api/v1/me')->assertUnauthorized();
    }

    public function test_logout_needs_a_signed_in_user(): void
    {
        $this->spa('POST', '/api/v1/auth/logout')->assertUnauthorized();
    }

    public function test_two_browsers_are_separate(): void
    {
        $this->signIn();

        $this->newBrowser();
        $this->spa('GET', '/api/v1/me')->assertUnauthorized();
    }

    /* ---------- only the site itself, and the old routes are gone ---------- */

    public function test_sign_in_routes_refuse_other_origins(): void
    {
        foreach (['/api/v1/auth/otp/send' => ['phone' => self::PHONE], '/api/v1/auth/otp/verify' => ['phone' => self::PHONE, 'code' => '123456', 'name' => 'x y']] as $uri => $data) {
            $this->newBrowser();
            $this->spa('POST', $uri, $data, 'https://evil.example')
                ->assertForbidden()->assertJson(['message' => 'ورود و ثبت‌نام فقط از خود سایت ممکن است.']);
            $this->assertSame([], $this->jar, 'no cookies for a foreign origin');

            $this->postJson($uri, $data)->assertForbidden(); // a plain script without the site's Origin
        }

        $this->sms()->assertNothingSent();
        $this->assertSame(0, OtpCode::count());
    }

    public function test_email_and_password_sign_in_for_customers_is_gone(): void
    {
        User::factory()->create(['email' => 'ali@example.test', 'password' => 'correct-horse-9']);

        $this->spa('POST', '/api/v1/auth/login', ['email' => 'ali@example.test', 'password' => 'correct-horse-9'])->assertNotFound();
        $this->spa('POST', '/api/v1/auth/register', ['name' => 'x', 'email' => 'n@example.test', 'password' => 'correct-horse-9', 'password_confirmation' => 'correct-horse-9'])->assertNotFound();

        $this->spa('GET', '/api/v1/me')->assertUnauthorized();
        $this->assertSame(1, User::count());
    }
}
