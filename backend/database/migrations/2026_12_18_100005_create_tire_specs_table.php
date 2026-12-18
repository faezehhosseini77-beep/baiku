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
        Schema::create('tire_specs', function (Blueprint $table) {
            $table->unsignedBigInteger('variant_id')->primary();
            $table->string('size', 20);
            // Millimetres for metric sizes (e.g. 90), inches for inch sizes (e.g. 2.75).
            $table->decimal('width', 5, 2);
            // NULL for inch sizes such as 2.75-17.
            $table->unsignedTinyInteger('aspect_ratio')->nullable();
            $table->unsignedTinyInteger('rim_diameter');
            $table->string('position', 10);
            $table->string('tube_type', 10);
            $table->string('load_index', 5)->nullable();
            $table->string('speed_rating', 3)->nullable();

            $table->foreign('variant_id')
                ->references('id')
                ->on('product_variants')
                ->restrictOnUpdate()
                ->cascadeOnDelete();

            $table->index(['width', 'aspect_ratio', 'rim_diameter']);
            $table->index('rim_diameter');
            $table->index('size');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tire_specs');
    }
};
