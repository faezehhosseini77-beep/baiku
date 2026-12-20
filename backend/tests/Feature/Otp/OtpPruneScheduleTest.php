<?php

namespace Tests\Feature\Otp;

use App\Models\OtpCode;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Old SMS codes are deleted by the scheduler (stage 9-7): cron runs schedule:run every minute
 * on the server, and this task runs once a day.
 */
class OtpPruneScheduleTest extends TestCase
{
    use RefreshDatabase;

    private function pruneEvent(): Event
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn (Event $event) => str_contains((string) $event->command, 'model:prune'));

        $this->assertCount(1, $events, 'one scheduled model:prune');

        return $events->sole();
    }

    public function test_model_prune_is_scheduled_daily_for_otp_codes_only(): void
    {
        $event = $this->pruneEvent();

        $this->assertStringContainsString(OtpCode::class, str_replace('\\\\', '\\', (string) $event->command));
        $this->assertSame('30 3 * * *', $event->expression);
        $this->assertSame('Asia/Tehran', (string) $event->timezone);
        $this->assertTrue($event->withoutOverlapping);
    }

    public function test_it_runs_at_half_past_three_tehran_time_and_not_at_other_times(): void
    {
        $event = $this->pruneEvent();

        $this->travelTo(Carbon::parse('2026-12-21 03:30:00', 'Asia/Tehran'));
        $this->assertTrue($event->isDue($this->app));

        $this->travelTo(Carbon::parse('2026-12-21 03:31:00', 'Asia/Tehran'));
        $this->assertFalse($event->isDue($this->app));

        $this->travelTo(Carbon::parse('2026-12-21 03:30:00', 'UTC'));
        $this->assertFalse($event->isDue($this->app), 'Tehran time, not UTC');
    }

    public function test_the_scheduled_command_deletes_only_old_codes(): void
    {
        $insert = fn (Carbon $at) => DB::table('otp_codes')->insert([
            'phone' => '09121234567',
            'code_hash' => str_repeat('a', 64),
            'attempts' => 0,
            'expires_at' => $at->copy()->addMinutes(2),
            'created_at' => $at,
            'updated_at' => $at,
        ]);
        $insert(now()->subDays(8));
        $insert(now()->subDays(6));
        $insert(now());

        $this->assertSame(0, Artisan::call('model:prune', ['--model' => [OtpCode::class]]));

        $this->assertSame(2, OtpCode::count());
        $this->assertSame(0, OtpCode::query()->where('created_at', '<', now()->subDays(7))->count());
    }
}
