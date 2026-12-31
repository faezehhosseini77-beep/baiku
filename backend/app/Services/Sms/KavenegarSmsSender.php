<?php

namespace App\Services\Sms;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use SensitiveParameter;

/**
 * Sends through Kavenegar's verify/lookup: the name of an approved template and its %token,
 * over Kavenegar's shared service lines (no line of our own). https://kavenegar.com/rest.html
 *
 * The API key is part of the address, and an HTTP client error quotes the address: such an
 * error is never passed on, not even as the previous exception. Nothing is sent again after a
 * timeout, because the first request may have gone through. Numbers and codes are marked
 * sensitive, so the stack trace in the log does not show them either.
 */
final class KavenegarSmsSender implements SmsSender
{
    private const BASE_URL = 'https://api.kavenegar.com/v1/';

    /** "The token has a new line, space, underline or separator". */
    private const BAD_TOKEN = 431;

    private const REASONS = [
        401 => 'the account is disabled',
        403 => 'the API key is not valid (KAVENEGAR_API_KEY)',
        407 => 'no access; check the IP limits in the Kavenegar panel',
        409 => 'Kavenegar cannot answer now',
        411 => 'the receiver is not valid',
        416 => 'the IP of this server is not allowed in the Kavenegar panel',
        418 => 'the account has no credit',
        424 => 'the template was not found or is not approved yet',
        426 => 'lookup needs the advanced service on the account',
        429 => 'the IP of this server is limited',
        431 => 'the token has a character Kavenegar does not accept',
        432 => 'the template has no %token',
        451 => 'too many requests',
        501 => 'a test account can only text its owner',
    ];

    /**
     * @param  array<string, string|null>  $templates  SmsTemplate value => name in the Kavenegar panel
     */
    public function __construct(
        #[SensitiveParameter] private readonly string $apiKey,
        private readonly array $templates,
        private readonly int $timeout,
    ) {}

    public function send(#[SensitiveParameter] string $phone, SmsMessage $message): void
    {
        MobileNumber::assertValid($phone);

        $template = (string) ($this->templates[$message->template->value] ?? '');

        if ($this->apiKey === '' || $template === '') {
            throw new SmsFailed("Kavenegar is not set up for the [{$message->template->value}] message: fill in the KAVENEGAR_ keys in .env.");
        }

        $status = $this->lookup($phone, $template, $message->token);

        // The documentation refuses "separators" in a token without naming them. If the hyphen
        // of an order number (BK-7K3M9QX2TA) is one, the number goes out without it.
        if ($status === self::BAD_TOKEN && str_contains($message->token, '-')) {
            $status = $this->lookup($phone, $template, str_replace('-', '', $message->token));
        }

        if ($status !== 200) {
            $reason = self::REASONS[$status] ?? 'see the error table at kavenegar.com/rest.html';

            throw new SmsFailed("Kavenegar refused the [{$message->template->value}] message with status {$status}: {$reason}.");
        }
    }

    /** Kavenegar's own status of the request; 200 means accepted. */
    private function lookup(#[SensitiveParameter] string $phone, string $template, #[SensitiveParameter] string $token): int
    {
        try {
            /** @var Response $response */
            $response = Http::asForm()->acceptJson()
                ->connectTimeout(min(5, $this->timeout))
                ->timeout($this->timeout)
                ->withoutRedirecting()
                ->post(self::BASE_URL.rawurlencode($this->apiKey).'/verify/lookup.json', [
                    'receptor' => $phone,
                    'token' => $token,
                    'template' => $template,
                ]);
        } catch (ConnectionException) {
            throw new SmsFailed('Kavenegar could not be reached, or did not answer in time.');
        }

        $status = $response->json('return.status');

        if (! is_numeric($status)) {
            throw new SmsFailed("Kavenegar gave an unreadable answer (HTTP {$response->status()}).");
        }

        return (int) $status;
    }
}
