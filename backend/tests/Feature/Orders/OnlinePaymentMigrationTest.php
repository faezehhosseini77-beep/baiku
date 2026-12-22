<?php

namespace Tests\Feature\Orders;

use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * Stage 10 decision 6: the migration that removes payment on delivery stops, and changes
 * nothing, while an old cash_on_delivery order exists. Only its guards are run here: the
 * columns already exist in the test database, and a guard that passed would go on to DDL.
 */
class OnlinePaymentMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_12_22_100002_switch_orders_to_online_payment.php';

    public function test_up_stops_with_a_clear_message_while_a_cash_on_delivery_order_exists(): void
    {
        $order = Order::factory()->create();
        DB::table('orders')->where('id', $order->id)->update(['payment_method' => 'cash_on_delivery']);
        Order::factory()->create();

        try {
            $this->migration()->up();
            $this->fail('the migration should stop');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('1 order(s) still use cash_on_delivery', $e->getMessage());
            $this->assertStringContainsString('Nothing was changed', $e->getMessage());
            $this->assertStringContainsString('پرداخت در محل', $e->getMessage());
        }

        $this->assertSame('cash_on_delivery', DB::table('orders')->where('id', $order->id)->value('payment_method'), 'the old order is left as it was');
        $this->assertTrue(Schema::hasColumns('orders', ['payment_expires_at', 'paid_at']));
    }

    public function test_down_stops_while_online_orders_exist(): void
    {
        Order::factory()->count(2)->create();

        try {
            $this->migration()->down();
            $this->fail('the rollback should stop');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('2 order(s)', $e->getMessage());
        }

        $this->assertTrue(Schema::hasColumns('orders', ['payment_expires_at', 'paid_at']), 'nothing was dropped');
    }

    private function migration(): object
    {
        return require base_path(self::MIGRATION);
    }
}
