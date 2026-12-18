<?php

namespace Tests\Feature\Api;

use Illuminate\Support\Facades\Route;
use Tests\Feature\Api\Fixtures\ExampleListRequest;
use Tests\TestCase;

class StrictQueryRequestTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware('api')->get('/api/v1/_strict-query-test', fn (ExampleListRequest $request) => [
            'per_page' => $request->perPage(),
            'validated' => $request->validated(),
        ]);
    }

    public function test_known_keys_pass_and_per_page_defaults_to_24(): void
    {
        $this->getJson('/api/v1/_strict-query-test')
            ->assertOk()
            ->assertJsonPath('per_page', 24);

        $this->getJson('/api/v1/_strict-query-test?q=motul&page=2&per_page=48&filter[width]=90&filter[rim][]=17')
            ->assertOk()
            ->assertJsonPath('per_page', 48);
    }

    public function test_unknown_top_level_key_is_422_in_the_default_laravel_format(): void
    {
        $this->getJson('/api/v1/_strict-query-test?q=a&color=red&size=x')
            ->assertStatus(422)
            ->assertJsonStructure(['message', 'errors' => ['color', 'size']])
            ->assertJsonMissingPath('errors.q')
            ->assertJsonPath('errors.color.0', 'The color parameter is not supported.');
    }

    public function test_unknown_nested_filter_key_is_422(): void
    {
        $this->getJson('/api/v1/_strict-query-test?filter[width]=90&filter[color]=red')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['filter.color'])
            ->assertJsonMissingValidationErrors(['filter.width']);
    }

    public function test_a_group_key_given_as_a_plain_value_is_422(): void
    {
        $this->getJson('/api/v1/_strict-query-test?filter=90')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['filter']);
    }

    public function test_per_page_is_limited_to_48(): void
    {
        $this->getJson('/api/v1/_strict-query-test?per_page=49')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['per_page']);

        $this->getJson('/api/v1/_strict-query-test?per_page=0')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['per_page']);

        $this->getJson('/api/v1/_strict-query-test?page=abc')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['page']);
    }

    public function test_unknown_keys_are_reported_in_query_order(): void
    {
        $request = ExampleListRequest::create('/x', 'GET', ['zeta' => 1, 'q' => 'a', 'filter' => ['color' => 'red', 'rim' => 17], 'alpha' => 2]);

        $this->assertSame(['zeta', 'filter.color', 'alpha'], $request->unknownQueryKeys());
    }
}
