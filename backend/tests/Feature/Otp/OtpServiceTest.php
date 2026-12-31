<?php

namespace Tests\Feature\Otp;

use App\Models\OtpCode;
use App\Services\Otp\OtpCheck;
use App\Services\Otp\OtpService;
use App\Services\Otp\OtpThrottled;
use App\Services\Sms\FakeSmsSender;
use App\Services\Sms\SmsMessage;
use App\Services\Sms\SmsSender;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

class OtpServiceTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '09121234567';

    private function otp(): OtpService
    {
        return app(OtpService::class);
    }

    private function sms(): FakeSmsSender
    {
        return app(SmsSender::class);
    }

    /** The code in the last SMS to that number, read the way a customer would. */
    private function codeSentTo(string $phone = self::PHONE): string
    {
        $message = $this->sms()->lastMessageTo($phone);
        $this->assertNotNull($message, "no SMS to {$phone}");
        $this->assertSame(1, preg_match('/BAIKU: (\d{6})\n/u', $message, $match), $message);

        return $match[1];
    }

    private function wrong(string $code): string
    {
        return sprintf('%06d', ((int) $code + 1) % 1_000_000);
    }

    private function sendAfter(int $seconds, string $phone = self::PHONE): void
    {
        $this->travel($seconds)->seconds();
        $this->otp()->send($phone);
    }

    public function test_sending_stores_only_a_keyed_hash_and_texts_the_code(): void
    {
        $this->freezeSecond();
        $sent = $this->otp()->send(self::PHONE, '203.0.113.7');

        $code = $this->codeSentTo();
        $this->sms()->assertSentTo(self::PHONE);

        $row = OtpCode::query()->sole();
        $this->assertSame(self::PHONE, $row->phone);
        $this->assertSame(hash_hmac('sha256', self::PHONE.'|'.$code, config('app.key')), $row->code_hash);
        $this->assertSame('203.0.113.7', $row->ip_address);
        $this->assertSame(0, $row->attempts);
        $this->assertNull($row->consumed_at);
        $this->assertStringNotContainsString($code, json_encode(DB::table('otp_codes')->first()));

        $this->assertTrue($sent->expiresAt->equalTo(now()->addSeconds(120)));
        $this->assertTrue($row->expires_at->equalTo(now()->addSeconds(120)));
        $this->assertTrue($sent->resendAt->equalTo(now()->addSeconds(60)));
    }

    public function test_the_right_code_works_once(): void
    {
        $this->otp()->send(self::PHONE);
        $code = $this->codeSentTo();

        $this->assertSame(OtpCheck::Verified, $this->otp()->verify(self::PHONE, $code));
        $this->assertNotNull(OtpCode::query()->sole()->consumed_at);

        $this->assertSame(OtpCheck::Expired, $this->otp()->verify(self::PHONE, $code));
        $this->assertSame(OtpCheck::Expired, $this->otp()->verify(self::PHONE, $this->wrong($code)), 'a used code is gone, not "wrong"');
    }

    public function test_persian_digits_and_spaces_in_the_typed_code_are_fine(): void
    {
        $this->otp()->send(self::PHONE);
        $persian = strtr(implode(' ', str_split($this->codeSentTo(), 3)), ['0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹']);

        $this->assertSame(OtpCheck::Verified, $this->otp()->verify(self::PHONE, $persian));
    }

    public function test_five_wrong_tries_kill_the_code_even_for_the_right_one(): void
    {
        $this->otp()->send(self::PHONE);
        $code = $this->codeSentTo();

        foreach (range(1, 4) as $try) {
            $this->assertSame(OtpCheck::WrongCode, $this->otp()->verify(self::PHONE, $this->wrong($code)), "try {$try}");
        }
        $this->assertSame(OtpCheck::Locked, $this->otp()->verify(self::PHONE, $this->wrong($code)), 'the fifth');

        $this->assertSame(OtpCheck::Locked, $this->otp()->verify(self::PHONE, $code));
        $this->assertSame(OtpCheck::Locked, $this->otp()->verify(self::PHONE, $this->wrong($code)));
        $this->assertSame(5, OtpCode::query()->sole()->attempts, 'never counts past the limit');
    }

    public function test_a_malformed_code_is_not_a_wrong_try(): void
    {
        $this->otp()->send(self::PHONE);

        foreach (['', '12345', '1234567', 'abcdef', '12-456'] as $code) {
            $this->assertSame(OtpCheck::Expired, $this->otp()->verify(self::PHONE, $code));
        }

        $this->assertSame(0, OtpCode::query()->sole()->attempts);
        $this->assertSame(OtpCheck::Verified, $this->otp()->verify(self::PHONE, $this->codeSentTo()));
    }

    public function test_a_code_lives_for_two_minutes(): void
    {
        $this->freezeSecond();
        $this->otp()->send(self::PHONE);
        $code = $this->codeSentTo();

        $this->travel(119)->seconds();
        $this->assertSame(OtpCheck::Verified, $this->otp()->verify(self::PHONE, $code));

        $this->sendAfter(61);
        $next = $this->codeSentTo();
        $this->travel(120)->seconds();
        $this->assertSame(OtpCheck::Expired, $this->otp()->verify(self::PHONE, $next));
        $this->assertSame(OtpCheck::Expired, $this->otp()->verify(self::PHONE, $this->wrong($next)), 'an expired code is gone, not "wrong"');
        $this->assertSame(0, OtpCode::query()->latest('id')->first()->attempts);
    }

    public function test_a_new_code_voids_the_older_one(): void
    {
        $this->otp()->send(self::PHONE);
        $old = $this->codeSentTo();

        $this->sendAfter(60);
        $new = $this->codeSentTo();

        $this->assertNotSame(OtpCheck::Verified, $this->otp()->verify(self::PHONE, $old));
        $this->assertTrue(OtpCode::query()->oldest('id')->first()->expires_at->lte(now()), 'the old row is expired in the database too');
        $this->assertSame(OtpCheck::Verified, $this->otp()->verify(self::PHONE, $new));
    }

    public function test_a_code_only_works_for_the_number_it_was_sent_to(): void
    {
        $this->otp()->send(self::PHONE);
        $this->otp()->send('09351234567');

        $this->assertNotSame(OtpCheck::Verified, $this->otp()->verify('09351234567', $this->codeSentTo()));
        $this->assertSame(OtpCheck::Expired, $this->otp()->verify('09191234567', $this->codeSentTo()));
        $this->assertSame(OtpCheck::Verified, $this->otp()->verify(self::PHONE, $this->codeSentTo()));
    }

    public function test_a_new_app_key_makes_old_codes_useless(): void
    {
        $this->otp()->send(self::PHONE);
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);

        $this->assertSame(OtpCheck::WrongCode, $this->otp()->verify(self::PHONE, $this->codeSentTo()));
    }

    public function test_one_minute_between_codes_to_the_same_number(): void
    {
        $this->freezeSecond();
        $this->otp()->send(self::PHONE);

        $this->travel(45)->seconds();
        $e = $this->throttled(fn () => $this->otp()->send(self::PHONE));
        $this->assertSame(OtpThrottled::COOLDOWN, $e->reason);
        $this->assertSame(15, $e->retryAfter);

        $this->otp()->send('09351234567'); // other numbers are not held up

        $this->sendAfter(15);
        $this->sms()->assertSentTo(self::PHONE, times: 2);
    }

    public function test_five_codes_an_hour_per_number(): void
    {
        $this->freezeSecond();
        $this->otp()->send(self::PHONE);
        foreach (range(2, 5) as $_) {
            $this->sendAfter(60);
        }

        $this->travel(60)->seconds(); // 4 minutes after the first
        $e = $this->throttled(fn () => $this->otp()->send(self::PHONE));
        $this->assertSame(OtpThrottled::PHONE_HOURLY, $e->reason);
        $this->assertSame(3600 - 300, $e->retryAfter, 'free when the first one leaves the hour');

        $this->travel(3600 - 300 + 1)->seconds();
        $this->otp()->send(self::PHONE);
        $this->sms()->assertSentTo(self::PHONE, times: 6);
    }

    public function test_ten_codes_a_day_per_number(): void
    {
        config(['otp.per_phone_hourly' => 100]);
        $this->freezeSecond();
        $this->otp()->send(self::PHONE);
        foreach (range(2, 10) as $_) {
            $this->sendAfter(600);
        }

        $this->travel(600)->seconds();
        $e = $this->throttled(fn () => $this->otp()->send(self::PHONE));
        $this->assertSame(OtpThrottled::PHONE_DAILY, $e->reason);
        $this->assertSame(86400 - 6000, $e->retryAfter);
    }

    public function test_the_shop_wide_daily_limit_protects_the_sms_bill_and_is_logged(): void
    {
        config(['otp.global_daily' => 3]);
        foreach (['09121111111', '09122222222', '09123333333'] as $phone) {
            $this->otp()->send($phone);
        }

        Log::shouldReceive('warning')->once()->withArgs(fn (string $message) => str_contains($message, 'shop-wide daily limit'));

        $e = $this->throttled(fn () => $this->otp()->send('09124444444'));
        $this->assertSame(OtpThrottled::GLOBAL_DAILY, $e->reason);
        $this->assertCount(3, $this->sms()->sent());
        $this->assertSame(3, OtpCode::query()->count());
    }

    public function test_limits_count_messages_that_were_sent_not_failed_attempts(): void
    {
        $this->otp()->send(self::PHONE);

        foreach (range(1, 3) as $_) {
            $this->throttled(fn () => $this->otp()->send(self::PHONE));
        }

        $this->assertSame(1, OtpCode::query()->count());
    }

    public function test_when_the_sms_fails_nothing_changes_and_the_last_code_still_works(): void
    {
        $this->otp()->send(self::PHONE);
        $code = $this->codeSentTo();
        $this->travel(61)->seconds();

        $this->app->instance(SmsSender::class, new class implements SmsSender
        {
            public function send(string $phone, SmsMessage $message): void
            {
                throw new RuntimeException('provider down');
            }
        });

        try {
            $this->otp()->send(self::PHONE);
            $this->fail('the SMS error was swallowed');
        } catch (RuntimeException $e) {
            $this->assertSame('provider down', $e->getMessage());
        }

        $this->assertSame(1, OtpCode::query()->count(), 'no row for the code that never went out');
        $this->assertSame(OtpCheck::Verified, $this->otp()->verify(self::PHONE, $code));
    }

    public function test_a_send_already_running_for_the_number_counts_as_too_soon(): void
    {
        $lock = Cache::lock('otp:send:'.self::PHONE, 10);
        $this->assertTrue($lock->get());

        try {
            $e = $this->throttled(fn () => $this->otp()->send(self::PHONE));
            $this->assertSame(OtpThrottled::COOLDOWN, $e->reason);
        } finally {
            $lock->release();
        }

        $this->sms()->assertNothingSent();
        $this->otp()->send(self::PHONE);
        $this->sms()->assertSentTo(self::PHONE);
    }

    public function test_the_same_right_code_used_twice_at_once_logs_in_only_once(): void
    {
        $this->otp()->send(self::PHONE);
        $code = $this->codeSentTo();

        // Another request uses the code between this one's read and its update.
        $done = false;
        DB::listen(function (QueryExecuted $query) use (&$done) {
            if (! $done && str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, '`otp_codes`')) {
                $done = true;
                // A different value: MySQL counts changed rows, so the same second would
                // make the service's update report 0 rows even without its guard.
                DB::table('otp_codes')->update(['consumed_at' => now()->subMinute()]);
            }
        });

        $this->assertSame(OtpCheck::Expired, $this->otp()->verify(self::PHONE, $code));
        $this->assertTrue($done);
    }

    public function test_only_normalized_numbers_are_accepted(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->otp()->send('+989121234567');
    }

    public function test_old_codes_are_pruned_after_a_week(): void
    {
        $this->freezeSecond();
        $this->otp()->send(self::PHONE);
        $this->travel(6)->days();
        $this->otp()->send('09351234567');
        $this->travel(1)->days();
        $this->travel(1)->seconds();

        $this->artisan('model:prune', ['--model' => [OtpCode::class]])->assertSuccessful();

        $this->assertSame(['09351234567'], OtpCode::query()->pluck('phone')->all());
    }

    private function throttled(callable $send): OtpThrottled
    {
        try {
            $send();
        } catch (OtpThrottled $e) {
            return $e;
        }

        $this->fail('expected OtpThrottled');
    }
}
