<?php

namespace Tests\Feature\Sms;

use App\Services\Sms\FakeSmsSender;
use App\Services\Sms\LogSmsSender;
use App\Services\Sms\SmsMessage;
use App\Services\Sms\SmsSender;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;
use Tests\TestCase;

class SmsSenderTest extends TestCase
{
    private string $logFile;

    protected function setUp(): void
    {
        parent::setUp();

        // The log driver writes to a temp file here, never to the real storage/logs/sms.log.
        $this->logFile = sys_get_temp_dir().'/baiku-sms-'.bin2hex(random_bytes(4)).'.log';
        config(['logging.channels.sms.path' => $this->logFile]);
    }

    protected function tearDown(): void
    {
        File::delete($this->logFile);

        parent::tearDown();
    }

    private function resolve(string $driver): SmsSender
    {
        config(['sms.driver' => $driver]);
        $this->app->forgetInstance(SmsSender::class);

        return $this->app->make(SmsSender::class);
    }

    public function test_the_test_suite_runs_on_the_fake_driver_as_one_shared_instance(): void
    {
        $this->assertSame('fake', config('sms.driver'));
        $this->assertInstanceOf(FakeSmsSender::class, app(SmsSender::class));
        $this->assertSame(app(SmsSender::class), app(SmsSender::class));
    }

    public function test_the_log_driver_writes_to_its_own_log_file_and_sends_nothing(): void
    {
        $sender = $this->resolve('log');
        $this->assertInstanceOf(LogSmsSender::class, $sender);

        $sender->send('09121234567', SmsMessage::loginCode('123456'));

        $log = File::get($this->logFile);
        $this->assertStringContainsString('SMS (log driver, not sent)', $log);
        $this->assertStringContainsString('09121234567', $log);
        $this->assertStringContainsString('123456', $log);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function brokenDrivers(): array
    {
        return [
            'unknown' => ['carrier-pigeon'],
            'empty' => [''],
            'not a sender' => ['not-a-sender'],
        ];
    }

    #[DataProvider('brokenDrivers')]
    public function test_a_driver_that_is_not_a_registered_sender_is_refused(string $driver): void
    {
        config(['sms.drivers.not-a-sender' => stdClass::class]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown SMS driver');

        $this->resolve($driver);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unnormalizedNumbers(): array
    {
        return [
            'without the leading 0' => ['9121234567'],
            'international' => ['+989121234567'],
            'persian digits' => ['۰۹۱۲۱۲۳۴۵۶۷'],
            'too short' => ['0912123456'],
            'too long' => ['091212345678'],
            'landline' => ['02112345678'],
            'trailing newline' => ["09121234567\n"],
            'spaces' => ['0912 123 4567'],
        ];
    }

    #[DataProvider('unnormalizedNumbers')]
    public function test_every_driver_refuses_a_number_that_was_not_normalized(string $phone): void
    {
        foreach (['fake', 'log'] as $driver) {
            try {
                $this->resolve($driver)->send($phone, SmsMessage::loginCode('123456'));
                $this->fail("{$driver} accepted ".json_encode($phone));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->resolve('fake');
        app(SmsSender::class)->assertNothingSent();
        $this->assertFileDoesNotExist($this->logFile, 'nothing was logged either');
    }

    public function test_the_fake_driver_records_and_answers_questions(): void
    {
        /** @var FakeSmsSender $sms */
        $sms = app(SmsSender::class);
        $sms->assertNothingSent();

        $first = SmsMessage::loginCode('111111');
        $second = SmsMessage::orderPlaced('BK-7K3M9QX2TA');
        $sms->send('09121234567', $first);
        $sms->send('09351234567', SmsMessage::loginCode('222222'));
        $sms->send('09121234567', $second);

        $this->assertCount(3, $sms->sent());
        $this->assertSame([$first->text, $second->text], array_column($sms->sent('09121234567'), 'message'));
        $this->assertSame($second->text, $sms->lastMessageTo('09121234567'));
        $this->assertNull($sms->lastMessageTo('09191234567'));
        $sms->assertSentTo('09121234567', times: 2);
        $sms->assertSentTo('09121234567', fn (string $message) => $message === $first->text);
        $sms->assertSentTo('09191234567', times: 0);

        try {
            $sms->assertNothingSent();
            $this->fail('assertNothingSent passed with messages sent');
        } catch (AssertionFailedError) {
            $this->addToAssertionCount(1);
        }

        $sms->reset();
        $sms->assertNothingSent();
    }

    public function test_the_fake_does_not_carry_messages_from_one_test_to_the_next(): void
    {
        app(SmsSender::class)->assertNothingSent();
    }
}
