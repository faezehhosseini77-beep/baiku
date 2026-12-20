<?php

use App\Models\OtpCode;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
| Scheduled tasks (stage 9-7). Production runs `php artisan schedule:run` every minute from
| cron (docs/deploy.md, section 4); nothing here needs a queue worker.
|
| Delete old SMS codes daily: their phone numbers and IPs are kept only as long as the send
| limits need them (config/otp.php keep_days, at least 2 days). The model is named, so a new
| Prunable model is never deleted by surprise.
*/
Schedule::command('model:prune', ['--model' => [OtpCode::class]])
    ->dailyAt('03:30')
    ->timezone('Asia/Tehran')
    ->withoutOverlapping()
    ->description('Delete old SMS sign-in codes (OtpCode)');
