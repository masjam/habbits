<?php

namespace App\Http\Controllers\Api\Koperasi;

use App\Http\Controllers\Controller;
use App\Models\CoopExpense;
use App\Models\CoopMember;
use App\Models\CoopProduct;
use App\Models\CoopStockLog;
use App\Models\CoopTransaction;
use App\Models\User;
use App\Services\Koperasi\CashFlowService;
use Carbon\Carbon;
use Illuminate\Http\Request;

class ReportController extends Controller
{
    public function index(Request $request, CashFlowService $cashFlowService)
    {
        $tab = $request->query('tab', 'profit_loss');
        $year = (int) $request->query('year', Carbon::today()->year);
        $month = $request->query('month', 'all');
        $startDate = $request->query('start_date', Carbon::today()->startOfMonth()->format('Y-m-d'));
        $endDate = $request->query('end_date', Carbon::today()->endOfMonth()->format('Y-m-d'));
        $cashDate = $request->query('cash_date', Carbon::today()->format('Y-m-d'));
        $category = $request->query('category', 'all');
        $productId = $request->query('product_id', 'all');
        $logType = $request->query('log_type', 'all');
        $customerKey = $request->query('customer_key', 'all');

        $userOptions = User::nonAdmin()->orderBy('name')->get(['id', 'name', 'nip'])->map(fn($u) => [
            'key'   => 'user:' . $u->id,
            'label' => $u->name . ($u->nip ? " ({$u->nip})" : ' (Pegawai)'),
        ]);
        $memberOptions = CoopMember::orderBy('name')->get(['id', 'name', 'member_code', 'type'])->map(fn($m) => [
            'key'   => 'member:' . $m->id,
            'label' => "{$m->name} ({$m->member_code} • {$m->type_label})",
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Laporan koperasi berhasil diambil.',
            'data' => [
                'activeTab'       => $tab,
                'profitLoss'      => $cashFlowService->profitLossData($year, $month),
                'stockHistory'    => $this->buildStockHistoryData($startDate, $endDate, $category, $productId, $logType),
                'memberReport'    => $this->buildMemberReportData($startDate, $endDate, $customerKey),
                'cashFlow'        => $cashFlowService->dailyCashFlow($cashDate),
                'reconciliation'  => $cashFlowService->reconciliation(),
                'depositDebt'     => $cashFlowService->depositAndDebtReport($startDate, $endDate),
                'categories'      => CoopProduct::distinct()->pluck('category')->filter()->sort()->values()->all(),
                'productsList'    => CoopProduct::orderBy('name')->get(['id', 'name', 'category']),
                'customerOptions' => $userOptions->concat($memberOptions)->values(),
                'filters'         => compact('tab', 'year', 'month', 'startDate', 'endDate', 'cashDate', 'category', 'productId', 'logType', 'customerKey'),
            ],
        ]);
    }

