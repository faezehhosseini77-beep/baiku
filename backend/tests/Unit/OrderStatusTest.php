<?php

namespace Tests\Unit;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use PHPUnit\Framework\TestCase;

class OrderStatusTest extends TestCase
{
    /**
     * The full table from architecture B-4-4: every pair not listed is refused.
     */
    public function test_only_the_documented_transitions_are_allowed(): void
    {
        $allowed = [
            'pending' => ['processing', 'cancelled'],
            'processing' => ['shipped', 'cancelled'],
            'shipped' => ['delivered'],
            'delivered' => [],
            'cancelled' => [],
        ];

        foreach (OrderStatus::cases() as $from) {
            foreach (OrderStatus::cases() as $to) {
                $this->assertSame(
                    in_array($to->value, $allowed[$from->value], true),
                    $from->canMoveTo($to),
                    "{$from->value} → {$to->value}",
                );
            }
        }
    }

    public function test_delivered_and_cancelled_are_final(): void
    {
        $this->assertSame(
            ['delivered', 'cancelled'],
            array_values(array_map(fn (OrderStatus $s) => $s->value, array_filter(OrderStatus::cases(), fn (OrderStatus $s) => $s->isFinal()))),
        );
    }

    public function test_every_status_and_payment_method_has_a_persian_label(): void
    {
        foreach ([...OrderStatus::cases(), ...PaymentMethod::cases()] as $case) {
            $this->assertMatchesRegularExpression('/\p{Arabic}/u', $case->label(), $case->value);
        }

        $this->assertSame(['cash_on_delivery'], array_map(fn (PaymentMethod $m) => $m->value, PaymentMethod::cases()), 'D10: the demo has one payment method');
    }
}
