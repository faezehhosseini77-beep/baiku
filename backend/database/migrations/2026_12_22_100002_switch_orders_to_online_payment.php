<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 10: online payment only. Every order now starts as awaiting_payment with its stock
 * reserved until payment_expires_at; paid_at is set when a payment is verified.
 *
 * There is no payment on delivery any more, so this stops (and changes nothing) while any
 * cash_on_delivery order exists: those must be settled by hand first, never converted silently.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $cashOnDelivery = DB::table('orders')->where('payment_method', 'cash_on_delivery')->count();
        if ($cashOnDelivery > 0) {
            throw new RuntimeException(
                "Stopped: {$cashOnDelivery} order(s) still use cash_on_delivery, which stage 10 removes. "
                .'Nothing was changed. Settle or archive those orders by hand, then run the migration again. '
                ."(متوقف شد: {$cashOnDelivery} سفارش با «پرداخت در محل» هنوز وجود دارد؛ هیچ تغییری داده نشد.)"
            );
        }

        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('payment_expires_at')->nullable()->after('placed_at');
            $table->timestamp('paid_at')->nullable()->after('payment_expires_at');

            // The expiry task looks for unpaid orders whose hold has run out.
            $table->index(['status', 'payment_expires_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $online = DB::table('orders')->where('payment_method', 'online')->count();
        if ($online > 0) {
            throw new RuntimeException(
                "Stopped: {$online} order(s) were paid or placed online; the code before stage 10 cannot read them. Nothing was changed."
            );
        }

        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['status', 'payment_expires_at']);
            $table->dropColumn(['payment_expires_at', 'paid_at']);
        });
    }
};
