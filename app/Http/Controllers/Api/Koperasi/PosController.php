<?php

namespace App\Http\Controllers\Api\Koperasi;

use App\Http\Controllers\Controller;
use App\Imports\CoopProductImport;
use App\Models\CoopDiscount;
use App\Models\CoopMember;
use App\Models\CoopProduct;
use App\Models\CoopStockLog;
use App\Models\CoopTransaction;
use App\Models\HabitVoucher;
use App\Models\Setting;
use App\Models\User;
use App\Services\Koperasi\CashFlowService;
use App\Services\Koperasi\PosCheckoutService;
use App\Services\Dashboard\DashboardContext;
use App\Services\Dashboard\KoperasiDashboardBuilder;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;

class PosController extends Controller
{
    public function dashboard(KoperasiDashboardBuilder $builder)
    {
        $user = auth()->user();
        $ctx = new DashboardContext();

        return response()->json([
            'success' => true,
            'message' => 'Dashboard koperasi berhasil diambil.',
            'data'    => [
                'dashboard' => $builder->build($user, $ctx),
                'deferred'  => $builder->buildDeferred($user, $ctx),
            ],
        ]);
    }

    public function index(CashFlowService $cashFlowService)
    {
        $today = Carbon::today();
        $cashier = auth()->user();

        $products = CoopProduct::where('is_active', true)->orderBy('category')->orderBy('name')->get();
        $categories = CoopProduct::where('is_active', true)->distinct()->pluck('category')->filter()->values()->toArray();

        $todayStats = $cashFlowService->todayPosStats($today);

        $recentTransactions = CoopTransaction::with(['customer', 'cashier'])
            ->orderByDesc('created_at')
            ->limit(10)
            ->get()
            ->map(fn($t) => [
                'id'               => $t->id,
                'transaction_code' => $t->transaction_code,
                'customer_name'    => $t->customer?->name ?: 'Umum / Tunai',
                'customer_nip'     => $t->customer?->nip ?: '-',
                'customer_divisi'  => $t->customer?->divisi ?: '-',
                'payment_method'   => $t->payment_method,
                'total_amount'     => (float) $t->total_amount,
                'discount_amount'  => (float) $t->discount_amount,
                'voucher_amount'   => (float) $t->voucher_amount,
                'rfid_paid_amount' => (float) $t->rfid_paid_amount,
                'cash_paid_amount' => (float) $t->cash_paid_amount,
                'change_amount'    => (float) $t->change_amount,
                'items_count'      => is_array($t->items) ? count($t->items) : 1,
                'items'            => $t->items,
                'created_at'       => $t->created_at->locale('id')->isoFormat('D MMM YY, HH:mm'),
                'time_only'        => $t->created_at->format('H:i:s'),
                'cashier_name'     => $t->cashier?->name ?: 'Kasir',
            ]);

        $activeDiscounts = CoopDiscount::activeOn()
            ->orderByDesc('discount_value')
            ->get()
            ->map(fn($d) => [
                'id'               => $d->id,
                'name'             => $d->name,
                'discount_type'    => $d->discount_type,
                'discount_value'   => (float) $d->discount_value,
                'max_discount'     => $d->max_discount !== null ? (float) $d->max_discount : null,
                'min_purchase'     => (float) $d->min_purchase,
                'member_type'      => $d->member_type,
                'member_label'     => $d->member_type_label,
                'product_category' => $d->product_category,
                'start_date'       => $d->start_date?->format('Y-m-d'),
                'end_date'         => $d->end_date?->format('Y-m-d'),
            ])
            ->values();

        return response()->json([
            'success' => true,
            'message' => 'Data POS koperasi berhasil diambil.',
            'data' => [
                'cashier'            => [
                    'id'       => $cashier->id,
                    'name'     => $cashier->name,
                    'email'    => $cashier->email,
                    'role'     => $cashier->getRoleNames()->first() ?? 'Petugas Koperasi',
                    'is_admin' => $cashier->hasRole('superadmin'),
                ],
                'products'           => $products,
                'categories'         => $categories,
                'activeDiscounts'    => $activeDiscounts,
                'todayStats'         => $todayStats,
                'recentTransactions' => $recentTransactions,
                'storeInfo'          => $this->storeInfo(),
            ],
        ]);
    }

