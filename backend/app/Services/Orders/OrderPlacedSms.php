<?php

namespace App\Services\Orders;

use App\Models\Order;
use App\Services\Sms\AdminPhones;
use App\Services\Sms\SmsMessage;
use App\Services\Sms\SmsSender;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Texts the number of an order that is now final, i.e. paid: to the customer, then to the
 * shop's own numbers (AdminPhones).
 *
 * The order never depends on it: the messages go out after the payment is committed and after
 * the customer's page has been answered. Each is sent on its own, so one that fails stops none
 * of the others; it is only logged, without the number.
 */
class OrderPlacedSms
{
    public function sendLater(Order $order): void
    {
        DB::afterCommit(fn () => defer(fn () => $this->send($order))->always());
    }

    public function send(Order $order): void
    {
        $this->sendToCustomer($order);
        $this->sendToAdmins($order);
    }

    private function sendToCustomer(Order $order): void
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

    private function sendToAdmins(Order $order): void
    {
        $phones = AdminPhones::fromConfig();

        if ($phones->invalid !== []) {
            Log::error('KAVENEGAR_ADMIN_PHONES has entries that are not mobile numbers; they were skipped.', ['order' => $order->order_number, 'entries' => $phones->invalid]);
        }

        foreach ($phones->valid as $phone) {
            try {
                app(SmsSender::class)->send($phone, SmsMessage::adminOrder($order->order_number));
            } catch (Throwable $e) {
                Log::error('Admin order SMS was not sent.', ['order' => $order->order_number, 'error' => $e->getMessage()]);
            }
        }
    }
}
