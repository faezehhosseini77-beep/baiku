<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 7 (architecture B-4-4): an order is a snapshot. Amounts are in toman and always
 * computed by the server; the address is copied into the order (no addresses table in the demo).
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            // Random and unguessable (Order::newOrderNumber), shown to the customer and used in URLs.
            $table->string('order_number', 20)->unique();
            // The order outlives its user: deleting the user keeps the snapshot.
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnUpdate()->nullOnDelete();
            // PHP enums in text columns, never MySQL ENUM (B-4-1).
            $table->string('status', 20);
            $table->string('payment_method', 30);

            $table->unsignedBigInteger('subtotal');
            $table->unsignedBigInteger('shipping_total')->default(0);
            $table->unsignedBigInteger('discount_total')->default(0);
            $table->unsignedBigInteger('grand_total');

            $table->string('recipient_name', 100);
            $table->string('recipient_phone', 20);
            $table->string('province', 60);
            $table->string('city', 60);
            $table->string('postal_code', 10);
            $table->string('address_line', 500);
            $table->string('customer_note', 1000)->nullable();

            $table->string('idempotency_key', 64);
            $table->timestamp('placed_at');
            $table->timestamps();

            // The same key from the same user returns the first order (B-6-3).
            $table->unique(['user_id', 'idempotency_key']);
            $table->index(['user_id', 'placed_at']);
            $table->index(['status', 'placed_at']);
            $table->index('placed_at');
            $table->index('recipient_phone');
        });

        DB::statement('ALTER TABLE orders ADD CONSTRAINT orders_grand_total_check CHECK (grand_total + discount_total = subtotal + shipping_total)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('orders');
    }
};