    public function checkout(Request $request, PosCheckoutService $checkoutService)
    {
        $validated = $request->validate([
            'items'            => 'required|array|min:1',
            'items.*.id'       => 'required|integer|exists:coop_products,id',
            'items.*.name'     => 'nullable|string',
            'items.*.price'    => 'nullable|numeric|min:0',
            'items.*.qty'      => 'required|integer|min:1',
            'items.*.subtotal' => 'nullable|numeric|min:0',
            'payment_method'   => 'required|in:cash,rfid_card,voucher,split,qris,bon',
            'customer_type'    => 'nullable|in:user,member',
            'customer_id'      => 'nullable|integer',
            'discount_id'      => 'nullable|integer',
            'skip_discount'    => 'nullable|boolean',
            'voucher_code'     => 'nullable|string',
            'cash_paid'        => 'nullable|numeric|min:0',
            'notes'            => 'nullable|string|max:255',
        ]);

        try {
            $result = $checkoutService->checkout($validated, auth()->user(), $this->storeInfo());
            $receipt = $result['receipt'];

            return response()->json([
                'success' => true,
                'message' => "Transaksi {$receipt['transaction_code']} berhasil! Struk siap dicetak.",
                'data'    => $receipt,
            ], 201);
        } catch (\DomainException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan saat memproses transaksi: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function redeem(Request $request, PosCheckoutService $checkoutService)
    {
        $validated = $request->validate([
            'voucher_id'         => 'required|exists:habit_vouchers,id',
            'transaction_amount' => 'nullable|numeric|min:0',
            'paid_amount'        => 'nullable|numeric|min:0',
            'items_summary'      => 'nullable|string|max:500',
            'notes'              => 'nullable|string|max:255',
        ]);

        try {
            $voucher = $checkoutService->redeemVoucher($validated, auth()->user());

            return response()->json([
                'success' => true,
                'message' => "Voucher {$voucher->voucher_code} berhasil ditukarkan.",
                'data'    => $voucher->fresh(),
            ]);
        } catch (\DomainException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function cancel(Request $request, int $id, PosCheckoutService $checkoutService)
    {
        try {
            $trx = $checkoutService->voidTransaction($id, auth()->user(), $request->input('void_reason'));

            return response()->json([
                'success' => true,
                'message' => "Transaksi {$trx->transaction_code} berhasil dibatalkan (Void). Saldo & status voucher telah dikembalikan.",
            ]);
        } catch (\DomainException $e) {
            $status = $e->getCode() === 404 ? 404 : 422;
            return response()->json(['success' => false, 'message' => $e->getMessage()], $status);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => 'Gagal membatalkan transaksi: ' . $e->getMessage()], 500);
        }
    }

    public function history(Request $request)
    {
        $startDate = $request->query('start_date', Carbon::today()->startOfMonth()->format('Y-m-d'));
        $endDate = $request->query('end_date', Carbon::today()->endOfMonth()->format('Y-m-d'));
        $search = $request->query('search');

        $query = CoopTransaction::with(['customer', 'member', 'cashier', 'voucher'])
            ->whereBetween('created_at', [Carbon::parse($startDate)->startOfDay(), Carbon::parse($endDate)->endOfDay()])
            ->orderByDesc('created_at');

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('transaction_code', 'like', "%{$search}%")
                  ->orWhereHas('customer', fn($uq) => $uq->where('name', 'like', "%{$search}%")->orWhere('nip', 'like', "%{$search}%")->orWhere('rfid_uid', 'like', "%{$search}%"))
                  ->orWhereHas('member', fn($mq) => $mq->where('name', 'like', "%{$search}%")->orWhere('member_code', 'like', "%{$search}%")->orWhere('rfid_uid', 'like', "%{$search}%"));
            });
        }

        $summary = [
            'total_transactions' => (clone $query)->count(),
            'total_sales'        => (float) (clone $query)->sum('total_amount'),
            'total_vouchers'     => (float) (clone $query)->sum('voucher_amount'),
            'total_rfid'         => (float) (clone $query)->sum('rfid_paid_amount'),
        ];