    public function storeExpense(Request $request)
    {
        $validated = $request->validate([
            'expense_date'   => 'required|date',
            'category'       => 'required|string|max:100',
            'description'    => 'required|string|max:255',
            'amount'         => 'required|numeric|min:1',
            'payment_method' => 'required|in:cash,transfer',
        ]);

        $expense = CoopExpense::create([
            'expense_date'   => $validated['expense_date'],
            'category'       => $validated['category'],
            'description'    => $validated['description'],
            'amount'         => (float) $validated['amount'],
            'payment_method' => $validated['payment_method'],
            'created_by'     => auth()->id(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Pengeluaran operasional koperasi berhasil dicatat.',
            'data'    => $expense,
        ], 201);
    }

    public function closeCashier(Request $request, CashFlowService $cashFlowService)
    {
        $validated = $request->validate([
            'closing_date'    => 'required|date',
            'opening_balance' => 'required|numeric|min:0',
            'actual_cash'     => 'required|numeric|min:0',
            'notes'           => 'nullable|string|max:255',
        ]);

        $closing = $cashFlowService->closeCashier(
            $validated['closing_date'],
            (float) $validated['opening_balance'],
            (float) $validated['actual_cash'],
            auth()->user(),
            $validated['notes'] ?? null
        );

        return response()->json([
            'success' => true,
            'message' => "Tutup kasir tanggal {$closing->closing_date->format('d M Y')} berhasil disimpan.",
            'data'    => $closing,
        ]);
    }

    private function buildProfitLossData(int $year, string $month): array
    {
        $start = Carbon::create($year, 1, 1)->startOfDay();
        $end = Carbon::create($year, 12, 31)->endOfDay();

        $transactions = CoopTransaction::whereBetween('created_at', [$start, $end])->get();
        $stockLogs = CoopStockLog::with('product:id,cost_price')->whereBetween('created_at', [$start, $end])->get();
        $costMap = CoopProduct::pluck('cost_price', 'id');

        $monthsToLoop = $month !== 'all' ? [(int) $month] : range(1, 12);
        $rows = [];

        foreach ($monthsToLoop as $m) {
            $mTrx = $transactions->filter(fn($t) => (int) $t->created_at->month === $m);
            $mLogs = $stockLogs->filter(fn($l) => (int) $l->created_at->month === $m);

            $grossSales = (float) $mTrx->sum('total_amount');
            $voucherDiscount = (float) $mTrx->sum(fn($t) => $t->voucher_amount + $t->discount_amount);
            $netSales = max(0, $grossSales - $voucherDiscount);

            $cogs = (float) $mTrx->sum(function ($t) use ($costMap) {
                if (!is_array($t->items)) return 0;
                return collect($t->items)->sum(function ($it) use ($costMap) {
                    $qty = (int) ($it['qty'] ?? 1);
                    $unitCost = isset($it['cost_price']) && $it['cost_price'] > 0 ? (float) $it['cost_price'] : (float) ($costMap[$it['id'] ?? 0] ?? 0);
                    return $qty * $unitCost;
                });
            });

            $grossProfit = $netSales - $cogs;
            $opnameImpact = (float) $mLogs->sum(fn($l) => $l->difference * (float) ($l->product?->cost_price ?? 0));

            $rows[] = [
                'month'            => $m,
                'label'            => Carbon::createFromDate($year, $m, 1)->locale('id')->isoFormat('MMMM Y'),
                'trx_count'        => $mTrx->count(),
                'gross_sales'      => $grossSales,
                'voucher_discount' => $voucherDiscount,
                'net_sales'        => $netSales,
                'cogs'             => $cogs,
                'gross_profit'     => $grossProfit,
                'opname_impact'    => $opnameImpact,
                'net_profit'       => $grossProfit + $opnameImpact,
            ];
        }

        $rowsColl = collect($rows);
        return [
            'rows' => $rows,
            'totals' => [
                'trx_count'        => $rowsColl->sum('trx_count'),
                'gross_sales'      => $rowsColl->sum('gross_sales'),
                'voucher_discount' => $rowsColl->sum('voucher_discount'),
                'net_sales'        => $rowsColl->sum('net_sales'),
                'cogs'             => $rowsColl->sum('cogs'),
                'gross_profit'     => $rowsColl->sum('gross_profit'),
                'opname_impact'    => $rowsColl->sum('opname_impact'),
                'net_profit'       => $rowsColl->sum('net_profit'),
            ],
        ];
    }

    private function buildStockHistoryData(string $startDate, string $endDate, string $category, string $productId, string $logType): array
    {
        $query = CoopStockLog::with(['product', 'staff'])
            ->whereBetween('created_at', [Carbon::parse($startDate)->startOfDay(), Carbon::parse($endDate)->endOfDay()])
            ->orderByDesc('created_at');

        if ($category !== 'all') $query->whereHas('product', fn($q) => $q->where('category', $category));
        if ($productId !== 'all') $query->where('coop_product_id', (int) $productId);
        if ($logType !== 'all') $query->where('type', $logType);

        $allLogs = (clone $query)->get();
        $logs = $query->paginate(25, ['*'], 'stock_page');
        $logs->getCollection()->transform(fn($l) => [
            'id'           => $l->id,
            'created_at'   => $l->created_at->format('d M Y, H:i'),
            'product_name' => $l->product?->name ?: 'Produk Dihapus',
            'category'     => $l->product?->category ?: '-',
            'type'         => $l->type,
            'stock_before' => $l->stock_before,
            'difference'   => $l->difference,
            'stock_after'  => $l->stock_after,
            'value_impact' => (float) ($l->difference * (float) ($l->product?->cost_price ?? 0)),
            'staff_name'   => $l->staff?->name ?: 'Sistem',
            'notes'        => $l->notes,
        ]);

        return [
            'summary' => [
                'total_logs'       => $allLogs->count(),
                'total_plus'       => (int) $allLogs->where('difference', '>', 0)->sum('difference'),
                'total_minus'      => (int) $allLogs->where('difference', '<', 0)->sum('difference'),
                'net_value_impact' => (float) $allLogs->sum(fn($l) => $l->difference * (float) ($l->product?->cost_price ?? 0)),
            ],
            'logs' => $logs,
        ];
    }

    private function buildMemberReportData(string $startDate, string $endDate, string $customerKey): array
    {
        $query = CoopTransaction::with(['customer', 'member'])
            ->whereBetween('created_at', [Carbon::parse($startDate)->startOfDay(), Carbon::parse($endDate)->endOfDay()])
            ->orderByDesc('created_at');

        if ($customerKey !== 'all' && str_contains($customerKey, ':')) {
            [$type, $id] = explode(':', $customerKey, 2);
            if ($type === 'user') $query->where('user_id', (int) $id);
            elseif ($type === 'member') $query->where('member_id', (int) $id);
        }

        $transactions = $query->get();
        $grouped = $transactions->groupBy(fn($t) => $t->member_id ? 'member:' . $t->member_id : ($t->user_id ? 'user:' . $t->user_id : 'guest'));

        $summaryRows = $grouped->map(function ($group, $key) {
            $first = $group->first();
            return [
                'key'            => $key,
                'customer_name'  => $first->customer?->name ?? $first->member?->name ?? 'Pelanggan Umum',
                'customer_code'  => $first->customer?->nip ?? $first->member?->member_code ?? '-',
                'customer_group' => $first->customer ? ($first->customer->divisi ?: 'Pegawai') : ($first->member?->type_label ?? 'Umum'),
                'trx_count'      => $group->count(),
                'total_spent'    => (float) $group->sum('total_amount'),
                'total_voucher'  => (float) $group->sum('voucher_amount'),
                'total_rfid'     => (float) $group->sum('rfid_paid_amount'),
                'total_cash'     => (float) $group->sum(fn($t) => max(0, $t->cash_paid_amount - $t->change_amount)),
                'total_bon'      => (float) $group->sum('bon_amount'),
                'unpaid_bon'     => (float) $group->sum(fn($t) => max(0, $t->bon_amount - $t->bon_paid_amount)),
            ];
        })->sortByDesc('total_spent')->values()->all();

        $detailRows = $customerKey !== 'all'
            ? $transactions->map(fn($t) => [
                'id'               => $t->id,
                'transaction_code' => $t->transaction_code,
                'created_at'       => $t->created_at->format('d M Y, H:i'),
                'payment_method'   => $t->payment_method,
                'total_amount'     => (float) $t->total_amount,
                'voucher_amount'   => (float) $t->voucher_amount,
                'bon_amount'       => (float) $t->bon_amount,
                'bon_status'       => $t->bon_status,
                'items'            => $t->items ?: [],
            ])->values()->all()
            : [];

        return ['summary_rows' => $summaryRows, 'detail_rows' => $detailRows];
    }
}
