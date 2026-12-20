<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lets a buyer try again after a failed M-Pesa prompt instead of losing the
 * order. Before this, any failure was terminal: the buyer had to re-pick
 * tickets and retype their details, and roughly a quarter of them never did.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            // How many prompts have been sent for this order, successful or not.
            $table->unsignedTinyInteger('payment_attempts')->default(0)->after('provider_reference');
            // The provider's own words for the last failure, kept so support and
            // the buyer see the same reason.
            $table->string('last_failure_reason', 500)->nullable()->after('payment_attempts');
            $table->timestamp('last_failed_at')->nullable()->after('last_failure_reason');
            // Set when the one recovery SMS goes out, so it only ever goes once.
            $table->timestamp('recovery_sent_at')->nullable()->after('last_failed_at');
            // An order the buyer rebuilt after their hold expired points back at
            // the one it replaced, so a support trail survives the new reference.
            $table->foreignId('replaces_order_id')->nullable()->after('recovery_sent_at');

            // The expiry sweep and the recovery sweep both scan on these.
            $table->index(['status', 'expires_at'], 'orders_status_expires_index');
            $table->index(['status', 'last_failed_at'], 'orders_status_failed_index');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex('orders_status_expires_index');
            $table->dropIndex('orders_status_failed_index');
            $table->dropColumn([
                'payment_attempts',
                'last_failure_reason',
                'last_failed_at',
                'recovery_sent_at',
                'replaces_order_id',
            ]);
        });
    }
};
