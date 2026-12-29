<?php

namespace App\Models;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Support\Formatting\Toman;
use App\Support\Profit;
use Database\Factories\OrderFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

/**
 * An order and its snapshot (architecture B-4-4, B-6).
 *
 * status and paid_at are not fillable: an order is created as awaiting_payment with its stock
 * reserved until payment_expires_at, and after that only App\Services\Orders\OrderStatusChanger
 * may change them (any other save that changes them throws).
 */
#[Fillable([
    'user_id',
    'payment_method',
    'shipping_method',
    'shipping_label',
    'shipping_collect',
    'subtotal',
    'shipping_total',
    'discount_total',
    'grand_total',
    'recipient_name',
    'recipient_phone',
    'province',
    'city',
    'postal_code',
    'address_line',
    'customer_note',
    'idempotency_key',
    'placed_at',
    'payment_expires_at',
])]
class Order extends Model
{
    /** @use HasFactory<OrderFactory> */
    use HasFactory;

    /** Crockford base32 without I, L, O and U: easy to read out on the phone. */
    private const NUMBER_ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    private const NUMBER_LENGTH = 10;

    private static bool $statusChangeAllowed = false;

    protected $attributes = [
        'status' => 'awaiting_payment',
        'shipping_collect' => false,
        'shipping_total' => 0,
        'discount_total' => 0,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => OrderStatus::class,
            'payment_method' => PaymentMethod::class,
            'shipping_collect' => 'boolean',
            'subtotal' => 'integer',
            'shipping_total' => 'integer',
            'discount_total' => 'integer',
            'grand_total' => 'integer',
            'placed_at' => 'datetime',
            'payment_expires_at' => 'datetime',
            'paid_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Order $order) {
            $order->order_number ??= static::newOrderNumber();
            $order->placed_at ??= now();

            if ($order->status !== OrderStatus::AwaitingPayment || $order->paid_at !== null) {
                throw new LogicException('A new order is always awaiting payment.');
            }

            if ($order->payment_expires_at === null) {
                throw new LogicException('A new order needs a payment deadline.');
            }
        });

        static::updating(function (Order $order) {
            if ($order->isDirty(['status', 'paid_at']) && ! self::$statusChangeAllowed) {
                throw new LogicException('Order status and payment change only through OrderStatusChanger.');
            }

            if ($order->isDirty('order_number')) {
                throw new LogicException('An order number never changes.');
            }

            // A snapshot: new prices or methods in the settings never reach a placed order.
            if ($order->isDirty(['shipping_method', 'shipping_label', 'shipping_collect', 'shipping_total'])) {
                throw new LogicException('An order\'s shipping never changes.');
            }

            // The hold is fixed when the order is placed; retrying payment never extends it.
            if ($order->isDirty('payment_expires_at')) {
                throw new LogicException('An order\'s payment deadline never changes.');
            }
        });
    }

    /**
     * Runs $callback with status changes allowed. Only for OrderStatusChanger.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     *
     * @internal
     */
    public static function allowingStatusChange(callable $callback): mixed
    {
        $previous = self::$statusChangeAllowed;
        self::$statusChangeAllowed = true;

        try {
            return $callback();
        } finally {
            self::$statusChangeAllowed = $previous;
        }
    }

    /**
     * A new random order number such as BK-7K3M9QX2TA (about 10^15 possibilities).
     */
    public static function newOrderNumber(): string
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $number = 'BK-';
            for ($i = 0; $i < self::NUMBER_LENGTH; $i++) {
                $number .= self::NUMBER_ALPHABET[random_int(0, strlen(self::NUMBER_ALPHABET) - 1)];
            }

            if (! static::query()->where('order_number', $number)->exists()) {
                return $number;
            }
        }

        throw new LogicException('Could not pick a free order number.');
    }

    public function getRouteKeyName(): string
    {
        return 'order_number';
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** On the goods only, without shipping; unknown while any line has no cost. */
    public function profit(): Profit
    {
        $unknown = $this->items->isEmpty() || $this->linesWithoutCost() > 0;

        return new Profit(
            $this->subtotal - $this->discount_total,
            $unknown ? null : $this->items->sum(fn (OrderItem $item) => $item->profit()->cost),
        );
    }

    public function linesWithoutCost(): int
    {
        return $this->items->whereNull('unit_cost')->count();
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class)->orderBy('id');
    }

    /** Every attempt to pay this order, oldest first. */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class)->orderBy('id');
    }

    /** The newest attempt to pay this order. */
    public function latestPayment(): HasOne
    {
        return $this->hasOne(Payment::class)->latestOfMany();
    }

    /** The verified payment, if any (MySQL allows at most one per order). */
    public function successfulPayment(): HasOne
    {
        return $this->hasOne(Payment::class)->where('status', PaymentStatus::Succeeded);
    }

    /** «تیپاکس (پس‌کرایه)», «پست پیشتاز»; null for an order from before shipping methods. */
    public function shippingText(): ?string
    {
        return $this->shipping_label === null
            ? null
            : $this->shipping_label.($this->shipping_collect ? ' (پس‌کرایه)' : '');
    }

    /** What shipping added to this order; a collect order says so, never just zero. */
    public function shippingCostText(): string
    {
        return Toman::format($this->shipping_total).($this->shipping_collect ? ' (پس‌کرایه)' : '');
    }

    /** Unpaid and its stock hold has not run out yet: the customer may still pay. */
    public function isAwaitingPayment(): bool
    {
        return $this->status === OrderStatus::AwaitingPayment
            && $this->payment_expires_at !== null
            && $this->payment_expires_at->isFuture();
    }
}