        $transactions = $query->paginate(min(50, max(1, (int) $request->query('per_page', 20))));
        $transactions->getCollection()->transform(fn($t) => [
            'id'               => $t->id,
            'transaction_code' => $t->transaction_code,
            'voucher_code'     => $t->voucher?->voucher_code,
            'customer_name'    => $t->customer?->name ?? $t->member?->name ?? 'Pelanggan Umum',
            'customer_nip'     => $t->customer?->nip ?? $t->member?->member_code ?? '-',
            'customer_divisi'  => $t->customer?->divisi ?? $t->member?->type_label ?? '-',
            'payment_method'   => $t->payment_method,
            'total_amount'     => (float) $t->total_amount,
            'discount_amount'  => (float) $t->discount_amount,
            'discount_name'    => $t->discount_name,
            'voucher_amount'   => (float) $t->voucher_amount,
            'rfid_paid_amount' => (float) $t->rfid_paid_amount,
            'cash_paid_amount' => (float) $t->cash_paid_amount,
            'change_amount'    => (float) $t->change_amount,
            'bon_amount'       => (float) $t->bon_amount,
            'bon_status'       => $t->bon_status,
            'items'            => $t->items,
            'cashier_name'     => $t->cashier?->name ?? 'Kasir',
            'created_at'       => $t->created_at->locale('id')->isoFormat('D MMM YYYY, HH:mm'),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Riwayat transaksi koperasi berhasil diambil.',
            'data' => [
                'transactions' => $transactions,
                'summary'      => $summary,
                'filters'      => ['start_date' => $startDate, 'end_date' => $endDate, 'search' => $search],
                'storeInfo'    => $this->storeInfo(),
            ],
        ]);
    }

    public function products(Request $request)
    {
        $search = $request->query('search');
        $category = $request->query('category');
        $query = CoopProduct::orderBy('category')->orderBy('name');

        if ($search) {
            $query->where(fn($q) => $q->where('name', 'like', "%{$search}%")->orWhere('barcode', 'like', "%{$search}%"));
        }
        if ($category) {
            $query->where('category', $category);
        }

        return response()->json([
            'success' => true,
            'message' => 'Daftar produk koperasi berhasil diambil.',
            'data' => [
                'products'   => $query->paginate(min(50, max(1, (int) $request->query('per_page', 20)))),
                'categories' => CoopProduct::distinct()->pluck('category')->filter()->values(),
                'filters'    => ['search' => $search, 'category' => $category],
            ],
        ]);
    }

    public function storeProduct(Request $request)
    {
        $request->validate([
            'id'         => 'nullable|exists:coop_products,id',
            'name'       => 'required|string|max:255',
            'barcode'    => 'nullable|string|max:100',
            'category'   => 'required|string|max:100',
            'price'      => 'required|numeric|min:0',
            'cost_price' => 'nullable|numeric|min:0',
            'stock'      => 'required|integer|min:0',
            'unit'       => 'nullable|string|max:50',
        ]);

        $product = CoopProduct::updateOrCreate(
            ['id' => $request->id],
            [
                'name'       => $request->name,
                'barcode'    => $request->barcode,
                'category'   => $request->category,
                'price'      => $request->price,
                'cost_price' => $request->cost_price ?: 0,
                'stock'      => $request->stock,
                'unit'       => $request->unit ?: 'Pcs',
                'is_active'  => true,
            ]
        );

        return response()->json([
            'success' => true,
            'message' => 'Produk koperasi berhasil disimpan.',
            'data'    => $product,
        ]);
    }

    public function destroyProduct(CoopProduct $product)
    {
        $name = $product->name;
        $product->delete();

        return response()->json([
            'success' => true,
            'message' => "Produk {$name} berhasil dihapus.",
        ]);
    }

    public function importProducts(Request $request)
    {
        $request->validate(['file' => 'required|file|mimes:xlsx,xls,csv|max:10240']);
        $import = new CoopProductImport();
        Excel::import($import, $request->file('file'));

        return response()->json([
            'success' => true,
            'message' => "Alhamdulillah! Berhasil mengimpor {$import->importedCount} produk baru dan memperbarui {$import->updatedCount} produk koperasi.",
            'data' => [
                'imported_count' => $import->importedCount,
                'updated_count'  => $import->updatedCount,
            ],
        ]);
    }

    public function settings()
    {
        return response()->json([
            'success' => true,
            'message' => 'Pengaturan koperasi berhasil diambil.',
            'data'    => ['storeInfo' => $this->storeInfo()],
        ]);
    }

    public function updateSettings(Request $request)
    {
        $validated = $request->validate([
            'name'           => 'required|string|max:150',
            'tagline'        => 'nullable|string|max:255',
            'address'        => 'required|string|max:500',
            'phone'          => 'nullable|string|max:50',
            'receipt_footer' => 'nullable|string|max:500',
        ]);

        foreach ([
            'koperasi_name'           => $validated['name'],
            'koperasi_tagline'        => $validated['tagline'] ?? '',
            'koperasi_address'        => $validated['address'],
            'koperasi_phone'          => $validated['phone'] ?? '',
            'koperasi_receipt_footer' => $validated['receipt_footer'] ?? '',
        ] as $key => $value) {
            Setting::updateOrCreate(['key' => $key], ['value' => $value]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Identitas Koperasi berhasil diperbarui.',
            'data'    => ['storeInfo' => $this->storeInfo()],
        ]);
    }

    public function stockOpname(Request $request)
    {
        $allProducts = CoopProduct::where('is_active', true)->get();
        $totalCostValuation = (float) $allProducts->sum(fn($p) => $p->cost_price * $p->stock);
        $totalPotentialRevenue = (float) $allProducts->sum(fn($p) => $p->price * $p->stock);

        $query = CoopProduct::where('is_active', true);
        if ($request->filled('search')) {
            $q = trim($request->search);
            $query->where(fn($sq) => $sq->where('name', 'like', "%{$q}%")->orWhere('barcode', 'like', "%{$q}%"));
        }
        if ($request->filled('category') && $request->category !== 'Semua') {
            $query->where('category', $request->category);
        }
        if ($request->filled('status')) {
            if ($request->status === 'out_of_stock') $query->where('stock', '<=', 0);
            elseif ($request->status === 'low_stock') $query->where('stock', '>', 0)->where('stock', '<=', 10);
            elseif ($request->status === 'safe') $query->where('stock', '>', 10);
        }

        $sort = $request->query('sort', 'stock_asc');
        match ($sort) {
            'stock_desc'     => $query->orderByDesc('stock'),
            'valuation_desc' => $query->orderByRaw('(cost_price * stock) DESC'),
            'name_asc'       => $query->orderBy('name'),
            default          => $query->orderBy('stock')->orderBy('name'),
        };

        $products = $query->paginate(min(50, max(1, (int) $request->query('per_page', 25))))->through(fn($p) => [
            'id'             => $p->id,
            'name'           => $p->name,
            'barcode'        => $p->barcode,
            'category'       => $p->category,
            'unit'           => $p->unit,
            'price'          => (float) $p->price,
            'cost_price'     => (float) $p->cost_price,
            'stock'          => (int) $p->stock,
            'cost_valuation' => (float) ($p->cost_price * $p->stock),
            'sell_valuation' => (float) ($p->price * $p->stock),
            'status'         => $p->stock <= 0 ? 'habis' : ($p->stock <= 10 ? 'menipis' : 'aman'),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Data stock opname koperasi berhasil diambil.',
            'data' => [
                'metrics' => [
                    'total_products'          => $allProducts->count(),
                    'total_units'             => (int) $allProducts->sum('stock'),
                    'total_cost_valuation'    => $totalCostValuation,
                    'total_potential_revenue' => $totalPotentialRevenue,
                    'potential_profit'        => max(0, $totalPotentialRevenue - $totalCostValuation),
                    'out_of_stock_count'      => $allProducts->where('stock', '<=', 0)->count(),
                    'low_stock_count'         => $allProducts->filter(fn($p) => $p->stock > 0 && $p->stock <= 10)->count(),
                    'safe_stock_count'        => $allProducts->where('stock', '>', 10)->count(),
                ],
                'products'   => $products,
                'recentLogs' => CoopStockLog::with(['product', 'staff'])->latest()->limit(15)->get()->map(fn($log) => [
                    'id'           => $log->id,
                    'product_name' => $log->product?->name ?: 'Produk Dihapus',
                    'barcode'      => $log->product?->barcode ?: '-',
                    'staff_name'   => $log->staff?->name ?: 'Sistem',
                    'type'         => $log->type,
                    'stock_before' => $log->stock_before,
                    'stock_after'  => $log->stock_after,
                    'difference'   => $log->difference,
                    'notes'        => $log->notes,
                    'created_at'   => $log->created_at->format('d/m/Y H:i'),
                ]),
                'categories' => CoopProduct::where('is_active', true)->distinct()->pluck('category')->sort()->values(),
            ],
        ]);
    }

    public function adjustStock(Request $request)
    {
        $request->validate([
            'product_id'   => 'required|exists:coop_products,id',
            'actual_stock' => 'required|integer|min:0',
            'type'         => 'required|string|in:opname,restock,damage,expired,correction,other',
            'notes'        => 'nullable|string|max:255',
        ]);

        $product = CoopProduct::findOrFail($request->product_id);
        $previousStock = (int) $product->stock;
        $newStock = (int) $request->actual_stock;

        $product->update(['stock' => $newStock]);
        $log = CoopStockLog::create([
            'coop_product_id' => $product->id,
            'user_id'         => auth()->id(),
            'type'            => $request->type,
            'stock_before'    => $previousStock,
            'stock_after'     => $newStock,
            'difference'      => $newStock - $previousStock,
            'notes'           => $request->notes ?: 'Penyesuaian stok manual',
        ]);

        return response()->json([
            'success' => true,
            'message' => "Stok {$product->name} berhasil disesuaikan dari {$previousStock} menjadi {$newStock} {$product->unit}.",
            'data'    => $log,
        ]);
    }

    public function quickBatchOpname(Request $request)
    {
        $request->validate([
            'items'                  => 'required|array|min:1',
            'items.*.product_id'     => 'required|exists:coop_products,id',
            'items.*.physical_stock' => 'required|integer|min:0',
            'notes'                  => 'nullable|string|max:255',
        ]);

        $updatedCount = 0;
        DB::transaction(function () use ($request, &$updatedCount) {
            foreach ($request->items as $item) {
                $product = CoopProduct::find($item['product_id']);
                if (!$product) continue;
                $prev = (int) $product->stock;
                $new = (int) $item['physical_stock'];
                if ($prev !== $new) {
                    $product->update(['stock' => $new]);
                    CoopStockLog::create([
                        'coop_product_id' => $product->id,
                        'user_id'         => auth()->id(),
                        'type'            => 'opname',
                        'stock_before'    => $prev,
                        'stock_after'     => $new,
                        'difference'      => $new - $prev,
                        'notes'           => $request->notes ?: 'Hasil audit fisik stock opname berkala',
                    ]);
                    $updatedCount++;
                }
            }
        });

        return response()->json([
            'success' => true,
            'message' => "Alhamdulillah! Sebanyak {$updatedCount} barang berhasil disesuaikan stok fisiknya.",
            'data'    => ['updated_count' => $updatedCount],
        ]);
    }

    private function storeInfo(): array
    {
        return [
            'name'           => Setting::get('koperasi_name', 'Koperasi Rabbani'),
            'tagline'        => Setting::get('koperasi_tagline', 'SD Muhammadiyah 1 Krian • Sistem Kasir & Penukaran Voucher Habit'),
            'address'        => Setting::get('koperasi_address', 'Jl. Raden Bagus No. 1, Krian, Sidoarjo, Jawa Timur'),
            'phone'          => Setting::get('koperasi_phone', '0812-3456-7890'),
            'receipt_footer' => Setting::get('koperasi_receipt_footer', "Terima kasih telah berbelanja di Koperasi Rabbani.\nSemoga berkah & bernilai ibadah."),
        ];
    }
}
