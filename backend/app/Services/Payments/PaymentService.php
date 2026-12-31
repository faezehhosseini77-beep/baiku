<?php

namespace App\Services\Payments;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Services\Orders\OrderPlacedSms;
use App\Services\Orders\OrderStatusChanger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Online payment of orders (stage 10, decisions 1-4).
 *
 * - start(): a new attempt for an order that is still awaiting payment and within its hold.
 *   The customer may retry until the hold runs out; the hold is never extended.
 * - complete(): the gateway's callback. The result is always asked from the gateway server to
 *   server (verify); what the callback carries is never trusted. The order and the attempt are
 *   locked, so a repeated or simultaneous callback is verified once and marks the order paid once.
 *   An attempt for an order that is no longer payable (expired, cancelled, or paid by another
 *   attempt) is never verified: the gateway then returns the money by itself.
 * - expireOverdue(): the scheduled task. Cancels unpaid orders whose hold has run out, which
 *   returns their reserved stock, and closes their open attempts.
 */
class PaymentService
{
    public function __construct(
        private readonly PaymentGateway $gateway,
        private readonly OrderStatusChanger $orders,
        private readonly OrderPlacedSms $orderSms,
    ) {}

    /**
     * @throws PaymentNotAllowed
     * @throws PaymentGatewayException when the gateway cannot be reached; the attempt is closed as failed
     */
    public function start(Order $order): PaymentRedirect
    {
        $payment = DB::transaction(function () use ($order) {
            /** @var Order $locked */
            $locked = Order::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            $this->assertPayable($locked);

            $payment = new Payment;
            $payment->order()->associate($locked);
            $payment->driver = (string) config('payment.driver');
            $payment->amount = $locked->grand_total;
            $payment->save();

            return $payment;
        });

        // Outside the transaction: no row stays locked while the gateway is called.
        try {
            $redirect = $this->gateway->start(new PaymentRequest(
                reference: $payment->reference(),
                amount: $payment->amount,
                callbackUrl: route('payments.callback', $payment),
                description: 'پرداخت سفارش '.$order->order_number.' — BAIKU',
                mobile: $order->recipient_phone,
            ));
        } catch (PaymentGatewayException $e) {
            $this->close($payment, PaymentStatus::Failed, 'start_failed');
            Log::warning('Payment could not be started.', ['payment' => $payment->id, 'driver' => $payment->driver, 'error' => $e->getMessage()]);

            throw $e;
        }

        $payment->authority = $redirect->authority;
        $payment->save();

        return $redirect;
    }

