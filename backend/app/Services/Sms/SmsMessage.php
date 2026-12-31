<?php

namespace App\Services\Sms;

use InvalidArgumentException;

/**
 * One text message: which template, the value that fills its %token, and the full text.
 *
 * A template provider (Kavenegar) sends only the template's name and the token; the wording it
 * delivers is the one approved in its panel. The text here is what the log and fake drivers
 * record, and must say the same.
 */
final readonly class SmsMessage
{
    private function __construct(
        public SmsTemplate $template,
        public string $token,
        public string $text,
    ) {}

    public static function loginCode(string $code): self
    {
        return new self(SmsTemplate::Login, $code, LoginCodeMessage::render($code));
    }

    public static function orderPlaced(string $orderNumber): self
    {
        return self::order(SmsTemplate::Order, $orderNumber, "سفارش شما با کد {$orderNumber} در بایکو ثبت شد.");
    }

    /** For the shop itself, not the customer. */
    public static function adminOrder(string $orderNumber): self
    {
        return self::order(SmsTemplate::AdminOrder, $orderNumber, "سفارش جدید با کد {$orderNumber} در بایکو ثبت و پرداخت شد.");
    }

    private static function order(SmsTemplate $template, string $orderNumber, string $text): self
    {
        if (preg_match('/^[A-Z0-9-]+\z/', $orderNumber) !== 1) {
            throw new InvalidArgumentException('An order number is Latin capitals, digits and hyphens.');
        }

        return new self($template, $orderNumber, $text);
    }
}
