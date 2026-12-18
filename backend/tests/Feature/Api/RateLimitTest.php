<?php

namespace Tests\Feature\Api;

use Tests\TestCase;

class RateLimitTest extends TestCase
{
    public function test_the_limit_is_sixty_requests_per_minute(): void
    {
        $this->assertSame(60, config('catalog.rate_limit_per_minute'));
    }

    public function test_requests_over_the_limit_get_429_with_retry_after(): void
    {
        for ($i = 1; $i <= 60; $i++) {
            $this->getJson('/api/v1/health')->assertOk();
        }

        $this->getJson('/api/v1/health')
            ->assertStatus(429)
            ->assertHeader('Content-Type', 'application/json')
            ->assertHeader('Retry-After')
            ->assertJsonStructure(['message']);
    }

    public function test_the_limit_is_counted_per_ip(): void
    {
        config(['catalog.rate_limit_per_minute' => 2]);

        $first = ['REMOTE_ADDR' => '10.0.0.1'];
        $second = ['REMOTE_ADDR' => '10.0.0.2'];

        $this->withServerVariables($first)->getJson('/api/v1/health')->assertOk();
        $this->withServerVariables($first)->getJson('/api/v1/health')->assertOk();
        $this->withServerVariables($first)->getJson('/api/v1/health')->assertStatus(429);

        $this->withServerVariables($second)->getJson('/api/v1/health')
            ->assertOk()
            ->assertHeader('X-RateLimit-Limit', '2')
            ->assertHeader('X-RateLimit-Remaining', '1');
    }
}
