<?php

namespace Tests\Feature\Production;

use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\TestCase;

class DebugOffErrorsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['logging.default' => 'null']);
        Route::get('/api/v1/__boom', fn () => throw new RuntimeException('secret-detail in /var/www/app'));
        Route::get('/__boom', fn () => throw new RuntimeException('secret-detail in /var/www/app'));
    }

    public function test_with_debug_off_an_api_error_shows_no_file_trace_or_message(): void
    {
        config(['app.debug' => false]);

        $response = $this->get('/api/v1/__boom')->assertStatus(500);

        $response->assertExactJson(['message' => 'Server Error']);
        $this->assertStringNotContainsString('secret-detail', $response->getContent());
        $this->assertStringNotContainsString(base_path(), $response->getContent());
    }

    public function test_with_debug_off_a_page_error_shows_no_detail(): void
    {
        config(['app.debug' => false]);

        $response = $this->get('/__boom')->assertStatus(500);

        $this->assertStringNotContainsString('secret-detail', $response->getContent());
        $this->assertStringNotContainsString(base_path(), $response->getContent());
    }

    public function test_with_debug_on_the_detail_is_shown_so_the_checks_above_can_fail(): void
    {
        config(['app.debug' => true]);

        $this->get('/api/v1/__boom')
            ->assertStatus(500)
            ->assertJsonPath('message', 'secret-detail in /var/www/app')
            ->assertJsonStructure(['exception', 'file', 'trace']);
    }
}