    /**
     * Handles the gateway's callback for one attempt and returns it as it now stands. Safe to
     * call any number of times.
     *
     * @param  array<string, mixed>  $callbackData  untrusted; passed to the gateway only
     */
    public function complete(Payment $payment, array $callbackData = []): Payment
    {
        return DB::transaction(function () use ($payment, $callbackData) {
            // The order first, then the attempt: the same order as start() and markPaid().
            /** @var Order $order */
            $order = Order::query()->whereKey($payment->order_id)->lockForUpdate()->firstOrFail();
            /** @var Payment $locked */
            $locked = Payment::query()->whereKey($payment->getKey())->lockForUpdate()->firstOrFail();
            $locked->setRelation('order', $order);

            if ($locked->status->isFinal()) {
                if ($locked->status === PaymentStatus::Expired) {
                    Log::warning('Late payment callback ignored: the payment hold had run out.', ['payment' => $locked->id, 'order' => $order->order_number]);
                }

                return $locked;
            }

            if ($order->status !== OrderStatus::AwaitingPayment) {
                // Cancelled by staff, or already paid by another attempt: never verify this one.
                Log::warning('Payment callback for an order that is not awaiting payment; not verified.', ['payment' => $locked->id, 'order' => $order->order_number, 'status' => $order->status->value]);

                return $this->close($locked, $order->status === OrderStatus::Cancelled ? PaymentStatus::Expired : PaymentStatus::Failed, 'order_not_payable');
            }

            if (! $order->isAwaitingPayment()) {
                // The hold ran out before the expiry task did its round (decision 4).
                Log::warning('Late payment callback: the payment hold had run out; not verified.', ['payment' => $locked->id, 'order' => $order->order_number]);
                $this->cancelOverdue($order);

                return $locked->fresh();
            }

            if ($locked->authority === null || $locked->amount !== $order->grand_total || $locked->driver !== config('payment.driver')) {
                Log::error('Payment attempt does not match its order or driver; not verified.', ['payment' => $locked->id, 'order' => $order->order_number]);

                return $this->close($locked, PaymentStatus::Failed, 'mismatch');
            }

            try {
                $result = $this->gateway->verify(new PaymentVerification(
                    authority: $locked->authority,
                    reference: $locked->reference(),
                    amount: $locked->amount,
                    callbackData: $callbackData,
                ));
            } catch (PaymentGatewayException $e) {
                // Left pending: the next callback (or the customer's retry of it) asks again.
                Log::error('Payment verification failed; left pending.', ['payment' => $locked->id, 'error' => $e->getMessage()]);

                return $locked;
            }

            if (! $result->isSuccessful()) {
                return $this->close(
                    $locked,
                    $result->outcome === PaymentOutcome::Cancelled ? PaymentStatus::Cancelled : PaymentStatus::Failed,
                    $result->reason,
                    verified: true,
                );
            }

            $locked->ref_id = $result->refId;
            $locked->card_pan = $result->cardPan;
            $this->close($locked, PaymentStatus::Succeeded, verified: true);
            $this->orders->markPaid($order);
            $this->orderSms->sendLater($order);

            return $locked;
        });
    }

    /**
     * Cancels every unpaid order whose hold has run out. Returns how many were cancelled.
     */
    public function expireOverdue(): int
    {
        $cancelled = 0;

        Order::query()
            ->where('status', OrderStatus::AwaitingPayment)
            ->where('payment_expires_at', '<=', now())
            ->orderBy('id')
            ->select('id')
            ->chunkById(100, function ($orders) use (&$cancelled) {
                foreach ($orders as $order) {
                    $cancelled += DB::transaction(function () use ($order) {
                        /** @var Order $locked */
                        $locked = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

                        // Paid or cancelled meanwhile, by a callback or by staff. (The deadline
                        // itself never changes, so the query's check of it still holds.)
                        if ($locked->status !== OrderStatus::AwaitingPayment) {
                            return 0;
                        }

                        $this->cancelOverdue($locked);

                        return 1;
                    });
                }
            });

        return $cancelled;
    }

    /** Caller holds the order's lock and has checked that its hold has run out. */
    private function cancelOverdue(Order $order): void
    {
        $order->payments()
            ->where('status', PaymentStatus::Pending)
            ->lockForUpdate()
            ->get()
            ->each(fn (Payment $payment) => $this->close($payment, PaymentStatus::Expired, 'payment_expired'));

        $this->orders->change($order, OrderStatus::Cancelled);
    }

    /**
     * @throws PaymentNotAllowed
     */
    private function assertPayable(Order $order): void
    {
        if ($order->status !== OrderStatus::AwaitingPayment) {
            throw new PaymentNotAllowed(PaymentNotAllowed::NOT_AWAITING_PAYMENT);
        }

        if (! $order->isAwaitingPayment()) {
            throw new PaymentNotAllowed(PaymentNotAllowed::PAYMENT_EXPIRED);
        }
    }

    /** verified_at is set only when the gateway was actually asked. */
    private function close(Payment $payment, PaymentStatus $status, ?string $reason = null, bool $verified = false): Payment
    {
        $payment->status = $status;
        $payment->failure_reason = $status === PaymentStatus::Succeeded ? null : $reason;
        $payment->verified_at = $verified ? now() : null;
        $payment->save();

        return $payment;
    }
}
