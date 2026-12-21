<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Models\Payout;
use App\Models\Tenant;
use App\Models\WalletEntry;
use App\Services\Notify\Telegram;
use App\Services\Payments\KopokopoGateway;
use App\Support\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Proves the ledger adds up, and says exactly where it does not.
 *
 * The balance is the sum of `wallet_entries`, so it can never disagree with
 * itself. What it *can* do is disagree with the orders and payouts it was
 * built from: a fee charged on the wrong figure, a sale credited for an order
 * that was later unpaid, a payout sent without the wallet being debited. Each
 * of those is silent, cheap to create, and expensive to find months later.
 *
 * This reads only. It never writes an adjustment — a mismatch is a decision
 * for a person, because the right fix depends on which side is wrong.
 *
 * Exits non-zero when anything is off, so the scheduler and CI both notice.
 */
class ReconcileWallets extends Command
{
    protected $signature = 'tikooh:reconcile
        {--tenant= : Only this tenant id.}
        {--alert : Post to the ops chat when something does not balance.}
        {--limit=5 : Examples to print per problem.}';

    protected $description = 'Check that every wallet entry matches the order or payout behind it';

    /** @var array<int, array{check: string, what: string, rows: array<int, string>, money: float}> */
    protected array $problems = [];

    /** @var array<int, string> */
    protected array $notices = [];

    public function handle(): int
    {
        $tenantId = $this->option('tenant') ? (int) $this->option('tenant') : null;

        TenantContext::withoutScoping(function () use ($tenantId) {
            $this->checkFeeArithmetic($tenantId);
            $this->checkCreditsAgainstOrders($tenantId);
            $this->checkMissingEntries($tenantId);
            $this->checkPayouts($tenantId);
            $this->checkBalances($tenantId);
            $this->checkRateDrift($tenantId);
        });

        foreach ($this->notices as $notice) {
            $this->line('  '.$notice);
        }

        if (! $this->problems) {
            $this->info('Ledger balances. Every entry matches the order or payout behind it.');

            return self::SUCCESS;
        }

        $limit = max(1, (int) $this->option('limit'));

        foreach ($this->problems as $problem) {
            $this->newLine();
            $this->error($problem['check'].' — '.count($problem['rows']).' row(s)'
                .($problem['money'] > 0 ? ', KES '.number_format($problem['money'], 2).' at stake' : ''));
            $this->line('  '.$problem['what']);

            foreach (array_slice($problem['rows'], 0, $limit) as $row) {
                $this->line('    '.$row);
            }

            if (count($problem['rows']) > $limit) {
                $this->line('    … and '.(count($problem['rows']) - $limit).' more');
            }
        }

        if ($this->option('alert')) {
            $this->postAlert();
        }

        return self::FAILURE;
    }

    /**
     * A fee must equal its own stated rate times its own stated base. This is
     * the check the `fee_percent`/`fee_base` columns exist for: it holds even
     * after the organiser's rate has changed, because it never consults the
     * rate the organiser is on now.
     */
    protected function checkFeeArithmetic(?int $tenantId): void
    {
        $wrong = [];
        $noBase = [];
        $money = 0.0;

        $this->fees($tenantId)
            ->whereNotNull('fee_base')
            ->whereNotNull('fee_percent')
            ->orderBy('id')
            ->chunk(1000, function (Collection $rows) use (&$wrong, &$money) {
                foreach ($rows as $row) {
                    $charged = round(abs((float) $row->amount), 2);
                    $expected = round((float) $row->fee_base * (float) $row->fee_percent / 100, 2);

                    if (abs($charged - $expected) >= 0.01) {
                        $money += abs($charged - $expected);
                        $wrong[] = "entry {$row->id}: charged ".number_format($charged, 2).', but '
                            .$this->pct($row->fee_percent).'% of '.number_format((float) $row->fee_base, 2)
                            .' is '.number_format($expected, 2);
                    }
                }
            });

        // A fee whose base was never recorded cannot be checked at all. Rows
        // from before the columns existed are backfilled by the migration, so
        // anything left here was written by something that skipped them.
        $this->fees($tenantId)
            ->where(fn ($q) => $q->whereNull('fee_base')->orWhereNull('fee_percent'))
            ->orderBy('id')
            ->chunk(1000, function (Collection $rows) use (&$noBase) {
                foreach ($rows as $row) {
                    $noBase[] = "entry {$row->id}: fee of ".number_format(abs((float) $row->amount), 2)
                        .' with no rate or base recorded';
                }
            });

        $this->flag(
            'Fee does not match its own rate',
            'The fee charged is not the recorded percentage of the recorded base. One of the three figures is wrong.',
            $wrong, $money
        );
        $this->flag(
            'Fee cannot be checked',
            'No rate or base was recorded, so nothing proves this fee was right.',
            $noBase
        );
    }

