<?php

namespace Tests\Feature\Orders;

use App\Models\Order;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The order constraints MySQL itself enforces (B-4-4, B-4-5). Rows that should fail are
 * written with the query builder so the database, not the models, is what is tested.
 */
class OrderSchemaTest extends TestCase
{
    use RefreshDatabase;

    private const CHECK_VIOLATION = 3819;

    private const DUPLICATE_ENTRY = 1062;

    private const ROW_IS_REFERENCED = 1451;

    private const OUT_OF_RANGE = 1264;

    private const NOT_NULL = 1048;

    public function test_order_tables_and_columns_exist(): void
    {
        $this->assertTrue(Schema::hasColumns('orders', [
            'id', 'order_number', 'user_id', 'status', 'payment_method',
            'shipping_method', 'shipping_label', 'shipping_collect',
            'subtotal', 'shipping_total', 'discount_total', 'grand_total',
            'recipient_name', 'recipient_phone', 'province', 'city', 'postal_code', 'address_line', 'customer_note',
            'idempotency_key', 'placed_at', 'payment_expires_at', 'paid_at', 'created_at', 'updated_at',
        ]));
        $this->assertTrue(Schema::hasColumns('payments', [
            'id', 'order_id', 'token', 'status', 'driver', 'amount', 'authority', 'ref_id', 'card_pan', 'failure_reason', 'verified_at', 'created_at', 'updated_at',
        ]));
        $this->assertTrue(Schema::hasColumns('order_items', [
            'id', 'order_id', 'variant_id', 'product_name', 'variant_label', 'sku', 'specs_snapshot', 'unit_price', 'unit_cost', 'quantity', 'line_total',
        ]));
        $this->assertTrue(Schema::hasColumns('settings', ['id', 'key', 'value']));
        $this->assertFalse(Schema::hasColumn('orders', 'deleted_at'));
    }

    public function test_status_and_payment_method_are_text_columns_not_mysql_enums(): void
    {
        foreach (['status', 'payment_method'] as $column) {
            $this->assertSame('varchar', Schema::getColumnType('orders', $column), $column);
        }
        $this->assertSame('varchar', Schema::getColumnType('payments', 'status'));
    }

    public function test_order_numbers_are_unique(): void
    {
        $order = Order::factory()->create();

        $this->assertQueryFails(self::DUPLICATE_ENTRY, fn () => DB::table('orders')->insert(
            [...$this->orderRow(), 'order_number' => $order->order_number],
        ));
    }

    public function test_an_idempotency_key_is_unique_per_user_only(): void
    {
        $user = User::factory()->create();
        Order::factory()->for($user)->create(['idempotency_key' => 'same-key']);

        // Another user may send the same key.
        Order::factory()->create(['idempotency_key' => 'same-key']);

        $this->assertQueryFails(self::DUPLICATE_ENTRY, fn () => DB::table('orders')->insert(
            [...$this->orderRow(), 'user_id' => $user->id, 'idempotency_key' => 'same-key'],
        ));
    }

    public function test_totals_must_add_up(): void
    {
        DB::table('orders')->insert([...$this->orderRow(), 'subtotal' => 900, 'shipping_total' => 100, 'discount_total' => 50, 'grand_total' => 950]);

        $this->assertQueryFails(self::CHECK_VIOLATION, fn () => DB::table('orders')->insert(
            [...$this->orderRow(), 'subtotal' => 900, 'shipping_total' => 100, 'grand_total' => 999],
        ));
    }

    public function test_amounts_cannot_be_negative(): void
    {
        $this->assertQueryFails(self::OUT_OF_RANGE, fn () => DB::table('orders')->insert(
            [...$this->orderRow(), 'subtotal' => -100, 'grand_total' => -100],
        ));
    }

    public function test_a_line_needs_a_positive_quantity_and_a_matching_total(): void
    {
        $order = Order::factory()->create();
        $variant = ProductVariant::factory()->create();

        $this->assertQueryFails(self::CHECK_VIOLATION, fn () => DB::table('order_items')->insert(
            $this->itemRow($order, $variant, ['quantity' => 0, 'line_total' => 0]),
        ));
        $this->assertQueryFails(self::CHECK_VIOLATION, fn () => DB::table('order_items')->insert(
            $this->itemRow($order, $variant, ['unit_price' => 1000, 'quantity' => 2, 'line_total' => 1500]),
        ));

        DB::table('order_items')->insert($this->itemRow($order, $variant, ['unit_price' => 1000, 'quantity' => 2, 'line_total' => 2000]));

        // One line per variant.
        $this->assertQueryFails(self::DUPLICATE_ENTRY, fn () => DB::table('order_items')->insert($this->itemRow($order, $variant)));
    }

    public function test_an_ordered_variant_and_its_product_cannot_be_deleted(): void
    {
        $variant = ProductVariant::factory()->create();
        Order::factory()->withLines([[$variant, 1]])->create();

        $this->assertQueryFails(self::ROW_IS_REFERENCED, fn () => DB::table('product_variants')->where('id', $variant->id)->delete());
        // The product's variants cascade, and the order line stops that cascade.
        $this->assertQueryFails(self::ROW_IS_REFERENCED, fn () => DB::table('products')->where('id', $variant->product_id)->delete());

        // A variant that was never ordered can still be deleted.
        $unordered = ProductVariant::factory()->create();
        $this->assertSame(1, DB::table('product_variants')->where('id', $unordered->id)->delete());
    }

    public function test_an_order_with_lines_cannot_be_deleted(): void
    {
        $order = Order::factory()->withLines([[ProductVariant::factory()->create(), 1]])->create();

        $this->assertQueryFails(self::ROW_IS_REFERENCED, fn () => DB::table('orders')->where('id', $order->id)->delete());
    }

