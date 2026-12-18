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
        Schema::create('oil_specs', function (Blueprint $table) {
            $table->unsignedBigInteger('product_id')->primary();
            $table->string('engine_type', 5);
            // NULL for 2T oils in the current data.
            $table->string('viscosity', 20)->nullable();
            $table->string('api_grade', 10)->nullable();
            $table->string('jaso_grade', 10)->nullable();
            $table->string('base_type', 20);

            $table->foreign('product_id')
                ->references('id')
                ->on('products')
                ->restrictOnUpdate()
                ->cascadeOnDelete();

            $table->index('viscosity');
            $table->index('engine_type');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('oil_specs');
    }
};
