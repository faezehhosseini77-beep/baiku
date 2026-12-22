<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 10: one row per attempt to pay an order at the gateway. Amounts are in toman, like
 * the order; the driver converts to rial. Card numbers are stored only as the gateway masks them.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            // Orders are never deleted; a payment record must not be lost with one.
            $table->foreignId('order_id')->constrained()->restrictOnUpdate()->restrictOnDelete();
            // PHP enum in a text column, never MySQL ENUM (B-4-1).
            $table->string('status', 20);
            $table->string('driver', 30);
            $table->unsignedBigInteger('amount');
            $table->string('authority', 100)->nullable();
            $table->string('ref_id', 100)->nullable();
            $table->string('card_pan', 30)->nullable();
            $table->string('failure_reason', 100)->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();

            // The callback finds the attempt by the gateway's id; one id is one attempt.
            $table->unique(['driver', 'authority']);
            $table->index(['order_id', 'status']);
            // At most one successful payment per order, enforced by MySQL itself.
            $table->unsignedBigInteger('succeeded_order_id')->nullable()
                ->storedAs("IF(status = 'succeeded', order_id, NULL)")->unique();
        });

        DB::statement('ALTER TABLE payments ADD CONSTRAINT payments_amount_check CHECK (amount > 0)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};
