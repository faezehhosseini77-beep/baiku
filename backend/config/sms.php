<?php

use App\Services\Sms\FakeSmsSender;
use App\Services\Sms\LogSmsSender;

return [

    /*
    | SMS (stage 9-3, decision D2): customer login codes go out by text message.
    |
    | driver: one of the keys of "drivers". "log" writes to storage/logs/sms.log
    | (development); "fake" keeps messages in memory (tests, set in phpunit.xml).
    | The real provider is added here once it is chosen; until then
    | `php artisan baiku:check-production` fails in production.
    */

    'driver' => env('SMS_DRIVER', 'log'),

    'drivers' => [
        'log' => LogSmsSender::class,
        'fake' => FakeSmsSender::class,
    ],

    // Drivers that never deliver a message: refused by baiku:check-production.
    'development_drivers' => ['log', 'fake'],

    // The log channel the log driver writes to (config/logging.php).
    'log_channel' => 'sms',

];
