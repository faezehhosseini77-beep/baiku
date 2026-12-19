<?php

namespace App\Models;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use Database\Factories\OrderFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * An order and its snapshot (architecture B-4-4, B-6).
 *
 * status is not fillable: an order is created as pending, and after that only
 * App\Services\Orders\OrderStatusChanger may change it (any other save that changes it throws).
 */
#[Fillable([
    'user_id',
    'payment_method',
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
        'status' => 'pending',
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
            'subtotal' => 'integer',
            'shipping_total' => 'integer',
            'discount_total' => 'integer',
            'grand_total' => 'integer',
            'placed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Order $order) {
            $order->order_number ??= static::newOrderNumber();
            $order->placed_at ??= now();

            if ($order->status !== OrderStatus::Pending) {
                throw new LogicException('A new order is always pending.');
            }
        });

        static::updating(function (Order $order) {
            if ($order->isDirty('status') && ! self::$statusChangeAllowed) {
                throw new LogicException('Order status changes only through OrderStatusChanger.');
            }

            if ($order->isDirty('order_number')) {
                throw new LogicException('An order number never changes.');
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

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class)->orderBy('id');
    }
}
