<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Models\Tenant;
use App\Models\WalletEntry;
use App\Support\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Charges the platform fee on cash door sales that were taken before the fee
 * applied to them.
 *
 * This moves money: it reduces what each organiser can withdraw. It therefore
 * reports and does nothing unless --apply is passed, and it is deliberately
 * not on a schedule. The unique index on (order_id, type) means an order that
 * already carries a fee is skipped, so running it twice is safe.
 */
class ChargeCashFees extends Command
{
    protected $signature = 'tikooh:charge-cash-fees
        {--apply : Write the fees. Without this the command only reports.}
        {--since= : Only orders paid on or after this date (YYYY-MM-DD).}
        {--tenant= : Only this tenant id.}';

    protected $description = 'Charge the platform fee on past cash door sales';

    public function handle(): int
    {
        if (! config('tikooh.fee_on_cash')) {
            $this->warn('tikooh.fee_on_cash is off, so cash carries no fee. Nothing to do.');

            return self::SUCCESS;
        }

        $orders = TenantContext::withoutScoping(fn () => Order::query()
            ->where('provider', 'cash')
            ->where('status', 'paid')
            ->where('total', '>', 0)
            ->when($this->option('since'), fn ($q, $d) => $q->where('paid_at', '>=', $d))
            ->when($this->option('tenant'), fn ($q, $t) => $q->where('tenant_id', (int) $t))
            ->whereNotExists(fn ($q) => $q->selectRaw(1)
                ->from('wallet_entries')
                ->whereColumn('wallet_entries.order_id', 'orders.id')
                ->where('wallet_entries.type', WalletEntry::PLATFORM_FEE))
            ->orderBy('id')
            ->get());

        if ($orders->isEmpty()) {
            $this->info('No uncharged cash sales found.');

            return self::SUCCESS;
        }

        $percents = Tenant::withoutGlobalScope('tenant')
            ->findMany($orders->pluck('tenant_id')->unique())
            ->mapWithKeys(fn ($t) => [$t->id => ['name' => $t->organization_name, 'percent' => $t->cashFeePercent()]]);

        $balances = $this->balances($orders->pluck('tenant_id')->unique()->all());

        $rows = [];
        $total = 0.0;
        $short = [];

        foreach ($orders->groupBy('tenant_id') as $tenantId => $group) {
            $meta = $percents[$tenantId] ?? ['name' => "tenant {$tenantId}", 'percent' => 0.0];
            $gross = round((float) $group->sum('total'), 2);
            $fee = round($gross * $meta['percent'] / 100, 2);
            $total += $fee;

            // What this does to the money they can actually withdraw. A
            // negative figure is a debt with no online balance behind it.
            $before = round((float) ($balances[$tenantId] ?? 0), 2);
            $after = round($before - $fee, 2);

            if ($after < 0) {
                $short[] = $meta['name'];
            }

            $rows[] = [
                $meta['name'], $group->count(), number_format($gross, 2), $meta['percent'].'%',
                number_format($fee, 2), number_format($before, 2), number_format($after, 2),
            ];
        }

        $this->table(['Organiser', 'Cash sales', 'Gross', 'Fee %', 'Fee due', 'Balance now', 'After'], $rows);
        $this->line('Total to charge: KES '.number_format($total, 2));

        if ($short) {
            $this->warn('Goes negative (owes more than it holds): '.implode(', ', $short));
        }

        if (! $this->option('apply')) {
            $this->warn('Dry run. Pass --apply to write these fees.');

            return self::SUCCESS;
        }

        $written = 0;

        TenantContext::withoutScoping(function () use ($orders, $percents, &$written) {
            foreach ($orders as $order) {
                $percent = $percents[$order->tenant_id]['percent'] ?? 0.0;
                $gross = round((float) $order->total, 2);
                $fee = round($gross * $percent / 100, 2);

                if ($fee <= 0) {
                    continue;
                }

                // The unique index makes the insert the guard: a fee added
                // between the report above and here is not duplicated.
                try {
                    WalletEntry::create([
                        'tenant_id' => $order->tenant_id,
                        'event_id' => $order->event_id,
                        'order_id' => $order->id,
                        'currency' => $order->currency,
                        'type' => WalletEntry::PLATFORM_FEE,
                        'amount' => -$fee,
                        'fee_percent' => $percent,
                        'fee_base' => $gross,
                        'description' => "Platform fee ({$percent}%) on cash sale {$order->reference} — KES ".number_format($gross, 2).' taken at the door',
                    ]);
                    $written++;
                } catch (UniqueConstraintViolationException) {
                    continue;
                }
            }
        });

        $this->info("Charged {$written} cash sales.");

        return self::SUCCESS;
    }

    /** Balances after the change, so the effect on withdrawals is visible. */
    protected function balances(array $tenantIds): array
    {
        return DB::table('wallet_entries')
            ->whereIn('tenant_id', $tenantIds)
            ->selectRaw('tenant_id, SUM(amount) as balance')
            ->groupBy('tenant_id')
            ->pluck('balance', 'tenant_id')
            ->all();
    }
}
