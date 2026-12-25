<?php

namespace App\Models;

use App\Enums\PaymentStatus;
use Database\Factories\PaymentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * One attempt to pay an order at the gateway (stage 10).
 *
 * amount is in toman and copied from the order when the attempt starts; the gateway driver
 * converts it to rial. authority is the gateway's id for the attempt, unique per driver.
 * token is random and is the attempt's address in the callback URL (never the sequential id).
 * Nothing is mass assignable: only App\Services\Payments\PaymentService writes these rows
 * (stage 10-3), field by field.
 */
class Payment extends Model
{
    /** @use HasFactory<PaymentFactory> */
    use HasFactory;

    protected $guarded = ['*'];

    protected $attributes = [
        'status' => 'pending',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => PaymentStatus::class,
            'amount' => 'integer',
            'verified_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Payment $payment) {
            $payment->token ??= Str::random(40);
        });
    }

    public function getRouteKeyName(): string
    {
        return 'token';
    }

    /** What the gateway knows this attempt by: the order number and the attempt, e.g. BK-7K3M9QX2TA-12. */
    public function reference(): string
    {
        return $this->order->order_number.'-'.$this->id;
    }

    /** The gateway's name for staff. A test gateway is named as one: no money was taken. */
    public function driverLabel(): string
    {
        return match ($this->driver) {
            'sandbox' => 'بانک آزمایشی (بدون پول واقعی)',
            'fake' => 'درگاه تست (بدون پول واقعی)',
            default => $this->driver,
        };
    }

    /** Why the attempt did not succeed, for staff; an unknown gateway code is shown as it is. */
    public function failureLabel(): ?string
    {
        return match ($this->failure_reason) {
            null => null,
            'start_failed' => 'اتصال به درگاه برقرار نشد',
            'declined' => 'بانک پرداخت را رد کرد',
            'not_paid' => 'مشتری بدون پرداخت برگشت',
            'cancelled' => 'انصراف مشتری در بانک',
            'payment_expired' => 'مهلت پرداخت تمام شد',
            'order_not_payable' => 'سفارش قبلاً پرداخت یا لغو شده بود؛ تأیید نشد',
            'mismatch', 'amount_mismatch', 'reference_mismatch', 'unknown_authority' => 'اطلاعات پرداخت با سفارش نمی‌خواند ('.$this->failure_reason.')',
            default => $this->failure_reason,
        };
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
