<?php

namespace Tests\Feature;

use Tests\TestCase;

class HealthTest extends TestCase
{
    public function test_health_endpoint_returns_ok_json(): void
    {
        $appName = config('app.name');

        $this->assertIsString($appName);
        $this->assertNotSame('', trim($appName), 'config(app.name) must not be empty.');

        $this->getJson('/api/v1/health')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/json')
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson([
                'status' => 'ok',
                'app' => $appName,
                'database' => 'ok',
            ]);
    }

    public function test_unknown_api_route_returns_json_404(): void
    {
        // Plain get() (no Accept: application/json) proves that api/* routes
        // render errors as JSON because of bootstrap/app.php, not because of the header.
        $this->get('/api/v1/does-not-exist')
            ->assertNotFound()
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonStructure(['message']);
    }

    public function test_wrong_method_on_health_returns_json_405(): void
    {
        $this->post('/api/v1/health')
            ->assertStatus(405)
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonStructure(['message']);
    }
}
