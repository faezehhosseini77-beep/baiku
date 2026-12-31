<?php

namespace App\Services\Sms;

use Closure;
use PHPUnit\Framework\Assert;

/**
 * Test driver: keeps every message in memory and sends nothing.
 *
 * Bound as a singleton, so a test reads what the code under test sent through
 * app(SmsSender::class). phpunit.xml sets SMS_DRIVER=fake for the whole suite.
 */
final class FakeSmsSender implements SmsSender
{
    /** @var list<array{to: string, message: string}> */
    private array $sent = [];

    public function send(string $phone, SmsMessage $message): void
    {
        MobileNumber::assertValid($phone);

        $this->sent[] = ['to' => $phone, 'message' => $message->text];
    }

    /**
     * @return list<array{to: string, message: string}>
     */
    public function sent(?string $to = null): array
    {
        return array_values(array_filter($this->sent, fn (array $sms) => $to === null || $sms['to'] === $to));
    }

    public function lastMessageTo(string $phone): ?string
    {
        $messages = $this->sent($phone);

        return $messages === [] ? null : end($messages)['message'];
    }

    /**
     * @param  (Closure(string): bool)|null  $matches  checked against each message to that number
     */
    public function assertSentTo(string $phone, ?Closure $matches = null, int $times = 1): void
    {
        $messages = array_filter($this->sent($phone), fn (array $sms) => $matches === null || $matches($sms['message']));

        Assert::assertCount($times, $messages, "Expected {$times} matching SMS to {$phone}.");
    }

    public function assertNothingSent(): void
    {
        Assert::assertSame([], $this->sent, 'Expected no SMS to be sent.');
    }

    public function reset(): void
    {
        $this->sent = [];
    }
}
