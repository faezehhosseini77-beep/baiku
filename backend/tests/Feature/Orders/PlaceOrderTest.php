<?php

namespace Tests\Feature\Orders;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class PlaceOrderTest extends TestCase
{
    use RefreshDatabase;

    private const URI = '/api/v1/orders';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
    }

    public function test_an_order_is_placed_with_server_prices_a_snapshot_and_stock_taken(): void
    {
        $this->freezeTime();
        Setting::put(Setting::SHIPPING_POST_TEHRAN, '85000');
        $tire = $this->tireVariant(['price' => 1_750_000, 'stock_quantity' => 5, 'label' => '90/90-17']);
        $oil = $this->oilVariant(['price' => 690_000, 'stock_quantity' => 3]);
        $total = 2 * 1_750_000 + 690_000 + 85_000;
        $key = (string) Str::uuid();

        $response = $this->placeOrder([[$tire->id, 2], [$oil->id, 1]], $total, key: $key, address: [
            'recipient_phone' => '۰۹۱۲ ۳۴۵-۶۷۸۹',
            'postal_code' => '١٢٣٤٥٦٧٨٩٠',
            'shipping_method' => 'post',
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.status', 'awaiting_payment')
            ->assertJsonPath('data.status_label', 'در انتظار پرداخت')
            ->assertJsonPath('data.payment_method', 'online')
            ->assertJsonPath('data.subtotal', 2 * 1_750_000 + 690_000)
            ->assertJsonPath('data.shipping', ['method' => 'post', 'label' => 'پست پیشتاز', 'collect' => false])
            ->assertJsonPath('data.shipping_total', 85_000)
            ->assertJsonPath('data.grand_total', $total)
            ->assertJsonPath('data.items_count', 2)
            ->assertJsonPath('data.recipient.phone', '09123456789')
            ->assertJsonPath('data.recipient.postal_code', '1234567890')
            ->assertJsonPath('data.items.0.product_name', $tire->product->name)
            ->assertJsonPath('data.items.0.variant_label', '90/90-17')
            ->assertJsonPath('data.items.0.unit_price', 1_750_000)
            ->assertJsonPath('data.items.0.quantity', 2)
            ->assertJsonPath('data.items.0.line_total', 3_500_000)
            ->assertJsonPath('data.items.0.specs.kind', 'tire')
            ->assertJsonPath('data.items.0.specs.tire.size', '90/90-17')
            ->assertJsonPath('data.items.1.specs.kind', 'oil')
            ->assertJsonPath('data.items.1.specs.oil.volume_ml', $oil->oilVariantSpec->volume_ml);
        $this->assertMatchesRegularExpression('/^BK-[0-9A-Z]{10}$/', $response->json('data.order_number'));
        $this->assertArrayNotHasKey('variant_id', $response->json('data.items.0'));

        $order = Order::query()->sole();
        $this->assertSame([$this->user->id, $key, OrderStatus::AwaitingPayment], [$order->user_id, $order->idempotency_key, $order->status]);
        $this->assertNull($order->paid_at);
        $this->assertSame(now()->addMinutes(15)->timestamp, $order->payment_expires_at->timestamp, 'held for PAYMENT_HOLD_MINUTES');
        $this->assertSame(3, $tire->fresh()->stock_quantity, 'the stock is reserved at once');
        $this->assertSame(2, $oil->fresh()->stock_quantity);
        $this->assertSame(2, $tire->product->fresh()->sales_count);
        $this->assertSame(1, $oil->product->fresh()->sales_count);
    }

    public function test_the_payment_hold_follows_the_config(): void
    {
        $this->freezeTime();
        config(['payment.hold_minutes' => 30]);
        $variant = $this->tireVariant(['price' => 1000]);

        $this->placeOrder([[$variant->id, 1]], 1000)->assertCreated();

        $this->assertSame(now()->addMinutes(30)->timestamp, Order::query()->sole()->payment_expires_at->timestamp);
    }

    public function test_the_same_idempotency_key_returns_the_same_order_once(): void
    {
        $variant = $this->tireVariant(['price' => 1_000_000, 'stock_quantity' => 5]);
        $key = (string) Str::uuid();

        $first = $this->placeOrder([[$variant->id, 1]], 1_000_000, key: $key)->assertCreated();
        $second = $this->placeOrder([[$variant->id, 1]], 1_000_000, key: $key)->assertOk();

        $this->assertSame($first->json('data.order_number'), $second->json('data.order_number'));
        $this->assertSame(1, Order::query()->count());
        $this->assertSame(4, $variant->fresh()->stock_quantity, 'stock taken once');
    }

    public function test_a_retry_after_buying_the_last_unit_still_returns_the_order(): void
    {
        // The response was lost on the network; the browser sends the same request again.
        $variant = $this->tireVariant(['price' => 1_000_000, 'stock_quantity' => 1]);
        $key = (string) Str::uuid();

        $number = $this->placeOrder([[$variant->id, 1]], 1_000_000, key: $key)->assertCreated()->json('data.order_number');

        $this->placeOrder([[$variant->id, 1]], 1_000_000, key: $key)
            ->assertOk()
            ->assertJsonPath('data.order_number', $number);
        $this->assertSame(0, $variant->fresh()->stock_quantity);
    }

    public function test_an_idempotency_key_belongs_to_one_user(): void
    {
        $variant = $this->tireVariant(['price' => 1_000_000]);
        $key = (string) Str::uuid();

        $this->placeOrder([[$variant->id, 1]], 1_000_000, key: $key)->assertCreated();
        $this->actingAs(User::factory()->create(), 'sanctum');
        $this->placeOrder([[$variant->id, 1]], 1_000_000, key: $key)->assertCreated();

        $this->assertSame(2, Order::query()->count());
    }

    public function test_a_price_change_since_the_quote_is_a_409_with_the_new_total(): void
    {
        $variant = $this->tireVariant(['price' => 1_000_000, 'stock_quantity' => 5]);
        $variant->update(['price' => 1_200_000]);
        $key = (string) Str::uuid();

        $this->placeOrder([[$variant->id, 2]], 2_000_000, key: $key)
            ->assertStatus(409)
            ->assertJsonPath('reason', 'price_changed')
            ->assertJsonPath('quote.grand_total', 2_400_000)
            ->assertJsonPath('quote.items.0.status', 'ok')
            ->assertJsonPath('quote.items.0.unit_price', 1_200_000)
            ->assertJsonStructure(['message', 'reason', 'quote' => ['items', 'subtotal', 'shipping_total', 'grand_total']]);

        $this->assertNothingWritten($variant, 5);

        // Confirming the new total with the same key now works.
        $this->placeOrder([[$variant->id, 2]], 2_400_000, key: $key)->assertCreated();
    }

    public function test_a_shipping_fee_change_is_a_price_change_too(): void
    {
        $variant = $this->tireVariant(['price' => 1_000_000]);
        $this->placeOrder([[$variant->id, 1]], 1_340_000, address: ['shipping_method' => 'post'])->assertCreated();
        Setting::put(Setting::SHIPPING_POST_TEHRAN, '50000');

        $this->placeOrder([[$variant->id, 1]], 1_340_000, address: ['shipping_method' => 'post'])
            ->assertStatus(409)
            ->assertJsonPath('reason', 'price_changed')
            ->assertJsonPath('quote.shipping_method', 'post')
            ->assertJsonPath('quote.shipping_total', 50_000)
            ->assertJsonPath('quote.grand_total', 1_050_000);

        $placed = Order::query()->sole();
        $this->assertSame([340_000, 1_340_000], [$placed->shipping_total, $placed->grand_total], 'a placed order keeps its shipping');
    }

    public function test_a_collect_order_adds_nothing_and_is_marked_collect(): void
    {
        $variant = $this->tireVariant(['price' => 1_000_000]);

        $this->placeOrder([[$variant->id, 1]], 1_000_000, address: ['shipping_method' => 'courier'])
            ->assertCreated()
            ->assertJsonPath('data.shipping', ['method' => 'courier', 'label' => 'پیک فوری', 'collect' => true])
            ->assertJsonPath('data.shipping_total', 0)
            ->assertJsonPath('data.grand_total', 1_000_000);

        $order = Order::query()->sole();
        $this->assertSame(['courier', 'پیک فوری', true], [$order->shipping_method, $order->shipping_label, $order->shipping_collect]);
    }

    public function test_the_city_decides_the_price_and_the_allowed_methods(): void
    {
        $variant = $this->tireVariant(['price' => 1_000_000]);
        $shiraz = ['province' => 'فارس', 'city' => 'شیراز'];

        foreach (['courier', 'pickup'] as $method) {
            $this->placeOrder([[$variant->id, 1]], 1_000_000, address: [...$shiraz, 'shipping_method' => $method])
                ->assertStatus(422)
                ->assertJsonPath('errors.shipping_method.0', 'این روش ارسال برای شهر شما نیست؛ یک روش دیگر انتخاب کنید.');
        }
        $this->assertNothingWritten($variant, 10);

        // the Tehran price is not enough for Shiraz
        $this->placeOrder([[$variant->id, 1]], 1_340_000, address: [...$shiraz, 'shipping_method' => 'post'])
            ->assertStatus(409)
            ->assertJsonPath('quote.grand_total', 1_390_000);
        $this->placeOrder([[$variant->id, 1]], 1_390_000, address: [...$shiraz, 'shipping_method' => 'post'])->assertCreated();
    }

    public function test_prices_from_the_browser_are_never_used(): void
    {
        $variant = $this->tireVariant(['price' => 1_000_000]);

        $this->postJson(self::URI, [
            ...$this->body([[$variant->id, 1]], 1),
            'items' => [['variant_id' => $variant->id, 'quantity' => 1, 'price' => 1, 'unit_price' => 1]],
            'subtotal' => 1,
            'grand_total' => 1,
        ], $this->headers())->assertStatus(409)->assertJsonPath('quote.grand_total', 1_000_000);

        $this->assertSame(0, Order::query()->count());
    }

    public function test_a_changed_cart_is_a_409_and_nothing_is_written(): void
    {
        $ok = $this->tireVariant(['price' => 100_000, 'stock_quantity' => 5]);

        $empty = $this->tireVariant(['price' => 100_000, 'stock_quantity' => 0]);
        $short = $this->tireVariant(['price' => 100_000, 'stock_quantity' => 1]);
        $archived = $this->tireVariant(['price' => 100_000]);
        ProductVariant::factory()->for($archived->product)->create();
        $archived->update(['is_active' => false]);
        $hidden = $this->tireVariant(['price' => 100_000]);
        $hidden->product->update(['is_active' => false]);

        foreach ([[$empty, 1, 'out_of_stock'], [$short, 2, 'quantity_reduced'], [$archived, 1, 'unavailable'], [$hidden, 1, 'unavailable'], [null, 1, 'unavailable']] as [$variant, $quantity, $status]) {
            $id = $variant?->id ?? 999_999;
            $this->placeOrder([[$ok->id, 1], [$id, $quantity]], 100_000 * (1 + $quantity))
                ->assertStatus(409)
                ->assertJsonPath('reason', 'cart_changed')
                ->assertJsonPath('quote.items.0.status', 'ok')
                ->assertJsonPath('quote.items.1.status', $status);
        }

        $this->assertNothingWritten($ok, 5);
        $this->assertSame(1, $short->fresh()->stock_quantity);
    }

    public function test_the_last_units_can_be_bought_and_then_nothing_more(): void
    {
        $variant = $this->tireVariant(['price' => 100_000, 'stock_quantity' => 2]);

        $this->placeOrder([[$variant->id, 2]], 200_000)->assertCreated();
        $this->assertSame(0, $variant->fresh()->stock_quantity);

        $this->placeOrder([[$variant->id, 1]], 100_000)->assertStatus(409)->assertJsonPath('quote.items.0.status', 'out_of_stock');
        $this->assertSame(0, $variant->fresh()->stock_quantity);
    }

    public function test_an_old_order_keeps_its_names_and_amounts(): void
    {
        $variant = $this->tireVariant(['price' => 1_000_000, 'label' => 'قدیمی']);
        $number = $this->placeOrder([[$variant->id, 1]], 1_000_000)->assertCreated()->json('data.order_number');
        $name = $variant->product->name;

        $variant->update(['price' => 1_500_000, 'label' => 'جدید', 'is_active' => false]);
        $variant->product->update(['name' => 'نام تازه']);
        $variant->tireSpec->update(['size' => '100/80-17', 'width' => 100, 'aspect_ratio' => 80]);

        $this->getJson(self::URI.'/'.$number)
            ->assertOk()
            ->assertJsonPath('data.items.0.product_name', $name)
            ->assertJsonPath('data.items.0.variant_label', 'قدیمی')
            ->assertJsonPath('data.items.0.unit_price', 1_000_000)
            ->assertJsonPath('data.items.0.specs.tire.size', '90/90-17')
            ->assertJsonPath('data.grand_total', 1_000_000);
    }

    public function test_guests_cannot_place_orders(): void
    {
        $variant = $this->tireVariant();

        $this->postJson(self::URI, $this->body([[$variant->id, 1]], $variant->price), ['Idempotency-Key' => (string) Str::uuid()])->assertUnauthorized();
        $this->assertSame(0, Order::query()->count());
    }

    public function test_bad_input_is_a_422(): void
    {
        $variant = $this->tireVariant(['price' => 1000]);
        $good = $this->body([[$variant->id, 1]], 1000);

        $cases = [
            'no key' => [$good, ['Idempotency-Key' => null], 'idempotency_key'],
            'short key' => [$good, ['Idempotency-Key' => 'abc'], 'idempotency_key'],
            'bad key' => [$good, ['Idempotency-Key' => str_repeat('x', 20).' <script>'], 'idempotency_key'],
            'no items' => [[...$good, 'items' => []], [], 'items'],
            'no total' => [array_diff_key($good, ['expected_total' => 1]), [], 'expected_total'],
            'negative total' => [[...$good, 'expected_total' => -1], [], 'expected_total'],
            'unknown payment' => [[...$good, 'payment_method' => 'card'], [], 'payment_method'],
            'cash on delivery is gone' => [[...$good, 'payment_method' => 'cash_on_delivery'], [], 'payment_method'],
            'no shipping method' => [array_diff_key($good, ['shipping_method' => 1]), [], 'shipping_method'],
            'unknown shipping method' => [[...$good, 'shipping_method' => 'drone'], [], 'shipping_method'],
            'shipping method not a string' => [[...$good, 'shipping_method' => ['post']], [], 'shipping_method'],
            'no payment method' => [[...$good, 'payment_method' => null], [], 'payment_method'],
            'short name' => [[...$good, 'recipient_name' => 'ab'], [], 'recipient_name'],
            'bad phone' => [[...$good, 'recipient_phone' => '0912345'], [], 'recipient_phone'],
            'landline' => [[...$good, 'recipient_phone' => '02112345678'], [], 'recipient_phone'],
            'bad postal' => [[...$good, 'postal_code' => '12345'], [], 'postal_code'],
            'no city' => [[...$good, 'city' => ''], [], 'city'],
            'no province' => [array_diff_key($good, ['province' => 1]), [], 'province'],
            'short address' => [[...$good, 'address_line' => 'کوتاه'], [], 'address_line'],
            'long note' => [[...$good, 'customer_note' => str_repeat('ن', 1001)], [], 'customer_note'],
            'phone not a string' => [[...$good, 'recipient_phone' => ['09123456789']], [], 'recipient_phone'],
        ];

        foreach ($cases as $name => [$body, $headers, $field]) {
            $this->app['cache']->store()->flush();
            $response = $this->postJson(self::URI, $body, [...$this->headers(), ...$headers]);
            $response->assertStatus(422)->assertJsonValidationErrors($field);
            $this->assertMatchesRegularExpression('/\p{Arabic}/u', $response->json('errors')[$field][0], "{$name}: Persian message");
        }

        $this->assertSame(0, Order::query()->count());
        $this->assertSame(10, $variant->fresh()->stock_quantity);
    }

    public function test_checkout_is_limited_to_ten_per_minute_per_user(): void
    {
        $this->assertSame(10, config('catalog.order_rate_limit_per_minute'));
        config(['catalog.order_rate_limit_per_minute' => 2]);
        $variant = $this->tireVariant(['price' => 1000, 'stock_quantity' => 0]);

        foreach (['10.0.0.1', '10.0.0.2'] as $ip) {
            $this->withServerVariables(['REMOTE_ADDR' => $ip])
                ->postJson(self::URI, $this->body([[$variant->id, 1]], 1000), $this->headers())
                ->assertStatus(409);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.3'])
            ->postJson(self::URI, $this->body([[$variant->id, 1]], 1000), $this->headers())
            ->assertStatus(429)
            ->assertHeader('Retry-After');

        $this->actingAs(User::factory()->create(), 'sanctum');
        $this->postJson(self::URI, $this->body([[$variant->id, 1]], 1000), $this->headers())->assertStatus(409);
    }

    private function assertNothingWritten(ProductVariant $variant, int $stock): void
    {
        $this->assertSame(0, Order::query()->count());
        $this->assertSame(0, OrderItem::query()->count());
        $this->assertSame($stock, $variant->fresh()->stock_quantity);
        $this->assertSame(0, $variant->product->fresh()->sales_count);
    }

    /**
     * @param  list<array{0: int, 1: int}>  $lines
     * @param  array<string, mixed>  $address
     */
    private function placeOrder(array $lines, int $expectedTotal, ?string $key = null, array $address = []): TestResponse
    {
        $this->app['cache']->store()->flush(); // keep the per-minute limiter out of the way

        return $this->postJson(self::URI, [...$this->body($lines, $expectedTotal), ...$address], $this->headers($key));
    }

    /**
     * @param  list<array{0: int, 1: int}>  $lines
     * @return array<string, mixed>
     */
    private function body(array $lines, int $expectedTotal): array
    {
        return [
            'items' => array_map(fn (array $line) => ['variant_id' => $line[0], 'quantity' => $line[1]], $lines),
            'expected_total' => $expectedTotal,
            'payment_method' => 'online',
            'shipping_method' => 'tipax', // adds nothing, so the totals here are the items'
            'recipient_name' => 'سارا محمدی',
            'recipient_phone' => '09123456789',
            'province' => 'تهران',
            'city' => 'تهران',
            'postal_code' => '1234567890',
            'address_line' => 'خیابان آزادی، کوچهٔ دوم، پلاک ۱۲',
            'customer_note' => null,
        ];
    }

    /**
     * @return array<string, string>
     */
    private function headers(?string $key = null): array
    {
        $this->actingAs($this->app['auth']->guard('sanctum')->user() ?? $this->user, 'sanctum');

        return ['Idempotency-Key' => $key ?? (string) Str::uuid()];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function tireVariant(array $attributes = []): ProductVariant
    {
        $variant = Product::factory()->tire()->create()->variants()->sole();
        $variant->update($attributes);

        return $variant->fresh();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function oilVariant(array $attributes = []): ProductVariant
    {
        $variant = Product::factory()->oil()->create()->variants()->sole();
        $variant->update($attributes);

        return $variant->fresh();
    }
}