    /** Sale credits and fees must match the order they point at. */
    protected function checkCreditsAgainstOrders(?int $tenantId): void
    {
        $saleWrong = $feeBaseWrong = $onUnpaid = $cashCredited = [];
        $mSale = $mUnpaid = $mCash = 0.0;

        DB::table('wallet_entries')
            ->join('orders', 'orders.id', '=', 'wallet_entries.order_id')
            ->when($tenantId, fn ($q) => $q->where('wallet_entries.tenant_id', $tenantId))
            ->whereIn('wallet_entries.type', [WalletEntry::SALE, WalletEntry::PLATFORM_FEE])
            ->select(
                'wallet_entries.id', 'wallet_entries.type', 'wallet_entries.amount', 'wallet_entries.fee_base',
                'orders.reference', 'orders.total', 'orders.status', 'orders.provider'
            )
            ->orderBy('wallet_entries.id')
            ->chunk(1000, function (Collection $rows) use (
                &$saleWrong, &$feeBaseWrong, &$onUnpaid, &$cashCredited, &$mSale, &$mUnpaid, &$mCash
            ) {
                foreach ($rows as $row) {
                    $total = round((float) $row->total, 2);
                    $amount = round((float) $row->amount, 2);

                    if ($row->status !== 'paid') {
                        $mUnpaid += abs($amount);
                        $onUnpaid[] = "entry {$row->id}: {$row->type} on order {$row->reference}, which is {$row->status}";
                    }

                    if ($row->type === WalletEntry::SALE) {
                        if (abs($amount - $total) >= 0.01) {
                            $mSale += abs($amount - $total);
                            $saleWrong[] = "entry {$row->id}: credited ".number_format($amount, 2)
                                ." for order {$row->reference} worth ".number_format($total, 2);
                        }

                        // The cash is already in the organiser's hand. Crediting
                        // it too lets them withdraw the same money twice.
                        if ($row->provider === 'cash') {
                            $mCash += $amount;
                            $cashCredited[] = "entry {$row->id}: order {$row->reference} was cash at the door, yet credited "
                                .number_format($amount, 2);
                        }
                    }

                    if ($row->type === WalletEntry::PLATFORM_FEE && $row->fee_base !== null
                        && abs(round((float) $row->fee_base, 2) - $total) >= 0.01) {
                        $feeBaseWrong[] = "entry {$row->id}: fee taken on ".number_format((float) $row->fee_base, 2)
                            ." but order {$row->reference} is ".number_format($total, 2);
                    }
                }
            });

        $this->flag('Sale credited for the wrong amount', 'The credit does not equal the order total.', $saleWrong, $mSale);
        $this->flag(
            'Cash credited to the wallet',
            'Door cash was never held by Tikooh. Crediting it lets the organiser withdraw money they already have.',
            $cashCredited, $mCash
        );
        $this->flag('Fee charged on the wrong base', 'The fee was struck on a figure that is not the order total.', $feeBaseWrong);
        $this->flag(
            'Money credited for an order that was not paid',
            'The order was refunded, expired or cancelled after the wallet was credited.',
            $onUnpaid, $mUnpaid
        );
    }

