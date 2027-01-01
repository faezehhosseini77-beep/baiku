<?php

namespace Tests\Feature\Api;

use App\Models\Category;
use Database\Seeders\CatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CategoryEndpointTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CatalogSeeder::class);
    }

    public function test_it_lists_the_seeded_root_categories_in_menu_order(): void
    {
        $response = $this->getJson('/api/v1/categories')->assertOk();

        $this->assertSame(['tires', 'oils', 'parts', 'accessories', 'others'], array_column($response->json('data'), 'slug'));
        $this->assertSame(['tire', 'oil', 'part', 'accessory', 'other'], array_column($response->json('data'), 'kind'));

        $response->assertJsonPath('data.0', [
            'id' => Category::query()->where('slug', 'tires')->value('id'),
            'slug' => 'tires',
            'name' => 'لاستیک',
            'kind' => 'tire',
            'kind_label' => 'لاستیک',
            'sort_order' => 1,
            'children' => [],
        ]);
        $this->assertSame(['engine-oils', 'gear-oils'], $response->json('data.1.children.*.slug'));
    }

    public function test_inactive_categories_and_children_of_inactive_parents_are_hidden(): void
    {
        $tires = Category::query()->where('slug', 'tires')->firstOrFail();
        $parts = Category::query()->where('slug', 'parts')->firstOrFail();

        Category::factory()->childOf($tires)->create(['slug' => 'street', 'sort_order' => 2]);
        Category::factory()->childOf($tires)->create(['slug' => 'offroad', 'sort_order' => 1]);
        Category::factory()->childOf($tires)->inactive()->create(['slug' => 'hidden-child']);
        Category::factory()->childOf($parts)->create(['slug' => 'brakes']);
        $parts->update(['is_active' => false]);

        $data = $this->getJson('/api/v1/categories')->assertOk()->json('data');

        $this->assertSame(['tires', 'oils', 'accessories', 'others'], array_column($data, 'slug'));
        $this->assertSame(['offroad', 'street'], array_column($data[0]['children'], 'slug'));
        $this->assertSame(['tire', 'tire'], array_column($data[0]['children'], 'kind'));
        $this->assertArrayNotHasKey('children', $data[0]['children'][0]);
    }

    public function test_query_count_does_not_grow_with_the_number_of_categories(): void
    {
        $before = $this->queriesFor('/api/v1/categories');

        $tires = Category::query()->where('slug', 'tires')->firstOrFail();
        Category::factory()->count(5)->create();
        Category::factory()->count(5)->childOf($tires)->create();

        $this->assertSame(2, $before);
        $this->assertSame($before, $this->queriesFor('/api/v1/categories'));
    }

    public function test_unknown_query_key_is_422(): void
    {
        $this->getJson('/api/v1/categories?kind=tire')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['kind']);
    }

    private function queriesFor(string $uri): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->getJson($uri)->assertOk();

        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
