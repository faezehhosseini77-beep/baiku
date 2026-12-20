<?php

namespace App\Services\Otp;

use App\Models\OtpCode;
use App\Services\Sms\LoginCodeMessage;
use App\Services\Sms\MobileNumber;
use App\Services\Sms\SmsSender;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends and checks customer login codes (stage 9-4, decisions 3 and 4).
 *
 * - A code is six random digits; only HMAC-SHA256(APP_KEY, phone|code) is stored.
 * - Valid for otp.ttl_seconds, voided after otp.max_attempts wrong tries, used once.
 * - Sending a new code voids the older ones, but only after the SMS went out: if the
 *   provider fails, nothing changes and the previous code keeps working.
 * - Send limits per number (cooldown, hour, day) and for the whole shop (day) are counted
 *   from otp_codes, so they cost nothing to check and survive cache clears.
 *
 * Phones must already be normalized (IranianMobile::normalize). Whether the number has an
 * account, and logging in, is the caller's business (stage 9-5).
 */
final class OtpService
{
    public function __construct(private readonly SmsSender $sms) {}

    /**
     * @throws OtpThrottled when no code may be sent now
     * @throws Throwable when the SMS provider fails (nothing is stored then)
     */
    public function send(string $phone, ?string $ip = null): OtpSent
    {
        MobileNumber::assertValid($phone);

        // One send at a time per number, so two quick requests cannot both pass the cooldown.
        $lock = Cache::lock("otp:send:{$phone}", 10);

        if (! $lock->get()) {
            throw new OtpThrottled(OtpThrottled::COOLDOWN, $this->seconds('otp.resend_seconds'));
        }

        try {
            $this->assertMaySend($phone);

            $code = sprintf('%06d', random_int(0, 999_999));
            $now = now();

            $row = new OtpCode;
            $row->forceFill([
                'phone' => $phone,
                'code_hash' => $this->hash($phone, $code),
                'expires_at' => $now->copy()->addSeconds($this->seconds('otp.ttl_seconds')),
                'ip_address' => $ip,
            ])->save();

            try {
                $this->sms->send($phone, LoginCodeMessage::render($code));
            } catch (Throwable $e) {
                $row->delete();

                throw $e;
            }

            OtpCode::query()->where('phone', $phone)->whereKeyNot($row->id)
                ->whereNull('consumed_at')->where('expires_at', '>', $now)
                ->update(['expires_at' => $now]);

            return new OtpSent($row->expires_at, $now->copy()->addSeconds($this->seconds('otp.resend_seconds')));
        } finally {
            $lock->release();
        }
    }

    /**
     * Checks a code typed by the customer (Persian or Arabic digits and spaces are fine).
     *
     * With $consume false a right code is confirmed but stays usable (the sign-up step that
     * still needs the customer's name, stage 9-5); a wrong code always counts as a try.
     */
    public function verify(string $phone, string $code, bool $consume = true): OtpCheck
    {
        $code = preg_replace('/\s+/u', '', strtr($code, [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ])) ?? '';

        if (preg_match(MobileNumber::PATTERN, $phone) !== 1 || preg_match('/^\d{6}\z/', $code) !== 1) {
            return OtpCheck::Expired;
        }

        $row = OtpCode::query()->where('phone', $phone)->latest('id')->first();
        $now = now();
        $max = max(1, (int) config('otp.max_attempts'));

        if ($row === null || $row->consumed_at !== null || $row->expires_at->lte($now)) {
            return OtpCheck::Expired;
        }

        if ($row->attempts >= $max) {
            return OtpCheck::Locked;
        }

        if (! hash_equals($row->code_hash, $this->hash($phone, $code))) {
            OtpCode::query()->whereKey($row->id)->where('attempts', '<', $max)->increment('attempts');

            return (int) OtpCode::query()->whereKey($row->id)->value('attempts') >= $max
                ? OtpCheck::Locked
                : OtpCheck::WrongCode;
        }

        if (! $consume) {
            return OtpCheck::Verified;
        }

        // Atomic: of two requests with the same right code, only one can use it.
        $used = OtpCode::query()->whereKey($row->id)
            ->whereNull('consumed_at')
            ->where('attempts', '<', $max)
            ->where('expires_at', '>', $now)
            ->update(['consumed_at' => $now]);

        return $used === 1 ? OtpCheck::Verified : OtpCheck::Expired;
    }

    private function assertMaySend(string $phone): void
    {
        $now = now();

        $last = OtpCode::query()->where('phone', $phone)->latest('id')->value('created_at');
        $resend = $this->seconds('otp.resend_seconds');

        if ($last !== null && ($wait = $resend - (int) Carbon::parse($last)->diffInSeconds($now)) > 0) {
            throw new OtpThrottled(OtpThrottled::COOLDOWN, $wait);
        }

        foreach ([
            OtpThrottled::PHONE_HOURLY => [3600, (int) config('otp.per_phone_hourly')],
            OtpThrottled::PHONE_DAILY => [86400, (int) config('otp.per_phone_daily')],
        ] as $reason => [$window, $limit]) {
            $this->assertUnderLimit(OtpCode::query()->where('phone', $phone), $window, $limit, $reason);
        }

        try {
            $this->assertUnderLimit(OtpCode::query(), 86400, (int) config('otp.global_daily'), OtpThrottled::GLOBAL_DAILY);
        } catch (OtpThrottled $e) {
            // Either real demand or an attack on the SMS bill: someone should look.
            Log::warning('Login code SMS: the shop-wide daily limit is reached; no more codes are sent.', [
                'limit' => (int) config('otp.global_daily'),
            ]);

            throw $e;
        }
    }

    /**
     * @param  Builder<OtpCode>  $query
     */
    private function assertUnderLimit($query, int $window, int $limit, string $reason): void
    {
        $since = now()->subSeconds($window);
        $times = $query->where('created_at', '>', $since)->orderBy('created_at')->pluck('created_at');

        if ($times->count() < max(1, $limit)) {
            return;
        }

        // Free again when the oldest message in the window leaves it.
        $oldest = Carbon::parse($times[$times->count() - max(1, $limit)]);
        $retryAfter = max(1, $window - (int) $oldest->diffInSeconds(now()));

        throw new OtpThrottled($reason, $retryAfter);
    }

    private function hash(string $phone, string $code): string
    {
        return hash_hmac('sha256', "{$phone}|{$code}", (string) config('app.key'));
    }

    private function seconds(string $key): int
    {
        return max(1, (int) config($key));
    }
}