    /**
     * Paid orders that should have reached the wallet and did not. Mirrors the
     * rules in WalletService::creditSale, so the two have to be changed
     * together — which is the point: a rule changed in one place and not the
     * other shows up here the next morning.
     */
    protected function checkMissingEntries(?int $tenantId): void
    {
        $missingSale = $missingFee = [];
        $mSale = $mFee = 0.0;
        $feeOnCash = (bool) config('tikooh.fee_on_cash');
        $direct = $percent = [];

        Order::query()
            ->where('status', 'paid')
            ->where('total', '>', 0)
            // A null provider is a plain online sale, which SQL would drop
            // from a <> comparison.
            ->where(fn ($q) => $q->whereNull('provider')->orWhere('provider', '!=', 'complimentary'))
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->select('orders.id', 'orders.reference', 'orders.tenant_id', 'orders.total', 'orders.provider')
            ->selectRaw('EXISTS (SELECT 1 FROM wallet_entries w WHERE w.order_id = orders.id AND w.type = ?) as has_sale', [WalletEntry::SALE])
            ->selectRaw('EXISTS (SELECT 1 FROM wallet_entries w WHERE w.order_id = orders.id AND w.type = ?) as has_fee', [WalletEntry::PLATFORM_FEE])
            ->orderBy('orders.id')
            ->chunk(1000, function (Collection $orders) use (
                &$missingSale, &$missingFee, &$mSale, &$mFee, &$direct, &$percent, $feeOnCash
            ) {
                foreach ($orders as $order) {
                    $cash = $order->provider === 'cash';
                    $total = round((float) $order->total, 2);

                    $direct[$order->tenant_id] ??= KopokopoGateway::collectsDirectly($order->tenant_id);

                    if (! $cash && $order->provider === 'kopokopo' && $direct[$order->tenant_id]) {
                        continue;
                    }

                    if ($cash && ! $feeOnCash) {
                        continue;
                    }

                    if (! $cash && ! $order->has_sale) {
                        $mSale += $total;
                        $missingSale[] = "order {$order->reference}: ".number_format($total, 2).' paid, never credited';
                    }

                    // Cash and online can be on different rates, so they are
                    // cached apart.
                    $key = $order->tenant_id.($cash ? ':cash' : ':online');
                    $percent[$key] ??= (float) (Tenant::withoutGlobalScope('tenant')->find($order->tenant_id)
                        ?->{$cash ? 'cashFeePercent' : 'feePercent'}() ?? 0);

                    if ($percent[$key] > 0 && ! $order->has_fee) {
                        $due = round($total * $percent[$key] / 100, 2);
                        $mFee += $due;
                        $missingFee[] = "order {$order->reference}: ".number_format($due, 2).' in fees never charged'
                            .($cash ? ' (cash at the door)' : '');
                    }
                }
            });

        $this->flag('Paid order never credited', 'Tikooh holds this money but the organiser cannot see it.', $missingSale, $mSale);
        $this->flag('Paid order never charged a fee', 'Tikooh earned nothing on a sale it processed.', $missingFee, $mFee);
    }

    /** Every payout must be matched by the wallet rows that funded it. */
    protected function checkPayouts(?int $tenantId): void
    {
        $notDebited = $wrongAmount = $notReturned = $wronglyReturned = [];
        $mDebit = $mAmount = $mReturn = $mWrong = 0.0;

        $entries = DB::table('wallet_entries')
            ->whereNotNull('payout_id')
            ->whereIn('type', [WalletEntry::WITHDRAWAL, WalletEntry::WITHDRAWAL_REVERSAL])
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->get()
            ->groupBy('payout_id');

        Payout::query()
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->orderBy('id')
            ->chunk(500, function (Collection $payouts) use (
                $entries, &$notDebited, &$wrongAmount, &$notReturned, &$wronglyReturned,
                &$mDebit, &$mAmount, &$mReturn, &$mWrong
            ) {
                foreach ($payouts as $payout) {
                    $net = round((float) $payout->net_amount, 2);
                    $mine = $entries->get($payout->id, collect());
                    $debit = $mine->firstWhere('type', WalletEntry::WITHDRAWAL);
                    $returned = $mine->firstWhere('type', WalletEntry::WITHDRAWAL_REVERSAL);
                    $open = in_array($payout->status, ['requested', 'processing'], true);

                    if (! $debit) {
                        $mDebit += $net;
                        $notDebited[] = "payout {$payout->id}: ".number_format($net, 2)
                            ." {$payout->status}, but the wallet was never debited";

                        continue;
                    }

                    if (abs(abs((float) $debit->amount) - $net) >= 0.01) {
                        $mAmount += abs(abs((float) $debit->amount) - $net);
                        $wrongAmount[] = "payout {$payout->id}: sends ".number_format($net, 2)
                            .' but debited '.number_format(abs((float) $debit->amount), 2);
                    }

                    if (in_array($payout->status, ['rejected', 'cancelled'], true) && ! $returned) {
                        $mReturn += $net;
                        $notReturned[] = "payout {$payout->id}: {$payout->status}, but the "
                            .number_format($net, 2).' held for it was never returned';
                    }

                    if ($returned && ($payout->status === 'paid' || $open)) {
                        $mWrong += $net;
                        $wronglyReturned[] = "payout {$payout->id}: {$payout->status}, yet "
                            .number_format($net, 2).' was returned to the wallet';
                    }
                }
            });

        $this->flag(
            'Payout with no wallet debit',
            'Money left without being taken off a balance, so it can be withdrawn again.',
            $notDebited, $mDebit
        );
        $this->flag('Payout debited for the wrong amount', 'What was sent and what was held do not match.', $wrongAmount, $mAmount);
        $this->flag('Stopped payout never returned', 'The organiser is short by money Tikooh still holds.', $notReturned, $mReturn);
        $this->flag('Live payout already returned', 'The same money is both on its way out and back on the balance.', $wronglyReturned, $mWrong);
    }

