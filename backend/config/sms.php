<?php

use App\Services\Sms\FakeSmsSender;
use App\Services\Sms\KavenegarSmsSender;
use App\Services\Sms\LogSmsSender;

return [

    /*
    | SMS (stage 9-3, decision D2): customer login codes and the confirmation of a paid order.
    |
    | driver: one of the keys of "drivers". "kavenegar" is the real one. "log" writes to storage/logs/sms.log
    | (development); "fake" keeps messages in memory (tests, set in phpunit.xml).
    | `php artisan baiku:check-production` refuses the last two in production.
    */

    'driver' => env('SMS_DRIVER', 'log'),

    'drivers' => [
        'kavenegar' => KavenegarSmsSender::class,
        'log' => LogSmsSender::class,
        'fake' => FakeSmsSender::class,
    ],

    // Drivers that never deliver a message: refused by baiku:check-production.
    'development_drivers' => ['log', 'fake'],

    // The log channel the log driver writes to (config/logging.php).
    'log_channel' => 'sms',

    /*
    | Kavenegar's verify/lookup. The templates are made and approved in its panel; a name is
    | English, without spaces or "_". The wording to register is in docs/deploy.md, section 4.
    */
    'kavenegar' => [
        'api_key' => env('KAVENEGAR_API_KEY'),
        'templates' => [
            'login' => env('KAVENEGAR_LOGIN_TEMPLATE'),
            'order' => env('KAVENEGAR_ORDER_TEMPLATE'),
        ],
        // Seconds for one request; below the 10 seconds OtpService holds its lock.
        'timeout' => 8,
    ],

];
