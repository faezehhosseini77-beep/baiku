<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 9-4: customers log in with their mobile number and an SMS code.
 *
 * - users.phone: unique, the customer's login (normalized 09xxxxxxxxx). Staff keep it null.
 * - users.email and users.password: nullable; customers have neither, the panel still
 *   requires both for admin and staff (baiku:create-admin).
 * - otp_codes: one row per code sent; only a keyed hash of the code is stored.
 *
 * Nothing wrote users.phone before this stage, so the unique index cannot meet duplicates;
 * if it does, the migration stops with a clear message instead of changing data.
 */
return new class extends Migration
{
    public function up(): void
    {
        $duplicates = DB::table('users')->whereNotNull('phone')
            ->select('phone')->groupBy('phone')->havingRaw('count(*) > 1')->count();

        if ($duplicates > 0) {
            throw new RuntimeException("users.phone has {$duplicates} duplicated number(s); clear them before making phone unique.");
        }

        Schema::table('users', function (Blueprint $table) {
            $table->string('phone', 20)->nullable()->unique()->change();
            $table->string('email')->nullable()->change();
            $table->string('password')->nullable()->change();
        });

        Schema::create('otp_codes', function (Blueprint $table) {
            $table->id();
            $table->string('phone', 20);
            $table->char('code_hash', 64); // HMAC-SHA256 with APP_KEY, hex
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('expires_at');
            $table->timestamp('consumed_at')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamps();

            $table->index(['phone', 'created_at']);
            $table->index('created_at');
        });
    }

    /**
     * Fails while a user has no email or password (customers created by phone): they
     * cannot be expressed in the old schema, and deleting them is not a rollback's job.
     */
    public function down(): void
    {
        Schema::dropIfExists('otp_codes');

        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['phone']);
            $table->string('email')->nullable(false)->change();
            $table->string('password')->nullable(false)->change();
        });
    }
};
