<?php

namespace App\Console\Commands;

use App\Services\Payments\PaymentService;
use Illuminate\Console\Command;

/**
 * Stage 10 decision 2: cancels unpaid orders whose payment hold has run out and returns their
 * reserved stock. Scheduled every minute (routes/console.php).
 */
class ExpirePaymentsCommand extends Command
{
    protected $signature = 'baiku:expire-payments';

    protected $description = 'Cancel unpaid orders whose payment hold has run out and return their stock';

    public function handle(PaymentService $payments): int
    {
        $cancelled = $payments->expireOverdue();

        $this->info("Cancelled {$cancelled} unpaid order(s) whose payment hold had run out.");

        return self::SUCCESS;
    }
}
