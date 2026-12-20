<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Auth\SendOtpRequest;
use App\Http\Requests\Api\V1\Auth\VerifyOtpRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\Otp\OtpCheck;
use App\Services\Otp\OtpService;
use App\Services\Otp\OtpThrottled;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Throwable;

/**
 * Customer sign-in for the site (stage 9-5): mobile number, then the SMS code. One flow
 * for both: a number without an account gets one only after its code is proven, with the
 * name asked for at that moment. Cookie sessions (Sanctum SPA, the "web" guard).
 *
 * Admin and staff never sign in here; they keep email + password in the panel.
 */
class AuthController extends Controller
{
    public function __construct(private readonly OtpService $otp) {}

    /**
     * Texts a code. The answer is the same whether or not the number has an account.
     */
    public function sendCode(SendOtpRequest $request): JsonResponse
    {
        try {
            $sent = $this->otp->send($request->validated('phone'), $request->ip());
        } catch (OtpThrottled $e) {
            return $this->throttled($e);
        } catch (Throwable $e) {
            report($e);

            return response()->json(['message' => 'ارسال پیامک ممکن نشد؛ چند دقیقهٔ دیگر دوباره تلاش کنید.'], 503);
        }

        return response()->json(['data' => [
            'expires_in' => max(0, (int) now()->diffInSeconds($sent->expiresAt)),
            'resend_in' => max(0, (int) now()->diffInSeconds($sent->resendAt)),
        ]]);
    }

    public function verifyCode(VerifyOtpRequest $request): JsonResponse
    {
        $phone = $request->validated('phone');
        $name = trim((string) $request->validated('name'));
        $user = User::query()->where('phone', $phone)->first();

        // A new number without a name: prove the code but keep it usable for the next try.
        $needsName = $user === null && $name === '';
        $result = $this->otp->verify($phone, $request->validated('code'), consume: ! $needsName);

        if ($result !== OtpCheck::Verified) {
            return $this->codeRefused($result);
        }

        if ($needsName) {
            return response()->json([
                'message' => 'این شماره هنوز حساب ندارد؛ برای ساخت حساب نام خود را وارد کنید.',
                'reason' => 'name_required',
                'errors' => ['name' => ['نام و نام خانوادگی را وارد کنید.']],
            ], 422);
        }

        // Decision 6: a code never opens an admin or staff account (they have no phone,
        // but this holds even if one was set by hand).
        if ($user !== null && $user->role !== UserRole::Customer) {
            return response()->json([
                'message' => 'این شماره برای ورود به فروشگاه قابل استفاده نیست.',
                'reason' => 'not_a_customer',
            ], 403);
        }

        $created = false;

        if ($user === null) {
            [$user, $created] = $this->createCustomer($phone, $name);
        }

        // Decision 7: remember the customer, so they do not need a new SMS every session.
        Auth::guard('web')->login($user, remember: true);
        $request->session()->regenerate(); // new session id and CSRF token (session fixation)

        return (new UserResource($user))->response()->setStatusCode($created ? 201 : 200);
    }

    public function logout(Request $request): Response
    {
        Auth::guard('web')->logout(); // also forgets the remember-me cookie
        $request->session()->invalidate(); // drop the session and its data
        $request->session()->regenerateToken(); // and the CSRF token that belonged to it

        return response()->noContent();
    }

    public function me(Request $request): UserResource
    {
        return new UserResource($request->user());
    }

    /**
     * @return array{User, bool} the account, and whether this request created it
     */
    private function createCustomer(string $phone, string $name): array
    {
        $user = new User(['name' => $name]); // role defaults to customer and is not fillable
        $user->phone = $phone; // not fillable either: only a proven number gets here

        try {
            $user->save();

            return [$user, true];
        } catch (UniqueConstraintViolationException) {
            // Created a moment ago by another request for the same, proven number.
            return [User::query()->where('phone', $phone)->firstOrFail(), false];
        }
    }

    private function codeRefused(OtpCheck $result): JsonResponse
    {
        $message = match ($result) {
            OtpCheck::WrongCode => 'کد درست نیست.',
            OtpCheck::Locked => 'چند بار کد اشتباه وارد شد؛ کد تازه بگیرید.',
            default => 'کد منقضی شده یا قبلاً استفاده شده است؛ کد تازه بگیرید.',
        };

        return response()->json([
            'message' => $message,
            'reason' => $result->value,
            'errors' => ['code' => [$message]],
        ], 422);
    }

    private function throttled(OtpThrottled $e): JsonResponse
    {
        $message = match ($e->reason) {
            OtpThrottled::COOLDOWN => "برای کد تازه {$e->retryAfter} ثانیه صبر کنید.",
            OtpThrottled::GLOBAL_DAILY => 'ارسال پیامک موقتاً ممکن نیست؛ کمی بعد دوباره تلاش کنید.',
            default => 'برای این شماره کد زیادی خواسته شده است؛ کمی بعد دوباره تلاش کنید.',
        };

        return response()->json([
            'message' => $message,
            'reason' => $e->reason,
            'retry_after' => $e->retryAfter,
        ], 429, ['Retry-After' => (string) $e->retryAfter]);
    }
}
