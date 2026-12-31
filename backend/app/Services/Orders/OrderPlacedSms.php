<?php

namespace App\Services\Orders;

use App\Models\Order;
use App\Services\Sms\SmsMessage;
use App\Services\Sms\SmsSender;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Texts the customer the number of an order that is now final, i.e. paid.
 *
 * The order never depends on it: the message goes out after the payment is committed and after
 * the customer's page has been answered, and a failure is only logged.
 */
class OrderPlacedSms
{
    public function sendLater(Order $order): void
    {
        DB::afterCommit(fn () => defer(fn () => $this->send($order))->always());
    }

    public function send(Order $order): void
    {
        try {
            // The customer's own number; the recipient may be someone else. Accounts from
            // before mobile sign-in may have none.
            $phone = $order->user?->phone ?? $order->recipient_phone;

            // Resolved here, so that even a wrong SMS_DRIVER cannot reach the payment.
            app(SmsSender::class)->send($phone, SmsMessage::orderPlaced($order->order_number));
        } catch (Throwable $e) {
            Log::error('Order SMS was not sent.', ['order' => $order->order_number, 'error' => $e->getMessage()]);
        }
    }
}
