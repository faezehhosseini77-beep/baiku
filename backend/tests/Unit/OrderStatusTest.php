<?php

namespace Tests\Unit;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use PHPUnit\Framework\TestCase;

class OrderStatusTest extends TestCase
{
    /**
     * The full table from architecture B-4-4: every pair not listed is refused.
     */
    public function test_only_the_documented_transitions_are_allowed(): void
    {
        $allowed = [
            'awaiting_payment' => ['pending', 'cancelled'],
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

        $this->assertSame(['online'], array_map(fn (PaymentMethod $m) => $m->value, PaymentMethod::cases()), 'stage 10: online payment only, no payment on delivery');

        foreach (PaymentStatus::cases() as $case) {
            $this->assertMatchesRegularExpression('/\p{Arabic}/u', $case->label(), $case->value);
        }
        $this->assertSame('در انتظار پرداخت', OrderStatus::AwaitingPayment->label());
    }

    public function test_staff_can_only_cancel_an_unpaid_order_never_mark_it_paid(): void
    {
        $this->assertFalse(OrderStatus::AwaitingPayment->staffCanMoveTo(OrderStatus::Pending));
        $this->assertTrue(OrderStatus::AwaitingPayment->staffCanMoveTo(OrderStatus::Cancelled));

        foreach (OrderStatus::cases() as $from) {
            foreach (OrderStatus::cases() as $to) {
                if ($from === OrderStatus::AwaitingPayment && $to === OrderStatus::Pending) {
                    continue;
                }
                $this->assertSame($from->canMoveTo($to), $from->staffCanMoveTo($to), "{$from->value} → {$to->value}");
            }
        }
    }

    public function test_every_status_has_its_own_badge_colour(): void
    {
        $colours = array_map(fn (OrderStatus $s) => $s->getColor(), OrderStatus::cases());

        $this->assertSame(count($colours), count(array_unique($colours)));
        $this->assertNotContains('primary', $colours, 'the panel primary is red');
    }

    public function test_only_a_pending_payment_is_not_final(): void
    {
        $this->assertSame(['pending'], array_values(array_map(fn (PaymentStatus $s) => $s->value, array_filter(PaymentStatus::cases(), fn (PaymentStatus $s) => ! $s->isFinal()))));
    }
}
