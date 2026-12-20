<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class HealthLimitsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        RateLimiter::clear('health');
    }

    public function test_the_health_limit_is_300_per_minute_by_default_apart_from_the_catalog(): void
    {
        $this->assertSame(300, config('catalog.health_rate_limit_per_minute'));
        $this->assertSame(60, config('catalog.rate_limit_per_minute'));
    }

    public function test_monitors_get_300_answers_a_minute_then_a_429(): void
    {
        for ($i = 1; $i <= 300; $i++) {
            $response = $this->getJson('/api/v1/health');

            if ($response->status() !== 200) {
                $this->fail("request {$i} got {$response->status()}, expected 200");
            }
        }

        $this->getJson('/api/v1/health')->assertStatus(429)->assertHeader('Retry-After');
    }

    public function test_health_and_catalog_have_separate_counters(): void
    {
        config(['catalog.rate_limit_per_minute' => 3, 'catalog.health_rate_limit_per_minute' => 5]);

        // The catalog limit is used up: health still answers.
        for ($i = 0; $i < 3; $i++) {
            $this->getJson('/api/v1/categories')->assertOk();
        }
        $this->getJson('/api/v1/categories')->assertStatus(429);
        $this->getJson('/api/v1/health')->assertOk();

        // The health limit is used up: it does not spill into anything else.
        for ($i = 0; $i < 4; $i++) {
            $this->getJson('/api/v1/health')->assertOk();
        }
        $this->getJson('/api/v1/health')->assertStatus(429);
    }

    public function test_the_health_limit_counts_per_ip(): void
    {
        config(['catalog.health_rate_limit_per_minute' => 2]);

        $first = ['REMOTE_ADDR' => '203.0.113.10'];
        $this->withServerVariables($first)->getJson('/api/v1/health')->assertOk();
        $this->withServerVariables($first)->getJson('/api/v1/health')->assertOk();
        $this->withServerVariables($first)->getJson('/api/v1/health')->assertStatus(429);

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.20'])->getJson('/api/v1/health')->assertOk();
    }

    public function test_a_database_outage_answers_503_without_connection_details(): void
    {
        Log::spy();
        $connection = config('database.default');
        $settings = config("database.connections.{$connection}");
        config(["database.connections.{$connection}.host" => '127.0.0.1', "database.connections.{$connection}.port" => 1]);
        DB::purge($connection);

        $response = $this->getJson('/api/v1/health')
            ->assertStatus(503)
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson([
                'status' => 'error',
                'app' => config('app.name'),
                'database' => 'unavailable',
            ]);

        foreach (['username', 'database', 'password'] as $secret) {
            if (filled($settings[$secret] ?? null)) {
                $this->assertStringNotContainsString((string) $settings[$secret], $response->getContent());
            }
        }

        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context) => str_contains($message, 'database') && array_keys($context) === ['exception'],
        );
    }
}
