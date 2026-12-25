<?php

namespace Tests\Feature\Orders;

use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Models\Order;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Orders\OrderStatusChanger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

class MyOrdersTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_list_shows_only_my_orders_newest_first(): void
    {
        $me = User::factory()->create();
        $old = Order::factory()->for($me)->paid()->withLines([[ProductVariant::factory()->create(), 1]])->create(['placed_at' => now()->subDays(3)]);
        $new = Order::factory()->for($me)->withLines([[ProductVariant::factory()->create(), 1], [ProductVariant::factory()->create(), 2]])->create(['placed_at' => now()->subDay()]);
        Order::factory()->create(); // someone else's
        (new OrderStatusChanger)->change($old, OrderStatus::Processing);

        $this->actingAs($me, 'sanctum')
            ->getJson('/api/v1/orders')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.order_number', $new->order_number)
            ->assertJsonPath('data.0.items_count', 2)
            ->assertJsonPath('data.1.order_number', $old->order_number)
            ->assertJsonPath('data.1.status', 'processing')
            ->assertJsonPath('data.1.status_label', 'در حال آماده‌سازی')
            ->assertJsonPath('meta.total', 2)
            ->assertExactJsonStructure([
                'data' => ['*' => ['order_number', 'status', 'status_label', 'payment_method', 'payment_method_label', 'grand_total', 'items_count', 'placed_at', 'can_pay', 'payment_expires_at', 'payment_seconds_left', 'paid_at']],
                'links' => ['first', 'last', 'prev', 'next'],
                'meta' => ['current_page', 'from', 'last_page', 'links' => ['*' => ['url', 'label', 'page', 'active']], 'path', 'per_page', 'to', 'total'],
            ]);
    }

    public function test_the_list_is_paginated_by_ten(): void
    {
        $me = User::factory()->create();
        Order::factory()->for($me)->count(12)->create();

        $this->actingAs($me, 'sanctum');
        $this->getJson('/api/v1/orders')->assertJsonCount(10, 'data')->assertJsonPath('meta.per_page', 10);
        $this->getJson('/api/v1/orders?page=2')->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/orders?per_page=50')->assertStatus(422);
        $this->getJson('/api/v1/orders?page=0')->assertStatus(422);
    }

    public function test_i_can_open_my_order(): void
    {
        $me = User::factory()->create();
        $variant = ProductVariant::factory()->create(['price' => 300_000]);
        $order = Order::factory()->for($me)->withLines([[$variant, 2]], shipping: 40_000)->create(['customer_note' => 'زنگ بزنید']);

        $this->actingAs($me, 'sanctum')
            ->getJson('/api/v1/orders/'.$order->order_number)
            ->assertOk()
            ->assertJsonPath('data.order_number', $order->order_number)
            ->assertJsonPath('data.subtotal', 600_000)
            ->assertJsonPath('data.shipping_total', 40_000)
            ->assertJsonPath('data.grand_total', 640_000)
            ->assertJsonPath('data.customer_note', 'زنگ بزنید')
            ->assertJsonPath('data.recipient.city', $order->city)
            ->assertJsonPath('data.items.0.quantity', 2)
            ->assertJsonPath('data.items.0.line_total', 600_000);
    }

    public function test_another_users_order_is_a_404_even_for_staff(): void
    {
        $order = Order::factory()->create();

        foreach ([User::factory()->create(), User::factory()->create(['role' => UserRole::Staff]), User::factory()->create(['role' => UserRole::Admin])] as $user) {
            $this->actingAs($user, 'sanctum')->getJson('/api/v1/orders/'.$order->order_number)->assertNotFound();
        }

        $this->getJson('/api/v1/orders/BK-0000000000')->assertNotFound();
        $this->getJson('/api/v1/orders/'.$order->id)->assertNotFound();
    }

    public function test_guests_get_401(): void
    {
        $order = Order::factory()->create();

        $this->getJson('/api/v1/orders')->assertUnauthorized();
        $this->getJson('/api/v1/orders/'.$order->order_number)->assertUnauthorized();
    }

    public function test_the_policy(): void
    {
        $owner = User::factory()->create();
        $stranger = User::factory()->create();
        $staff = User::factory()->create(['role' => UserRole::Staff]);
        $order = Order::factory()->for($owner)->create();

        $this->assertTrue(Gate::forUser($owner)->allows('view', $order));
        $this->assertFalse(Gate::forUser($stranger)->allows('view', $order));
        $this->assertTrue(Gate::forUser($staff)->allows('view', $order), 'for the panel (7-6)');
        $this->assertFalse(Gate::forUser($owner)->allows('viewAny', Order::class));
        $this->assertTrue(Gate::forUser($staff)->allows('viewAny', Order::class));
        $this->assertTrue(Gate::forUser($stranger)->allows('create', Order::class));

        foreach (['update', 'delete', 'restore', 'forceDelete'] as $ability) {
            $this->assertFalse(Gate::forUser($staff)->allows($ability, $order), $ability);
            $this->assertFalse(Gate::forUser($owner)->allows($ability, $order), $ability);
        }
    }
}
