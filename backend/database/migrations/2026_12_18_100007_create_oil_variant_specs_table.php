<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('oil_variant_specs', function (Blueprint $table) {
            $table->unsignedBigInteger('variant_id')->primary();
            // Volume in millilitres, e.g. 1000, 1300, 4000.
            $table->unsignedInteger('volume_ml');

            $table->foreign('variant_id')
                ->references('id')
                ->on('product_variants')
                ->restrictOnUpdate()
                ->cascadeOnDelete();

            $table->index('volume_ml');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('oil_variant_specs');
    }
};
