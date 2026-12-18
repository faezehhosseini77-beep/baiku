<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('product_variants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->restrictOnUpdate()->cascadeOnDelete();
            $table->string('sku', 64)->unique();
            $table->string('label')->nullable();
            // Price in toman. Always required; 0 is allowed only for drafts (inactive).
            $table->unsignedBigInteger('price');
            $table->unsignedBigInteger('compare_at_price')->nullable();
            $table->unsignedInteger('stock_quantity')->default(0);
            // New variants are drafts until explicitly activated.
            $table->boolean('is_active')->default(false);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['product_id', 'is_active', 'sort_order']);
            $table->index(['is_active', 'price']);
        });

        DB::statement('ALTER TABLE product_variants ADD CONSTRAINT product_variants_active_price_check CHECK (is_active = 0 OR price > 0)');
        DB::statement('ALTER TABLE product_variants ADD CONSTRAINT product_variants_compare_at_price_check CHECK (compare_at_price IS NULL OR compare_at_price > price)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('product_variants');
    }
};
