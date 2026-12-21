<?php

use App\Models\WalletEntry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Records what each platform fee was struck on.
 *
 * A fee row used to carry only its amount, and the rate lived in the tenant's
 * `platform_fee_percent` — a column that changes. Once it changes, nothing in
 * the ledger can say whether an old fee was charged correctly, and the first
 * organiser to query their statement wins the argument by default.
 *
 * `fee_base` is the gross the fee was taken on and `fee_percent` the rate, so
 * every fee row proves its own arithmetic for ever after.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wallet_entries', function (Blueprint $table) {
            $table->decimal('fee_percent', 5, 2)->nullable()->after('amount')
                ->comment('Rate this fee was struck at, frozen at the time of charge');
            $table->decimal('fee_base', 12, 2)->nullable()->after('fee_percent')
                ->comment('Gross the fee was charged on');
        });

        // Backfill from the orders the existing fees point at. The rate is
        // derived from the two figures rather than read from the tenant, so a
        // rate changed since the charge cannot rewrite history.
        DB::table('wallet_entries')
            ->join('orders', 'orders.id', '=', 'wallet_entries.order_id')
            ->where('wallet_entries.type', WalletEntry::PLATFORM_FEE)
            ->whereNull('wallet_entries.fee_base')
            ->where('orders.total', '>', 0)
            ->select('wallet_entries.id', 'wallet_entries.amount', 'orders.total')
            // By id, not by offset: the writes below remove rows from this very
            // result set, and a paged scan would step straight over them.
            ->chunkById(500, function ($rows) {
                foreach ($rows as $row) {
                    $base = round((float) $row->total, 2);

                    DB::table('wallet_entries')->where('id', $row->id)->update([
                        'fee_base' => $base,
                        'fee_percent' => round(abs((float) $row->amount) / $base * 100, 2),
                    ]);
                }
            }, 'wallet_entries.id', 'id');
    }

    public function down(): void
    {
        Schema::table('wallet_entries', fn (Blueprint $table) => $table->dropColumn(['fee_percent', 'fee_base']));
    }
};
