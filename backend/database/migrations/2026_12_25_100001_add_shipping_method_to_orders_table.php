<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The shipping method the customer chose, as a snapshot: its code, its name and whether the
 * customer pays the carrier on delivery. Orders placed before this have no method (null) and
 * keep their shipping_total; nothing is guessed for them.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('shipping_method', 30)->nullable()->after('payment_method');
            $table->string('shipping_label', 60)->nullable()->after('shipping_method');
            $table->boolean('shipping_collect')->default(false)->after('shipping_label');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['shipping_method', 'shipping_label', 'shipping_collect']);
        });
    }
};
