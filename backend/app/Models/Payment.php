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

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
