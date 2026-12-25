<?php

namespace Tests\Unit;

use App\Services\Payments\PaymentOutcome;
use App\Services\Payments\PaymentRedirect;
use App\Services\Payments\PaymentRequest;
use App\Services\Payments\PaymentResult;
use App\Services\Payments\Rial;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PaymentValueObjectsTest extends TestCase
{
    private function request(array $override = []): PaymentRequest
    {
        $args = [
            'reference' => 'pay_01HZX-9',
            'amount' => 1_850_000,
            'callbackUrl' => 'https://baiku-shop.ir/payments/callback/7',
            'description' => 'سفارش BK-1',
            ...$override,
        ];

        return new PaymentRequest(...$args);
    }

    public function test_a_valid_request_keeps_its_values(): void
    {
        $request = $this->request(['mobile' => '09121234567']);

        $this->assertSame('pay_01HZX-9', $request->reference);
        $this->assertSame(1_850_000, $request->amount);
        $this->assertSame('09121234567', $request->mobile);
        $this->request(['callbackUrl' => 'http://127.0.0.1:8000/payments/callback/7', 'amount' => 1]);
        $this->request(['reference' => str_repeat('a', 64)]);
    }

    public static function badRequests(): array
    {
        return [
            'empty reference' => [['reference' => '']],
            'reference too long' => [['reference' => str_repeat('a', 65)]],
            'reference with a slash' => [['reference' => '../7']],
            'reference with a newline' => [['reference' => "pay7\n"]],
            'zero amount' => [['amount' => 0]],
            'negative amount' => [['amount' => -5]],
            'relative callback' => [['callbackUrl' => '/payments/callback/7']],
            'javascript callback' => [['callbackUrl' => 'javascript:alert(1)']],
            'ftp callback' => [['callbackUrl' => 'ftp://baiku-shop.ir/x']],
            'callback without host' => [['callbackUrl' => 'https:///x']],
        ];
    }

    #[DataProvider('badRequests')]
    public function test_a_bad_request_is_refused(array $override): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->request($override);
    }

    public function test_redirects_are_get_or_post_to_an_http_url_with_an_authority(): void
    {
        $post = new PaymentRedirect('A1', 'https://bank.test/pay', 'POST', ['token' => 'x']);
        $this->assertSame(['token' => 'x'], $post->fields);
        $this->assertSame('GET', (new PaymentRedirect('A1', 'https://bank.test/pay'))->method);

        foreach ([['', 'https://bank.test', 'GET'], ['A1', 'https://bank.test', 'PUT'], ['A1', 'javascript:alert(1)', 'GET'], ['A1', '/relative', 'GET']] as [$authority, $url, $method]) {
            try {
                new PaymentRedirect($authority, $url, $method);
                $this->fail("accepted {$authority} {$url} {$method}");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_results(): void
    {
        $ok = PaymentResult::succeeded('REF-1', '6037-99**-****-1234');
        $this->assertTrue($ok->isSuccessful());
        $this->assertSame(['REF-1', '6037-99**-****-1234', null], [$ok->refId, $ok->cardPan, $ok->reason]);

        $failed = PaymentResult::failed('declined');
        $this->assertSame([PaymentOutcome::Failed, 'declined', null], [$failed->outcome, $failed->reason, $failed->refId]);
        $this->assertFalse($failed->isSuccessful());

        $this->assertSame(PaymentOutcome::Cancelled, PaymentResult::cancelled()->outcome);
        $this->assertFalse(PaymentResult::cancelled()->isSuccessful());
    }

    public function test_rial_is_ten_times_toman_and_refuses_what_does_not_fit(): void
    {
        $this->assertSame(18_500_000, Rial::fromToman(1_850_000));
        $this->assertSame(0, Rial::fromToman(0));
        $this->assertSame(intdiv(PHP_INT_MAX, 10) * 10, Rial::fromToman(intdiv(PHP_INT_MAX, 10)));

        foreach ([-1, intdiv(PHP_INT_MAX, 10) + 1] as $toman) {
            try {
                Rial::fromToman($toman);
                $this->fail("accepted {$toman}");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
