<?php

namespace App\Services\Koperasi;

use App\Models\CoopBalanceLog;
use App\Models\CoopBonPayment;
use App\Models\CoopCashierClosing;
use App\Models\CoopExpense;
use App\Models\CoopMember;
use App\Models\CoopProduct;
use App\Models\CoopStockLog;
use App\Models\CoopTransaction;
use App\Models\HabitVoucher;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class CashFlowService
{
    /**
     * Hitung statistik kasir POS hari ini (dipakai bersama oleh Web & API).
     * Memisahkan kas laci (tunai net = cash_paid_amount - change_amount) dari QRIS (bank).
     */
    public function todayPosStats(Carbon $today): array
    {
        $agg = CoopTransaction::whereDate('created_at', $today)
            ->selectRaw("
                COUNT(*) as sales_count,
                COALESCE(SUM(total_amount), 0) as total_gross,
                COALESCE(SUM(voucher_amount), 0) as voucher_used,
                COALESCE(SUM(rfid_paid_amount), 0) as rfid_used,
                COALESCE(SUM(CASE WHEN payment_method != 'qris' THEN CASE WHEN cash_paid_amount - change_amount > 0 THEN cash_paid_amount - change_amount ELSE 0 END ELSE 0 END), 0) as cash_net,
                COALESCE(SUM(CASE WHEN payment_method = 'qris' THEN CASE WHEN cash_paid_amount - change_amount > 0 THEN cash_paid_amount - change_amount ELSE 0 END ELSE 0 END), 0) as qris_net
            ")
            ->first();

        $legacyVoucherCount = HabitVoucher::whereNotNull('claimed_at')
            ->whereDate('claimed_at', $today)
            ->count();

        $topupAgg = CoopBalanceLog::where('type', 'topup')
            ->whereDate('created_at', $today)
            ->selectRaw("
                COUNT(*) as topup_count,
                COALESCE(SUM(amount), 0) as topup_total,
                COALESCE(SUM(CASE WHEN payment_method = 'transfer' THEN amount ELSE 0 END), 0) as topup_bank,
                COALESCE(SUM(CASE WHEN payment_method IS NULL OR payment_method = 'cash' THEN amount ELSE 0 END), 0) as topup_cash
            ")
            ->first();

        $salesCount = (int) ($agg->sales_count ?? 0);
        $cashReceived = (float) ($agg->cash_net ?? 0);
        $qrisReceived = (float) ($agg->qris_net ?? 0);
        $topupAmount = (float) ($topupAgg->topup_total ?? 0);

        return [
            'sales_count'        => $salesCount,
            'total_gross'        => (float) ($agg->total_gross ?? 0),
            'voucher_used'       => (float) ($agg->voucher_used ?? 0),
            'rfid_used'          => (float) ($agg->rfid_used ?? 0),
            'cash_received'      => $cashReceived,
            'qris_received'      => $qrisReceived,
            'topup_count'        => (int) ($topupAgg->topup_count ?? 0),
            'topup_amount'       => $topupAmount,
            'topup_cash_amount'  => (float) ($topupAgg->topup_cash ?? 0),
            'topup_bank_amount'  => (float) ($topupAgg->topup_bank ?? 0),
            'total_income_today' => $cashReceived + $qrisReceived + $topupAmount,
            'voucher_claimed'    => max($salesCount, $legacyVoucherCount),
            'date'               => $today->locale('id')->isoFormat('dddd, D MMMM Y'),
        ];
    }

    /**
     * Ringkasan arus kas harian (Kas Laci & Bank/QRIS/Transfer) untuk tanggal tertentu.
     */
    public function dailyCashFlow(string $date, ?float $openingBalance = null): array
    {
        $closing = CoopCashierClosing::with('closer:id,name')->whereDate('closing_date', $date)->first();
        $opening = $openingBalance ?? (float) ($closing?->opening_balance ?? 0);

        $salesAgg = CoopTransaction::whereDate('created_at', $date)
            ->selectRaw("
                COALESCE(SUM(CASE WHEN payment_method != 'qris' THEN CASE WHEN cash_paid_amount - change_amount > 0 THEN cash_paid_amount - change_amount ELSE 0 END ELSE 0 END), 0) as cash_sales,
                COALESCE(SUM(CASE WHEN payment_method = 'qris' THEN CASE WHEN cash_paid_amount - change_amount > 0 THEN cash_paid_amount - change_amount ELSE 0 END ELSE 0 END), 0) as bank_sales
            ")
            ->first();

        $topupAgg = CoopBalanceLog::where('type', 'topup')
            ->whereDate('created_at', $date)
            ->selectRaw("
                COALESCE(SUM(CASE WHEN payment_method IS NULL OR payment_method = 'cash' THEN amount ELSE 0 END), 0) as cash_topups,
                COALESCE(SUM(CASE WHEN payment_method = 'transfer' THEN amount ELSE 0 END), 0) as bank_topups
            ")
            ->first();

        $cashBonPayments = (float) CoopBonPayment::whereHas('transaction')
            ->whereDate('paid_at', $date)
            ->where('payment_method', 'cash')
            ->where('amount', '>', 0)
            ->sum('amount');

        $bankBonPayments = (float) CoopBonPayment::whereHas('transaction')
            ->whereDate('paid_at', $date)
            ->where('payment_method', 'qris')
            ->where('amount', '>', 0)
            ->sum('amount');

        $cashRefunds = abs((float) CoopBonPayment::whereHas('transaction', fn ($q) => $q->withoutGlobalScope('not_voided'))
            ->whereDate('paid_at', $date)
            ->where('payment_method', 'cash')
            ->where('amount', '<', 0)
            ->sum('amount'));

        $cashExpenses = (float) CoopExpense::whereDate('expense_date', $date)->where('payment_method', 'cash')->sum('amount');
        $bankExpenses = (float) CoopExpense::whereDate('expense_date', $date)->where('payment_method', 'transfer')->sum('amount');

        $cashSales = (float) ($salesAgg->cash_sales ?? 0);
        $bankSales = (float) ($salesAgg->bank_sales ?? 0);
        $cashTopups = (float) ($topupAgg->cash_topups ?? 0);
        $bankTopups = (float) ($topupAgg->bank_topups ?? 0);

        $expectedCash = $opening + $cashSales + $cashTopups + $cashBonPayments - $cashRefunds - $cashExpenses;
        $netBankFlow = $bankSales + $bankTopups + $bankBonPayments - $bankExpenses;

        $expenses = CoopExpense::with('creator:id,name')
            ->whereDate('expense_date', $date)
            ->orderByDesc('id')
            ->get()
            ->map(fn ($e) => [
                'id'             => $e->id,
                'expense_date'   => $e->expense_date->format('Y-m-d'),
                'category'       => $e->category,
                'description'    => $e->description,
                'amount'         => (float) $e->amount,
                'payment_method' => $e->payment_method,
                'creator_name'   => $e->creator?->name ?: 'Petugas',
            ])
            ->values()
            ->all();

        return [
            'date'               => $date,
            'opening_balance'    => $opening,
            'cash_sales'         => $cashSales,
            'cash_topups'        => $cashTopups,
            'cash_bon_payments'  => $cashBonPayments,
            'cash_refunds'       => $cashRefunds,
            'cash_expenses'      => $cashExpenses,
            'expected_cash'      => $expectedCash,
            'bank_sales'         => $bankSales,
            'bank_topups'        => $bankTopups,
            'bank_bon_payments'  => $bankBonPayments,
            'bank_expenses'      => $bankExpenses,
            'net_bank_flow'      => $netBankFlow,
            'expenses'           => $expenses,
            'closing'            => $closing ? [
                'id'              => $closing->id,
                'closing_date'    => $closing->closing_date->format('Y-m-d'),
                'opening_balance' => (float) $closing->opening_balance,
                'expected_cash'   => (float) $closing->expected_cash,
                'actual_cash'     => (float) $closing->actual_cash,
                'difference'      => (float) $closing->difference,
                'notes'           => $closing->notes,
                'closer_name'     => $closing->closer?->name ?: 'Kasir',
                'closed_at'       => $closing->closed_at?->format('d M Y, H:i'),
            ] : null,
        ];
    }

    /**
     * Simpan / perbarui tutup kasir harian secara atomik.
     */
    public function closeCashier(string $date, float $openingBalance, float $actualCash, User $cashier, ?string $notes = null): CoopCashierClosing
    {
        return DB::transaction(function () use ($date, $openingBalance, $actualCash, $cashier, $notes) {
            $flow = $this->dailyCashFlow($date, $openingBalance);
            $expected = (float) $flow['expected_cash'];
            $difference = $actualCash - $expected;

            return CoopCashierClosing::updateOrCreate(
                ['closing_date' => $date],
                [
                    'opening_balance' => $openingBalance,
                    'expected_cash'   => $expected,
                    'actual_cash'     => $actualCash,
                    'difference'      => $difference,
                    'notes'           => $notes,
                    'closed_by'       => $cashier->id,
                    'closed_at'       => now(),
                ]
            );
        });
    }

    /**
     * Rekonsiliasi total saldo dompet (User + CoopMember) terhadap total mutasi coop_balance_logs.
     */
    public function reconciliation(): array
    {
        $userBalance = (float) User::sum('coop_balance');
        $memberBalance = (float) CoopMember::sum('coop_balance');
        $totalWalletBalance = $userBalance + $memberBalance;
        $totalLedgerLogs = (float) CoopBalanceLog::sum('amount');
        $difference = $totalWalletBalance - $totalLedgerLogs;

        return [
            'user_balance'         => $userBalance,
            'member_balance'       => $memberBalance,
            'total_wallet_balance' => $totalWalletBalance,
            'total_ledger_logs'    => $totalLedgerLogs,
            'difference'           => $difference,
            'is_balanced'          => abs($difference) < 0.01,
        ];
    }

    /**
     * Ringkasan Deposit Saldo Top Up, Piutang BON, dan Rekonsiliasi untuk tab Laporan.
     */
    public function depositAndDebtReport(string $startDate, string $endDate): array
    {
        $start = Carbon::parse($startDate)->startOfDay();
        $end = Carbon::parse($endDate)->endOfDay();

        $topups = CoopBalanceLog::with(['user:id,name,nip', 'member:id,name,member_code'])
            ->where('type', 'topup')
            ->whereBetween('created_at', [$start, $end])
            ->orderByDesc('created_at')
            ->get()
            ->map(fn ($l) => [
                'id'             => $l->id,
                'reference_id'   => $l->reference_id ?: ('TOPUP-' . $l->id),
                'customer_name'  => $l->user?->name ?? $l->member?->name ?? '-',
                'customer_code'  => $l->user?->nip ?? $l->member?->member_code ?? '-',
                'payment_method' => $l->payment_method ?: 'cash',
                'amount'         => (float) $l->amount,
                'created_at'     => $l->created_at->format('d M Y, H:i'),
            ])
            ->values()
            ->all();

        $activeBon = (float) CoopTransaction::where('bon_amount', '>', 0)
            ->whereIn('bon_status', ['unpaid', 'partial'])
            ->sum(DB::raw('bon_amount - bon_paid_amount'));

        $paidBonInRange = (float) CoopBonPayment::whereHas('transaction')
            ->whereBetween('paid_at', [$start, $end])
            ->sum('amount');

        $reconciliation = $this->reconciliation();

        $voucherConversionTotal = (float) CoopBalanceLog::where('type', 'voucher_conversion')
            ->whereBetween('created_at', [$start, $end])
            ->sum('amount');

        $voucherReversalTotal = abs((float) CoopBalanceLog::where('type', 'voucher_conversion_reversal')
            ->whereBetween('created_at', [$start, $end])
            ->sum('amount'));

        $voucherReport = $this->voucherReport();

        return [
            'reconciliation'           => $reconciliation,
            'active_bon_total'         => $activeBon,
            'paid_bon_in_range'        => $paidBonInRange,
            'topup_cash_total'         => (float) collect($topups)->where('payment_method', 'cash')->sum('amount'),
            'topup_bank_total'         => (float) collect($topups)->where('payment_method', 'transfer')->sum('amount'),
            'voucher_conversion_total' => max(0.0, $voucherConversionTotal - $voucherReversalTotal),
            'school_receivable'        => $voucherReport['stats']['school_receivable'],
            'donation_total'           => $voucherReport['stats']['donation_value'],
            'topups'                   => $topups,
        ];
    }

    /**
     * Laporan voucher per periode: terbit, dikonversi ke saldo, dipakai belanja, kedaluwarsa,
     * serta piutang koperasi ke sekolah (karena voucher ditanggung sekolah).
     */
    public function voucherReport(?string $period = null): array
    {
        $all = HabitVoucher::query()
            ->when($period && $period !== 'all', fn ($q) => $q->where('period', $period))
            ->get(['id', 'period', 'status', 'valid_until', 'nominal_amount', 'discount_amount', 'used_amount', 'reward_value', 'transaction_code']);

        $summarize = function ($items) {
            $converted = $items->filter(fn ($v) => $v->status === 'claimed' && str_starts_with((string) $v->transaction_code, 'TOPUP-VCR-'));
            $spent = $items->filter(fn ($v) => $v->status === 'claimed' && !str_starts_with((string) $v->transaction_code, 'TOPUP-VCR-'));
            $expired = $items->filter(fn ($v) => $v->isExpired());
            $active = $items->filter(fn ($v) => $v->isUnredeemed());

            $convertedVal = (float) $converted->sum(fn ($v) => $v->getRewardNumericValue());
            $spentVal = (float) $spent->sum(fn ($v) => (float) ($v->used_amount > 0 ? $v->used_amount : $v->discount_amount));
            $partialUnusedVal = (float) $spent->sum(fn ($v) => max(0.0, $v->getRewardNumericValue() - (float) ($v->used_amount > 0 ? $v->used_amount : $v->discount_amount)));
            $expiredVal = (float) $expired->sum(fn ($v) => $v->getRewardNumericValue());
            $donationVal = $partialUnusedVal + $expiredVal;
            $activeVal = (float) $active->sum(fn ($v) => $v->getRewardNumericValue());

            return [
                'total'             => $items->count(),
                'active'            => $active->count(),
                'claimed'           => $converted->count() + $spent->count(),
                'converted'         => $converted->count(),
                'spent'             => $spent->count(),
                'expired'           => $expired->count(),
                'active_value'      => $activeVal,
                'converted_value'   => $convertedVal,
                'spent_value'       => $spentVal,
                'donation_value'    => $donationVal,
                'school_receivable' => $convertedVal + $spentVal + $donationVal,
            ];
        };

        $periodSummary = $all->groupBy('period')
            ->sortKeysDesc()
            ->map(function ($group, $p) use ($summarize) {
                return array_merge(['period' => $p], $summarize($group));
            })
            ->values()
            ->all();

        return [
            'stats'         => $summarize($all),
            'periodSummary' => $periodSummary,
        ];
    }

    /**
     * Laba Rugi Bulanan & Tahunan (dipakai bersama Web & API).
     * Top Up dan konversi voucher tidak dihitung sebagai omzet;
     * menampilkan beban operasional (CoopExpense) dan beban reward voucher.
     */
    public function profitLossData(int $year, string $month): array
    {
        $costMap = CoopProduct::pluck('cost_price', 'id');

        $start = $month !== 'all'
            ? Carbon::createFromDate($year, (int) $month, 1)->startOfMonth()
            : Carbon::createFromDate($year, 1, 1)->startOfYear();
        $end = $month !== 'all'
            ? $start->copy()->endOfMonth()
            : Carbon::createFromDate($year, 12, 31)->endOfYear();

        $transactions = CoopTransaction::whereBetween('created_at', [$start, $end])->get();
        $stockLogs = CoopStockLog::with('product:id,cost_price')
            ->whereBetween('created_at', [$start, $end])
            ->whereIn('type', ['opname', 'damage', 'expired', 'correction'])
            ->get();
        $expenses = CoopExpense::whereBetween('expense_date', [$start->format('Y-m-d'), $end->format('Y-m-d')])->get();
        $voucherConversions = CoopBalanceLog::where('type', 'voucher_conversion')
            ->whereBetween('created_at', [$start, $end])
            ->get();
        $spentVouchers = HabitVoucher::where('status', 'claimed')
            ->where(fn ($q) => $q->whereNull('transaction_code')->orWhere('transaction_code', 'not like', 'TOPUP-VCR-%'))
            ->whereBetween('claimed_at', [$start, $end])
            ->get(['id', 'claimed_at', 'nominal_amount', 'discount_amount', 'used_amount', 'reward_value']);
        $expiredVouchers = HabitVoucher::where('status', 'active')
            ->whereNull('claimed_at')
            ->whereDate('valid_until', '<', Carbon::today())
            ->whereBetween('valid_until', [$start->format('Y-m-d'), $end->format('Y-m-d')])
            ->get(['id', 'valid_until', 'nominal_amount', 'discount_amount', 'reward_value']);

        $monthsToLoop = $month !== 'all' ? [(int) $month] : range(1, 12);
        $rows = [];

        foreach ($monthsToLoop as $m) {
            $mTrx = $transactions->filter(fn ($t) => (int) $t->created_at->month === $m);
            $mLogs = $stockLogs->filter(fn ($l) => (int) $l->created_at->month === $m);
            $mExp = $expenses->filter(fn ($e) => (int) $e->expense_date->month === $m);
            $mConv = $voucherConversions->filter(fn ($c) => (int) $c->created_at->month === $m);
            $mSpentV = $spentVouchers->filter(fn ($v) => $v->claimed_at && (int) $v->claimed_at->month === $m);
            $mExpV = $expiredVouchers->filter(fn ($v) => $v->valid_until && (int) $v->valid_until->month === $m);

            $grossSales = (float) $mTrx->sum('total_amount');
            $voucherDiscount = (float) $mTrx->sum(fn ($t) => $t->voucher_amount + $t->discount_amount);
            $netSales = max(0, $grossSales - $voucherDiscount);

            $cogs = (float) $mTrx->sum(function ($t) use ($costMap) {
                if (!is_array($t->items)) {
                    return 0;
                }
                return collect($t->items)->sum(function ($it) use ($costMap) {
                    $qty = (int) ($it['qty'] ?? 1);
                    $unitCost = isset($it['cost_price']) && $it['cost_price'] > 0
                        ? (float) $it['cost_price']
                        : (float) ($costMap[$it['id'] ?? 0] ?? 0);
                    return $qty * $unitCost;
                });
            });

            $grossProfit = $netSales - $cogs;
            $opnameImpact = (float) $mLogs->sum(fn ($l) => $l->difference * (float) ($l->product?->cost_price ?? 0));
            $operatingExpenses = (float) $mExp->sum('amount');
            // Voucher ditanggung sekolah (piutang koperasi ke sekolah), bukan beban promosi koperasi.
            // Sisa voucher yang tidak habis / kedaluwarsa tetap ditagihkan ke sekolah & masuk pos Donasi.
            $rewardExpense = 0.0;
            $donationIncome = (float) $mSpentV->sum(fn ($v) => max(0.0, $v->getRewardNumericValue() - (float) ($v->used_amount > 0 ? $v->used_amount : $v->discount_amount)))
                + (float) $mExpV->sum(fn ($v) => $v->getRewardNumericValue());
            $schoolReceivable = (float) $mTrx->sum('voucher_amount') + (float) $mConv->sum('amount') + $donationIncome;
            $netProfit = $grossProfit + $opnameImpact - $operatingExpenses - $rewardExpense;

            $rows[] = [
                'month'              => $m,
                'label'              => Carbon::createFromDate($year, $m, 1)->locale('id')->isoFormat('MMMM Y'),
                'trx_count'          => $mTrx->count(),
                'gross_sales'        => $grossSales,
                'voucher_discount'   => $voucherDiscount,
                'net_sales'          => $netSales,
                'cogs'               => $cogs,
                'gross_profit'       => $grossProfit,
                'opname_impact'      => $opnameImpact,
                'operating_expenses' => $operatingExpenses,
                'reward_expense'     => $rewardExpense,
                'donation_income'    => $donationIncome,
                'school_receivable'  => $schoolReceivable,
                'net_profit'         => $netProfit,
            ];
        }

        $rowsColl = collect($rows);

        return [
            'rows'   => $rows,
            'totals' => [
                'trx_count'          => $rowsColl->sum('trx_count'),
                'gross_sales'        => $rowsColl->sum('gross_sales'),
                'voucher_discount'   => $rowsColl->sum('voucher_discount'),
                'net_sales'          => $rowsColl->sum('net_sales'),
                'cogs'               => $rowsColl->sum('cogs'),
                'gross_profit'       => $rowsColl->sum('gross_profit'),
                'opname_impact'      => $rowsColl->sum('opname_impact'),
                'operating_expenses' => $rowsColl->sum('operating_expenses'),
                'reward_expense'     => $rowsColl->sum('reward_expense'),
                'donation_income'    => $rowsColl->sum('donation_income'),
                'school_receivable'  => $rowsColl->sum('school_receivable'),
                'net_profit'         => $rowsColl->sum('net_profit'),
            ],
        ];
    }
}