    public function test_deleting_a_user_keeps_their_orders(): void
    {
        $order = Order::factory()->withLines([[ProductVariant::factory()->create(), 2]])->create();

        $order->user->delete();

        $order->refresh();
        $this->assertNull($order->user_id);
        $this->assertCount(1, $order->items);
    }

    public function test_a_gateway_authority_is_one_attempt_per_driver(): void
    {
        $order = Order::factory()->create();
        DB::table('payments')->insert($this->paymentRow($order, ['authority' => 'A1']));

        $this->assertQueryFails(self::DUPLICATE_ENTRY, fn () => DB::table('payments')->insert($this->paymentRow($order, ['authority' => 'A1'])));

        // Another driver may use the same id, and attempts not started yet have none.
        DB::table('payments')->insert($this->paymentRow($order, ['authority' => 'A1', 'driver' => 'sandbox']));
        DB::table('payments')->insert($this->paymentRow($order, ['authority' => null]));
        DB::table('payments')->insert($this->paymentRow($order, ['authority' => null]));
        $this->assertSame(4, DB::table('payments')->count());
    }

    public function test_a_payment_amount_must_be_positive(): void
    {
        $order = Order::factory()->create();

        $this->assertQueryFails(self::CHECK_VIOLATION, fn () => DB::table('payments')->insert($this->paymentRow($order, ['amount' => 0])));
        $this->assertQueryFails(self::OUT_OF_RANGE, fn () => DB::table('payments')->insert($this->paymentRow($order, ['amount' => -1000])));
    }

    public function test_an_order_has_at_most_one_successful_payment(): void
    {
        $order = Order::factory()->create();
        $other = Order::factory()->create();
        DB::table('payments')->insert($this->paymentRow($order, ['status' => 'failed']));
        DB::table('payments')->insert($this->paymentRow($order, ['status' => 'failed']));
        DB::table('payments')->insert($this->paymentRow($order, ['status' => 'succeeded']));
        DB::table('payments')->insert($this->paymentRow($other, ['status' => 'succeeded']));

        $this->assertQueryFails(self::DUPLICATE_ENTRY, fn () => DB::table('payments')->insert($this->paymentRow($order, ['status' => 'succeeded'])));

        // Nor can a second attempt be turned into a success afterwards.
        $failed = DB::table('payments')->where('order_id', $order->id)->where('status', 'failed')->value('id');
        $this->assertQueryFails(self::DUPLICATE_ENTRY, fn () => DB::table('payments')->where('id', $failed)->update(['status' => 'succeeded']));
    }

    public function test_a_payment_token_is_required_and_unique(): void
    {
        $order = Order::factory()->create();
        DB::table('payments')->insert($this->paymentRow($order, ['token' => str_repeat('k', 40)]));

        $this->assertQueryFails(self::DUPLICATE_ENTRY, fn () => DB::table('payments')->insert($this->paymentRow($order, ['token' => str_repeat('k', 40)])));
        $this->assertQueryFails(self::NOT_NULL, fn () => DB::table('payments')->insert($this->paymentRow($order, ['token' => null])));
    }

    public function test_an_order_with_payments_cannot_be_deleted(): void
    {
        $order = Order::factory()->create();
        DB::table('payments')->insert($this->paymentRow($order));

        $this->assertQueryFails(self::ROW_IS_REFERENCED, fn () => DB::table('orders')->where('id', $order->id)->delete());
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function paymentRow(Order $order, array $overrides = []): array
    {
        static $n = 0;
        $n++;

        return [
            'order_id' => $order->id,
            'status' => 'pending',
            'driver' => 'fake',
            'amount' => 1000,
            'authority' => 'AUTH-'.$n,
            'token' => str_pad((string) $n, 40, 't'),
            'created_at' => now(),
            'updated_at' => now(),
            ...$overrides,
        ];
    }

    public function test_setting_keys_are_unique(): void
    {
        DB::table('settings')->insert(['key' => 'shipping_fee', 'value' => '0']);

        $this->assertQueryFails(self::DUPLICATE_ENTRY, fn () => DB::table('settings')->insert(['key' => 'shipping_fee', 'value' => '1']));
    }

    /**
     * @return array<string, mixed>
     */
    private function orderRow(): array
    {
        static $n = 0;
        $n++;

        return [
            'order_number' => 'BK-ROW'.str_pad((string) $n, 6, '0', STR_PAD_LEFT),
            'user_id' => null,
            'status' => 'awaiting_payment',
            'payment_method' => 'online',
            'subtotal' => 1000,
            'shipping_total' => 0,
            'discount_total' => 0,
            'grand_total' => 1000,
            'recipient_name' => 'گیرنده',
            'recipient_phone' => '09120000000',
            'province' => 'تهران',
            'city' => 'تهران',
            'postal_code' => '1234567890',
            'address_line' => 'نشانی',
            'idempotency_key' => 'key-'.$n,
            'placed_at' => now(),
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function itemRow(Order $order, ProductVariant $variant, array $overrides = []): array
    {
        return [
            'order_id' => $order->id,
            'variant_id' => $variant->id,
            'product_name' => 'محصول',
            'sku' => $variant->sku,
            'unit_price' => 1000,
            'quantity' => 1,
            'line_total' => 1000,
            ...$overrides,
        ];
    }

    private function assertQueryFails(int $mysqlCode, callable $callback): void
    {
        try {
            $callback();
        } catch (QueryException $e) {
            $this->assertSame($mysqlCode, $e->errorInfo[1] ?? null, $e->getMessage());

            return;
        }

        $this->fail("Expected MySQL error {$mysqlCode}, but the query succeeded.");
    }
}
