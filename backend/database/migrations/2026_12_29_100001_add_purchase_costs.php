<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What the shop paid for a variant (toman), and its snapshot on each order line. Null means
 * "not known", never free: orders placed before this and variants without a cost stay null, so
 * they are left out of the profit instead of counting as pure profit.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('product_variants', function (Blueprint $table) {
            $table->unsignedBigInteger('cost_price')->nullable()->after('compare_at_price');
        });
        Schema::table('order_items', function (Blueprint $table) {
            $table->unsignedBigInteger('unit_cost')->nullable()->after('unit_price');
        });

        DB::statement('ALTER TABLE product_variants ADD CONSTRAINT product_variants_cost_price_check CHECK (cost_price IS NULL OR cost_price > 0)');
        DB::statement('ALTER TABLE order_items ADD CONSTRAINT order_items_unit_cost_check CHECK (unit_cost IS NULL OR unit_cost > 0)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('ALTER TABLE order_items DROP CONSTRAINT order_items_unit_cost_check');
        DB::statement('ALTER TABLE product_variants DROP CONSTRAINT product_variants_cost_price_check');

        Schema::table('order_items', fn (Blueprint $table) => $table->dropColumn('unit_cost'));
        Schema::table('product_variants', fn (Blueprint $table) => $table->dropColumn('cost_price'));
    }
};
