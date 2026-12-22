<?php

use App\Services\Payments\FakePaymentGateway;
use App\Services\Payments\SandboxPaymentGateway;

return [

    /*
    | Online payment (stage 10). Cash on delivery is gone; every order is paid online.
    |
    | driver: one of the keys of "drivers". "sandbox" is a pretend bank page on our own
    | site (development and browser checks); "fake" keeps payments in memory (tests, set in
    | phpunit.xml). The real gateway is added here once the site has Enamad (decision 7);
    | until then `php artisan baiku:check-production` fails in production.
    */

    'driver' => env('PAYMENT_DRIVER', 'sandbox'),

    'drivers' => [
        'sandbox' => SandboxPaymentGateway::class,
        'fake' => FakePaymentGateway::class,
    ],

    // Drivers that never take real money: refused by baiku:check-production.
    'development_drivers' => ['sandbox', 'fake'],

    // Decision 2: how long an unpaid order keeps its stock before it is cancelled.
    'hold_minutes' => (int) env('PAYMENT_HOLD_MINUTES', 15),

    // Starting a payment: per signed-in user. The gateway's callback: per IP.
    'start_per_minute' => 5,
    'callback_per_minute' => 30,

    'sandbox' => [
        // How long the pretend bank remembers a payment (longer than the hold).
        'ttl_minutes' => 60,
    ],

];
