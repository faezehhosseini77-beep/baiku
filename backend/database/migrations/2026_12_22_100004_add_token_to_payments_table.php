<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Stage 10-3: the gateway sends the customer back to /payments/callback/{token}. The token is
 * random, so the callback address of one attempt cannot be guessed from another's (the id is
 * sequential).
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->string('token', 40)->nullable()->after('order_id');
        });

        DB::table('payments')->whereNull('token')->orderBy('id')->each(
            fn (object $row) => DB::table('payments')->where('id', $row->id)->update(['token' => Str::random(40)]),
        );

        Schema::table('payments', function (Blueprint $table) {
            $table->string('token', 40)->nullable(false)->change();
            $table->unique('token');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropUnique(['token']);
            $table->dropColumn('token');
        });
    }
};
