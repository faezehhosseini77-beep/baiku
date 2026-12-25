<?php

namespace Tests\Feature\Cart;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\TestImages;
use Tests\TestCase;

class CartQuoteTest extends TestCase
{
    use RefreshDatabase;

    private const URI = '/api/v1/cart/quote';

    /** @var list<UploadedFile> kept so the temporary files live until the test ends */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('media-originals');
        Storage::fake('uploads', ['url' => '/uploads']);
    }

    public function test_a_cart_is_priced_with_server_prices_and_shipping_from_settings(): void
    {
        Setting::put(Setting::SHIPPING_POST_TEHRAN, '85000');
        $tire = $this->tireVariant(['price' => 1_750_000, 'label' => '90/90-17', 'stock_quantity' => 5]);
        $other = $this->tireVariant(['price' => 2_150_000, 'stock_quantity' => 3]);

        $this->quote([[$tire->id, 2], [$other->id, 1]], ['province' => 'تهران', 'city' => 'تهران', 'shipping_method' => 'post'])
            ->assertOk()
            ->assertJsonPath('data.subtotal', 2 * 1_750_000 + 2_150_000)
            ->assertJsonPath('data.shipping_total', 85_000)
            ->assertJsonPath('data.discount_total', 0)
            ->assertJsonPath('data.grand_total', 2 * 1_750_000 + 2_150_000 + 85_000)
            ->assertJsonPath('data.orderable', true)
            ->assertJsonPath('data.has_changes', false)
            ->assertJsonPath('data.items.0.variant_id', $tire->id)
            ->assertJsonPath('data.items.0.status', 'ok')
            ->assertJsonPath('data.items.0.quantity', 2)
            ->assertJsonPath('data.items.0.unit_price', 1_750_000)
            ->assertJsonPath('data.items.0.line_total', 3_500_000)
            ->assertJsonPath('data.items.0.product.slug', $tire->product->slug)
            ->assertJsonPath('data.items.0.product.kind', 'tire')
            ->assertJsonPath('data.items.0.product.image', null)
            ->assertJsonPath('data.items.0.variant.label', '90/90-17')
            ->assertJsonPath('data.items.0.variant.tire.size', '90/90-17')
            ->assertJsonPath('data.items.1.variant_id', $other->id);
    }

    public function test_the_response_has_a_fixed_shape(): void
    {
        $variant = $this->tireVariant();

        $this->quote([[$variant->id, 1], [999_999, 1]])->assertExactJsonStructure([
            'data' => [
                'items' => [
                    ['variant_id', 'status', 'status_label', 'requested_quantity', 'quantity', 'unit_price', 'line_total',
                        'product' => ['id', 'slug', 'name', 'kind', 'is_demo', 'image'],
                        'variant' => ['id', 'sku', 'label', 'price', 'compare_at_price', 'in_stock', 'max_orderable',
                            'tire' => ['size', 'width', 'aspect_ratio', 'rim_diameter', 'position', 'position_label', 'tube_type', 'tube_type_label', 'load_index', 'speed_rating']]],
                    ['variant_id', 'status', 'status_label', 'requested_quantity', 'quantity'],
                ],
                'subtotal', 'shipping_options', 'shipping_method', 'shipping_total', 'discount_total', 'grand_total', 'orderable', 'has_changes',
            ],
        ]);
    }

    public function test_prices_and_totals_sent_by_the_browser_are_ignored(): void
    {
        $variant = $this->tireVariant(['price' => 1_000_000]);

        $this->postJson(self::URI, [
            'items' => [['variant_id' => $variant->id, 'quantity' => 1, 'price' => 1, 'unit_price' => 1, 'line_total' => 1]],
            'subtotal' => 1,
            'grand_total' => 1,
            'shipping_total' => 0,
        ])
            ->assertOk()
            ->assertJsonPath('data.items.0.unit_price', 1_000_000)
            ->assertJsonPath('data.grand_total', 1_000_000);
    }

    public function test_each_line_gets_its_status(): void
    {
        $ok = $this->tireVariant(['stock_quantity' => 4]);
        $reduced = $this->tireVariant(['stock_quantity' => 2]);
        $empty = $this->tireVariant(['stock_quantity' => 0, 'price' => 700_000]);
        // Archived while its product stays on sale through another variant.
        $archived = $this->tireVariant(['stock_quantity' => 6]);
        ProductVariant::factory()->for($archived->product)->create();
        $archived->update(['is_active' => false]);

        $response = $this->quote([[$ok->id, 4], [$reduced->id, 5], [$empty->id, 1], [$archived->id, 1], [987_654, 2]])->assertOk();

        $this->assertSame(
            [
                [$ok->id, 'ok', 4, 4],
                [$reduced->id, 'quantity_reduced', 5, 2],
                [$empty->id, 'out_of_stock', 1, 0],
                [$archived->id, 'unavailable', 1, 0],
                [987_654, 'unavailable', 2, 0],
            ],
            array_map(fn (array $line) => [$line['variant_id'], $line['status'], $line['requested_quantity'], $line['quantity']], $response->json('data.items')),
        );

        $response
            ->assertJsonPath('data.items.2.unit_price', 700_000)
            ->assertJsonPath('data.items.2.line_total', 0)
            ->assertJsonPath('data.items.2.variant.in_stock', false)
            ->assertJsonPath('data.subtotal', $ok->price * 4 + $reduced->price * 2)
            ->assertJsonPath('data.has_changes', true);
    }

    public function test_a_hidden_product_or_category_makes_the_line_unavailable(): void
    {
        $inactiveProduct = $this->tireVariant();
        $inactiveProduct->product->update(['is_active' => false]);

        $hiddenCategory = $this->tireVariant();
        $hiddenCategory->product->category->update(['is_active' => false]);

        $hiddenParent = $this->tireVariant();
        $parent = Category::factory()->tire()->create();
        $hiddenParent->product->category->update(['parent_id' => $parent->id]);
        $parent->update(['is_active' => false]);

        $response = $this->quote([[$inactiveProduct->id, 1], [$hiddenCategory->id, 1], [$hiddenParent->id, 1]])->assertOk();

        foreach ($response->json('data.items') as $line) {
            $this->assertSame('unavailable', $line['status']);
            $this->assertSame(['variant_id', 'status', 'status_label', 'requested_quantity', 'quantity'], array_keys($line), 'nothing about a hidden product leaks');
        }
        $response->assertJsonPath('data.orderable', false)->assertJsonPath('data.grand_total', 0);
    }

    public function test_exact_stock_is_never_shown_and_the_cap_is_ten(): void
    {
        // A fixed price, and a stock number no id, price or total in the answer can contain.
        $plenty = $this->tireVariant(['price' => 1_000_000, 'stock_quantity' => 987_654]);

        $response = $this->quote([[$plenty->id, 25]])
            ->assertOk()
            ->assertJsonPath('data.items.0.status', 'quantity_reduced')
            ->assertJsonPath('data.items.0.quantity', 10)
            ->assertJsonPath('data.items.0.variant.max_orderable', 10);

        $this->assertStringNotContainsString('987654', $response->getContent());
        $this->assertStringNotContainsString('stock_quantity', $response->getContent());

        $this->quote([[$plenty->id, 10]])->assertJsonPath('data.items.0.status', 'ok');
    }

    public function test_no_shipping_is_charged_when_nothing_can_be_bought(): void
    {
        $empty = $this->tireVariant(['stock_quantity' => 0]);

        $this->quote([[$empty->id, 1], [123_456, 1]], ['province' => 'فارس', 'city' => 'شیراز', 'shipping_method' => 'post'])
            ->assertOk()
            ->assertJsonPath('data.subtotal', 0)
            ->assertJsonPath('data.shipping_total', 0)
            ->assertJsonPath('data.grand_total', 0)
            ->assertJsonPath('data.orderable', false);
    }

    public function test_without_a_city_shipping_is_unknown_not_free(): void
    {
        $variant = $this->tireVariant(['price' => 500_000]);

        foreach ([[], ['province' => 'تهران'], ['city' => 'تهران', 'shipping_method' => 'post'], ['province' => ' ', 'city' => '']] as $shipping) {
            $this->quote([[$variant->id, 1]], $shipping)
                ->assertOk()
                ->assertJsonPath('data.shipping_options', [])
                ->assertJsonPath('data.shipping_method', null)
                ->assertJsonPath('data.shipping_total', null)
                ->assertJsonPath('data.grand_total', 500_000);
        }
    }

    public function test_tehran_and_other_cities_get_their_own_methods_and_prices(): void
    {
        $variant = $this->tireVariant(['price' => 500_000]);
        $option = fn (string $method, string $label, bool $collect, int $cost) => compact('method', 'label', 'collect', 'cost');

        $this->quote([[$variant->id, 1]], ['province' => 'تهران', 'city' => 'تهران'])->assertJsonPath('data.shipping_options', [
            $option('courier', 'پیک فوری', true, 0),
            $option('post', 'پست پیشتاز', false, 340_000),
            $option('tipax', 'تیپاکس', true, 0),
            $option('pickup', 'تحویل حضوری', false, 0),
        ])->assertJsonPath('data.shipping_total', null);

        $this->quote([[$variant->id, 1]], ['province' => 'فارس', 'city' => 'شیراز'])->assertJsonPath('data.shipping_options', [
            $option('post', 'پست پیشتاز', false, 390_000),
            $option('tipax', 'تیپاکس', true, 0),
        ]);
    }

    public function test_the_chosen_method_sets_the_total(): void
    {
        $variant = $this->tireVariant(['price' => 500_000]);

        foreach ([
            ['تهران', 'courier', 0], ['تهران', 'post', 340_000], ['تهران', 'tipax', 0], ['تهران', 'pickup', 0],
            ['شهریار', 'post', 390_000], ['شهریار', 'tipax', 0],
        ] as [$city, $method, $cost]) {
            $this->quote([[$variant->id, 1]], ['province' => 'تهران', 'city' => $city, 'shipping_method' => $method])
                ->assertJsonPath('data.shipping_method', $method)
                ->assertJsonPath('data.shipping_total', $cost)
                ->assertJsonPath('data.grand_total', 500_000 + $cost);
        }
    }

    public function test_a_method_the_city_does_not_offer_is_dropped(): void
    {
        $variant = $this->tireVariant();

        foreach (['courier', 'pickup', 'drone'] as $method) {
            $this->quote([[$variant->id, 1]], ['province' => 'البرز', 'city' => 'کرج', 'shipping_method' => $method])
                ->assertOk()
                ->assertJsonPath('data.shipping_method', null)
                ->assertJsonPath('data.shipping_total', null);
        }
        $this->quote([[$variant->id, 1]], ['province' => ['x'], 'city' => str_repeat('ت', 61)])->assertJsonValidationErrors(['province', 'city']);
    }

    public function test_the_main_photo_is_used_when_there_is_one(): void
    {
        $variant = $this->tireVariant();
        $variant->product->addPhoto($this->photoPath());

        $image = $this->quote([[$variant->id, 1]])->json('data.items.0.product.image');

        $this->assertMatchesRegularExpression('#^/uploads/[0-9a-f-]+/.+\.webp$#', $image);
    }

    public function test_bad_input_is_a_422(): void
    {
        $variant = $this->tireVariant();
        $line = fn (array $overrides = []) => ['variant_id' => $variant->id, 'quantity' => 1, ...$overrides];

        $cases = [
            'no items' => [[], 'items'],
            'empty items' => [['items' => []], 'items'],
            'items not a list' => [['items' => ['a' => $line()]], 'items'],
            'line not an object' => [['items' => [5]], 'items.0'],
            'missing variant' => [['items' => [['quantity' => 1]]], 'items.0.variant_id'],
            'variant not an integer' => [['items' => [$line(['variant_id' => 'abc'])]], 'items.0.variant_id'],
            'variant zero' => [['items' => [$line(['variant_id' => 0])]], 'items.0.variant_id'],
            'quantity zero' => [['items' => [$line(['quantity' => 0])]], 'items.0.quantity'],
            'quantity negative' => [['items' => [$line(['quantity' => -2])]], 'items.0.quantity'],
            'quantity fraction' => [['items' => [$line(['quantity' => 1.5])]], 'items.0.quantity'],
            'quantity huge' => [['items' => [$line(['quantity' => 1000])]], 'items.0.quantity'],
            'same variant twice' => [['items' => [$line(), $line()]], 'items.0.variant_id'],
            'too many lines' => [['items' => array_map(fn ($i) => ['variant_id' => $i, 'quantity' => 1], range(1, 51))], 'items'],
        ];

        foreach ($cases as $name => [$body, $field]) {
            $this->app['cache']->store()->flush();
            $response = $this->postJson(self::URI, $body)
                ->assertStatus(422)
                ->assertJsonStructure(['message', 'errors'])
                ->assertJsonValidationErrors($field);
            $this->assertMatchesRegularExpression('/\p{Arabic}/u', $response->json('errors')[$field][0], "{$name}: Persian message");
        }

        $this->app['cache']->store()->flush();
        $this->postJson(self::URI, ['items' => array_map(fn ($i) => ['variant_id' => $i, 'quantity' => 1], range(1, 50))])->assertOk();
    }

    public function test_only_post_is_allowed(): void
    {
        $this->getJson(self::URI)->assertStatus(405);
    }

    public function test_query_count_does_not_grow_with_the_number_of_lines(): void
    {
        $few = [$this->tireVariant(), $this->oilVariant()];
        $many = [...$few, $this->tireVariant(), $this->oilVariant(), $this->tireVariant(), $this->oilVariant(), $this->tireVariant()];
        foreach ($many as $variant) {
            $variant->product->addPhoto($this->photoPath());
        }

        $countFew = $this->queriesFor(array_map(fn ($v) => [$v->id, 1], $few));
        $countMany = $this->queriesFor([...array_map(fn ($v) => [$v->id, 1], $many), [999_998, 1]]);

        $this->assertSame($countFew, $countMany);
        $this->assertLessThanOrEqual(7, $countMany);
    }

    public function test_the_limit_is_sixty_per_minute_per_ip_for_guests(): void
    {
        $this->assertSame(60, config('catalog.cart_rate_limit_per_minute'));
        config(['catalog.cart_rate_limit_per_minute' => 2]);
        $variant = $this->tireVariant();

        $first = ['REMOTE_ADDR' => '10.0.0.1'];
        $this->withServerVariables($first)->postJson(self::URI, $this->body([[$variant->id, 1]]))->assertOk();
        $this->withServerVariables($first)->postJson(self::URI, $this->body([[$variant->id, 1]]))->assertOk();
        $this->withServerVariables($first)->postJson(self::URI, $this->body([[$variant->id, 1]]))
            ->assertStatus(429)
            ->assertHeader('Retry-After');

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.2'])->postJson(self::URI, $this->body([[$variant->id, 1]]))->assertOk();
    }

    public function test_a_signed_in_user_is_limited_per_user_not_per_ip(): void
    {
        config(['catalog.cart_rate_limit_per_minute' => 2]);
        $variant = $this->tireVariant();
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum');
        foreach (['10.0.0.1', '10.0.0.2'] as $ip) {
            $this->withServerVariables(['REMOTE_ADDR' => $ip])->postJson(self::URI, $this->body([[$variant->id, 1]]))->assertOk();
        }
        // A third IP does not reset the user's limit.
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.3'])->postJson(self::URI, $this->body([[$variant->id, 1]]))->assertStatus(429);
    }

    /**
     * @param  list<array{0: int, 1: int}>  $lines
     * @return array<string, mixed>
     */
    private function body(array $lines): array
    {
        return ['items' => array_map(fn (array $line) => ['variant_id' => $line[0], 'quantity' => $line[1]], $lines)];
    }

    /**
     * @param  list<array{0: int, 1: int}>  $lines
     * @param  array<string, mixed>  $shipping
     */
    private function quote(array $lines, array $shipping = []): TestResponse
    {
        $this->app['cache']->store()->flush(); // keep the per-minute limiter out of the way

        return $this->postJson(self::URI, [...$this->body($lines), ...$shipping]);
    }

    /**
     * @param  list<array{0: int, 1: int}>  $lines
     */
    private function queriesFor(array $lines): int
    {
        $this->app['cache']->store()->flush();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->postJson(self::URI, $this->body($lines))->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function tireVariant(array $attributes = []): ProductVariant
    {
        $product = Product::factory()->tire()->create();
        $variant = $product->variants()->sole();
        $variant->update($attributes);

        return $variant->fresh();
    }

    private function oilVariant(): ProductVariant
    {
        return Product::factory()->oil()->create()->variants()->sole();
    }

    private function photoPath(): string
    {
        $this->files[] = $file = TestImages::png('quote-'.count($this->files).'.png');

        return $file->getPathname();
    }
}
