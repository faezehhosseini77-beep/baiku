<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * - tire_specs.production_date: as the shop writes it («۱۴۰۴/۰۵», "25/2024"); null = not given.
 *   The same tire with another date is another variant, with its own price and stock.
 * - tire_specs.position is no longer used anywhere. The column stays, nullable, so the values
 *   already entered are not lost.
 * - The oil's engine type and base are optional now (an oil without a volume has no
 *   oil_variant_specs row at all).
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('tire_specs', function (Blueprint $table) {
            $table->string('production_date', 30)->nullable()->after('tube_type');
            $table->string('position', 10)->nullable()->change();
        });
        Schema::table('oil_specs', function (Blueprint $table) {
            $table->string('engine_type', 5)->nullable()->change();
            $table->string('base_type', 20)->nullable()->change();
        });
    }

    /**
     * Reverse the migrations. The old columns had to have a value, so empty ones get a default.
     */
    public function down(): void
    {
        DB::table('tire_specs')->whereNull('position')->update(['position' => 'rear']);
        DB::table('oil_specs')->whereNull('engine_type')->update(['engine_type' => '4T']);
        DB::table('oil_specs')->whereNull('base_type')->update(['base_type' => 'mineral']);

        Schema::table('oil_specs', function (Blueprint $table) {
            $table->string('engine_type', 5)->nullable(false)->change();
            $table->string('base_type', 20)->nullable(false)->change();
        });
        Schema::table('tire_specs', function (Blueprint $table) {
            $table->string('position', 10)->nullable(false)->change();
            $table->dropColumn('production_date');
        });
    }
};