    /** Balances that are impossible, and entry types nothing understands. */
    protected function checkBalances(?int $tenantId): void
    {
        $known = [
            WalletEntry::SALE, WalletEntry::PLATFORM_FEE, WalletEntry::WITHDRAWAL,
            WalletEntry::WITHDRAWAL_REVERSAL, WalletEntry::ADJUSTMENT,
        ];

        $unknown = DB::table('wallet_entries')
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->whereNotIn('type', $known)
            ->selectRaw('type, COUNT(*) as n, SUM(amount) as total')
            ->groupBy('type')
            ->get()
            ->map(fn ($r) => "type \"{$r->type}\": {$r->n} row(s) worth ".number_format((float) $r->total, 2))
            ->all();

        $this->flag(
            'Wallet entry of an unknown type',
            'Nothing in the app reads this type, so it moves the balance without appearing on any screen.',
            $unknown
        );

        $negative = DB::table('wallet_entries')
            ->leftJoin('tenants', 'tenants.id', '=', 'wallet_entries.tenant_id')
            ->when($tenantId, fn ($q) => $q->where('wallet_entries.tenant_id', $tenantId))
            ->selectRaw('wallet_entries.tenant_id, tenants.organization_name as name, SUM(wallet_entries.amount) as balance')
            ->groupBy('wallet_entries.tenant_id', 'tenants.organization_name')
            ->havingRaw('SUM(wallet_entries.amount) < -0.01')
            ->get();

        $this->flag(
            'Organiser owes more than they hold',
            'Fees on cash they already took have overdrawn the balance. Recoverable only from their next online sale.',
            $negative->map(fn ($r) => ($r->name ?: "tenant {$r->tenant_id}").': '.number_format((float) $r->balance, 2))->all(),
            round((float) $negative->sum(fn ($r) => abs((float) $r->balance)), 2)
        );
    }

    /**
     * Not a fault: fees struck at a rate the organiser is no longer on. Worth
     * saying out loud, because it is the first question an organiser asks when
     * their rate changes and their old statements do not move.
     */
    protected function checkRateDrift(?int $tenantId): void
    {
        $rows = DB::table('wallet_entries')
            ->join('tenants', 'tenants.id', '=', 'wallet_entries.tenant_id')
            ->where('wallet_entries.type', WalletEntry::PLATFORM_FEE)
            ->whereNotNull('wallet_entries.fee_percent')
            ->whereNotNull('tenants.platform_fee_percent')
            ->when($tenantId, fn ($q) => $q->where('wallet_entries.tenant_id', $tenantId))
            ->whereColumn('wallet_entries.fee_percent', '<>', 'tenants.platform_fee_percent')
            ->selectRaw('tenants.organization_name as name, tenants.platform_fee_percent as now_percent,
                wallet_entries.fee_percent as was_percent, COUNT(*) as n,
                SUM(wallet_entries.fee_base) as base, SUM(-wallet_entries.amount) as charged')
            ->groupBy('tenants.organization_name', 'tenants.platform_fee_percent', 'wallet_entries.fee_percent')
            ->get();

        foreach ($rows as $row) {
            $charged = round((float) $row->charged, 2);
            $atNow = round((float) $row->base * (float) $row->now_percent / 100, 2);

            $this->notices[] = sprintf(
                'Note — %s: %d fee(s) struck at %s%% on KES %s (KES %s charged). They are now on %s%%, which would be KES %s. Difference KES %s.',
                $row->name ?: 'an organiser',
                $row->n,
                $this->pct($row->was_percent),
                number_format((float) $row->base, 2),
                number_format($charged, 2),
                $this->pct($row->now_percent),
                number_format($atNow, 2),
                number_format(abs($charged - $atNow), 2),
            );
        }
    }

    /** Platform fee rows, optionally for one tenant. */
    protected function fees(?int $tenantId): Builder
    {
        return DB::table('wallet_entries')
            ->where('type', WalletEntry::PLATFORM_FEE)
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->select('id', 'amount', 'fee_percent', 'fee_base');
    }

    /** 7.00 reads as 7, 7.50 as 7.5. */
    protected function pct(mixed $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 2), '0'), '.');
    }

    /** @param  array<int, string>  $rows */
    protected function flag(string $check, string $what, array $rows, float $money = 0.0): void
    {
        if ($rows) {
            $this->problems[] = ['check' => $check, 'what' => $what, 'rows' => $rows, 'money' => round($money, 2)];
        }
    }

    protected function postAlert(): void
    {
        $lines = collect($this->problems)
            ->map(fn ($p) => '• '.Telegram::e($p['check']).' — '.count($p['rows']).' row(s)'
                .($p['money'] > 0 ? ' (KES '.number_format($p['money'], 2).')' : ''))
            ->implode("\n");

        Telegram::send("🧮 <b>Ledger does not balance</b>\n".$lines
            ."\n\nRun <code>php artisan tikooh:reconcile</code> for the detail.");
    }
}
