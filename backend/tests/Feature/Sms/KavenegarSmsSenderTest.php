<?php

namespace Tests\Feature\Sms;

use App\Services\Sms\KavenegarSmsSender;
use App\Services\Sms\SmsFailed;
use App\Services\Sms\SmsMessage;
use App\Services\Sms\SmsSender;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** No request leaves the machine: every answer of Kavenegar is faked. */
class KavenegarSmsSenderTest extends TestCase
{
    private const PHONE = '09121234567';

    private const KEY = 'secret-key-123';

    private const URL = 'https://api.kavenegar.com/v1/secret-key-123/verify/lookup.json';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        config([
            'sms.driver' => 'kavenegar',
            'sms.kavenegar.api_key' => self::KEY,
            'sms.kavenegar.templates' => ['login' => 'baikulogin', 'order' => 'baikuorder', 'admin_order' => 'baikuadmin'],
        ]);
    }

    private function sender(): SmsSender
    {
        $this->app->forgetInstance(SmsSender::class);

        return app(SmsSender::class);
    }

    /**
     * @return array<string, mixed>
     */
    private static function answer(int $status): array
    {
        return ['return' => ['status' => $status, 'message' => 'x'], 'entries' => $status === 200 ? [['messageid' => 1, 'status' => 5]] : null];
    }

    private function failure(SmsMessage $message): SmsFailed
    {
        try {
            $this->sender()->send(self::PHONE, $message);
        } catch (SmsFailed $e) {
            return $e;
        }

        $this->fail('the failure was swallowed');
    }

    public function test_the_login_code_goes_out_as_the_token_of_the_login_template(): void
    {
        Http::fake([self::URL => Http::response(self::answer(200))]);

        $this->assertInstanceOf(KavenegarSmsSender::class, $this->sender());
        $this->sender()->send(self::PHONE, SmsMessage::loginCode('048213'));

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r->isForm() && $r->url() === self::URL
            && $r->data() === ['receptor' => self::PHONE, 'token' => '048213', 'template' => 'baikulogin']);
    }

    public function test_the_order_number_goes_out_as_the_token_of_the_order_template(): void
    {
        Http::fake([self::URL => Http::response(self::answer(200))]);

        $this->sender()->send(self::PHONE, SmsMessage::orderPlaced('BK-7K3M9QX2TA'));

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => $r->data() === ['receptor' => self::PHONE, 'token' => 'BK-7K3M9QX2TA', 'template' => 'baikuorder']);
    }

    public function test_the_admin_notice_uses_its_own_template_and_the_same_hyphen_rule(): void
    {
        Http::fake([self::URL => Http::sequence()->push(self::answer(431), 431)->push(self::answer(200))]);

        $this->sender()->send(self::PHONE, SmsMessage::adminOrder('BK-7K3M9QX2TA'));

        $this->assertSame([
            ['receptor' => self::PHONE, 'token' => 'BK-7K3M9QX2TA', 'template' => 'baikuadmin'],
            ['receptor' => self::PHONE, 'token' => 'BK7K3M9QX2TA', 'template' => 'baikuadmin'],
        ], Http::recorded()->map(fn (array $pair) => $pair[0]->data())->all());
    }

    public function test_an_order_number_refused_for_its_hyphen_goes_out_without_it(): void
    {
        Http::fake([self::URL => Http::sequence()->push(self::answer(431), 431)->push(self::answer(200))]);

        $this->sender()->send(self::PHONE, SmsMessage::orderPlaced('BK-7K3M9QX2TA'));

        $this->assertSame(['BK-7K3M9QX2TA', 'BK7K3M9QX2TA'], Http::recorded()->map(fn (array $pair) => $pair[0]['token'])->all());
    }

    /**
     * @return array<string, array{int, int}>
     */
    public static function refusals(): array
    {
        return [
            'bad key' => [403, 403],
            'no credit' => [418, 418],
            'template not approved' => [424, 424],
            'no advanced service' => [426, 426],
            'bad token' => [431, 431],
            'an error inside an HTTP 200' => [200, 424],
            'a status we do not know' => [400, 499],
        ];
    }

    #[DataProvider('refusals')]
    public function test_a_refused_message_is_an_error_with_the_status_and_no_secret(int $http, int $status): void
    {
        Http::fake([self::URL => Http::response(self::answer($status), $http)]);

        $error = $this->failure(SmsMessage::loginCode('048213'));

        Http::assertSentCount(1);
        $this->assertStringContainsString("status {$status}", $error->getMessage());
        $this->assertHasNoSecret($error);
    }

    public function test_a_timeout_is_not_sent_again_and_does_not_show_the_key(): void
    {
        $calls = 0;
        Http::fake(function () use (&$calls) {
            $calls++;
            throw new ConnectionException('cURL error 28: timed out for '.self::URL);
        });

        $this->assertHasNoSecret($this->failure(SmsMessage::orderPlaced('BK-7K3M9QX2TA')));
        $this->assertSame(1, $calls);
    }

    public function test_an_answer_that_is_not_kavenegars_is_an_error(): void
    {
        Http::fake([self::URL => Http::response('<html>Bad gateway</html>', 502)]);

        $this->assertStringContainsString('HTTP 502', $this->failure(SmsMessage::loginCode('048213'))->getMessage());
    }

    public function test_without_a_key_or_template_nothing_is_sent(): void
    {
        Http::fake();

        foreach (['sms.kavenegar.api_key', 'sms.kavenegar.templates.login'] as $setting) {
            $before = config($setting);
            config([$setting => null]);
            $this->assertStringContainsString('KAVENEGAR_', $this->failure(SmsMessage::loginCode('048213'))->getMessage());
            config([$setting => $before]);
        }

        Http::assertNothingSent();
    }

    public function test_only_normalized_numbers_are_accepted(): void
    {
        Http::fake();

        try {
            $this->sender()->send('+989121234567', SmsMessage::loginCode('048213'));
            $this->fail('accepted');
        } catch (InvalidArgumentException) {
            Http::assertNothingSent();
        }
    }

    private function assertHasNoSecret(SmsFailed $error): void
    {
        $this->assertNull($error->getPrevious());

        foreach ([self::KEY, self::PHONE, '048213'] as $secret) {
            $this->assertStringNotContainsString($secret, (string) $error);
        }
    }
}
