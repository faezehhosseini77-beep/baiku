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
        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->string('kind', 20);
            $table->string('slug')->unique();
            $table->string('name');
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['id', 'kind'], 'categories_id_kind_unique');
            $table->index(['kind', 'is_active']);

            // A child always has the same kind as its parent. MySQL does not
            // check a foreign key when one of its columns is NULL, so root
            // categories (parent_id NULL) may have any kind.
            $table->foreign(['parent_id', 'kind'], 'categories_parent_kind_foreign')
                ->references(['id', 'kind'])
                ->on('categories')
                ->restrictOnUpdate()
                ->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('categories');
    }
};
