<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lets a failed SMS be sent again.
 *
 * When the SMS account runs out of credit every message is rejected and lost —
 * ticket confirmations included — and topping up does nothing for the ones
 * already dropped. These two columns make a failure re-sendable exactly once.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('message_logs', function (Blueprint $table) {
            // Set on the failed row once it has been sent again, so no amount
            // of button-pressing can send the same message twice.
            $table->timestamp('resent_at')->nullable()->after('error');
            // Set on the new row, pointing back at the failure it replaces.
            $table->unsignedBigInteger('retry_of_id')->nullable()->after('resent_at');

            // The resend sweep scans on exactly this.
            $table->index(['channel', 'status', 'created_at'], 'message_logs_resend_index');
            $table->index('retry_of_id');
        });
    }

    public function down(): void
    {
        Schema::table('message_logs', function (Blueprint $table) {
            $table->dropIndex('message_logs_resend_index');
            $table->dropIndex(['retry_of_id']);
            $table->dropColumn(['resent_at', 'retry_of_id']);
        });
    }
};
