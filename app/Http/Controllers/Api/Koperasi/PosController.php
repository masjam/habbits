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

    public function index()
    {
        $today = Carbon::today();
        $cashier = auth()->user();

        $products = CoopProduct::where('is_active', true)->orderBy('category')->orderBy('name')->get();
        $categories = CoopProduct::where('is_active', true)->distinct()->pluck('category')->filter()->values()->toArray();

        $todayTrxQuery = CoopTransaction::whereDate('created_at', $today);
        $todaySalesCount = (clone $todayTrxQuery)->count();
        $legacyVoucherCount = HabitVoucher::whereNotNull('claimed_at')->whereDate('claimed_at', $today)->count();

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
                'todayStats'         => [
                    'sales_count'     => $todaySalesCount,
                    'total_gross'     => (float) (clone $todayTrxQuery)->sum('total_amount'),
                    'voucher_used'    => (float) (clone $todayTrxQuery)->sum('voucher_amount'),
                    'rfid_used'       => (float) (clone $todayTrxQuery)->sum('rfid_paid_amount'),
                    'cash_received'   => (float) (clone $todayTrxQuery)->sum('cash_paid_amount'),
                    'voucher_claimed' => max($todaySalesCount, $legacyVoucherCount),
                    'date'            => $today->locale('id')->isoFormat('dddd, D MMMM Y'),
                ],
                'recentTransactions' => $recentTransactions,
                'storeInfo'          => $this->storeInfo(),
            ],
        ]);
    }

    public function checkout(Request $request)
    {
        $request->validate([
            'items'            => 'required|array|min:1',
            'items.*.id'       => 'nullable',
            'items.*.name'     => 'required|string',
            'items.*.price'    => 'required|numeric|min:0',
            'items.*.qty'      => 'required|integer|min:1',
            'items.*.subtotal' => 'required|numeric|min:0',
            'payment_method'   => 'required|in:cash,rfid_card,voucher,split,qris,bon',
            'customer_type'    => 'nullable|in:user,member',
            'customer_id'      => 'nullable|integer',
            'discount_id'      => 'nullable|integer',
            'skip_discount'    => 'nullable|boolean',
            'voucher_code'     => 'nullable|string',
            'cash_paid'        => 'nullable|numeric|min:0',
            'notes'            => 'nullable|string|max:255',
        ]);

        $cashier = auth()->user();
        $items = $request->input('items', []);
        $totalGross = (float) collect($items)->sum('subtotal');
        $paymentMethod = $request->payment_method;
        $customerType = $request->input('customer_type', 'user');
        $customer = null;

        if ($request->filled('customer_id')) {
            $customer = $customerType === 'member'
                ? CoopMember::find($request->customer_id)
                : User::nonAdmin()->find($request->customer_id);
        }

        $productIds = collect($items)->pluck('id')->filter()->unique()->values();
        $productsMap = $productIds->isNotEmpty()
            ? CoopProduct::whereIn('id', $productIds)->get()->keyBy('id')
            : collect();
        $productCategoryMap = $productsMap->mapWithKeys(fn($p) => [$p->id => $p->category])->all();

        $memberSubType = $customer instanceof CoopMember
            ? $customer->type
            : ($customer instanceof User ? 'pegawai' : null);

        $appliedDiscount = null;
        $discountAmount = 0.0;
        if (!$request->boolean('skip_discount')) {
            if ($request->filled('discount_id')) {
                $candidate = CoopDiscount::activeOn()->find($request->discount_id);
                if ($candidate) {
                    $calc = $candidate->calculateDiscount($items, $customer ? $customerType : null, $memberSubType, $productCategoryMap);
                    if ($calc > 0) {
                        $appliedDiscount = $candidate;
                        $discountAmount = $calc;
                    }
                }
            } else {
                foreach (CoopDiscount::activeOn()->get() as $candidate) {
                    $calc = $candidate->calculateDiscount($items, $customer ? $customerType : null, $memberSubType, $productCategoryMap);
                    if ($calc > $discountAmount) {
                        $discountAmount = $calc;
                        $appliedDiscount = $candidate;
                    }
                }
            }
        }

        $payableAfterDiscount = max(0.0, $totalGross - $discountAmount);

        $voucher = null;
        $voucherAmount = 0.0;
        if ($request->filled('voucher_code')) {
            $voucher = HabitVoucher::where('voucher_code', trim($request->voucher_code))->first();
            if ($voucher && !$voucher->isRedeemed() && !$voucher->isExpired()) {
                $voucherAmount = min($voucher->getRewardNumericValue(), $payableAfterDiscount);
            }
        }

        $payableAfterVoucher = max(0.0, $payableAfterDiscount - $voucherAmount);
        $rfidPaidAmount = 0.0;
        $cashPaidAmount = 0.0;
        $changeAmount = 0.0;
        $bonAmount = 0.0;
        $bonStatus = null;

        if ($paymentMethod === 'bon') {
            if (!$customer) {
                return response()->json(['success' => false, 'message' => 'Pegawai atau Member wajib dipilih untuk transaksi BON / Kasbon.'], 422);
            }
            $bonLimit = $customer instanceof CoopMember ? (float) $customer->bon_limit : (float) ($customer->coop_bon_limit ?? 0);
            if ($bonLimit > 0) {
                $ownerCol = $customer instanceof CoopMember ? 'member_id' : 'user_id';
                $currentBon = (float) CoopTransaction::where($ownerCol, $customer->id)
                    ->whereIn('bon_status', ['unpaid', 'partial'])
                    ->sum(DB::raw('bon_amount - bon_paid_amount'));
                if (($currentBon + $payableAfterVoucher) > $bonLimit) {
                    return response()->json([
                        'success' => false,
                        'message' => "Transaksi melebihi batas BON {$customer->name} (Limit: Rp " . number_format($bonLimit, 0, ',', '.') . ').',
                    ], 422);
                }
            }
            $bonAmount = $payableAfterVoucher;
            $bonStatus = $bonAmount > 0 ? 'unpaid' : 'paid';
        } elseif ($paymentMethod === 'rfid_card') {
            if (!$customer) {
                return response()->json(['success' => false, 'message' => 'Kartu RFID pegawai / data pelanggan wajib terdeteksi untuk pembayaran kartu RFID.'], 422);
            }
            if ($customer->coop_balance < $payableAfterVoucher) {
                return response()->json([
                    'success' => false,
                    'message' => "Saldo Kartu RFID {$customer->name} (Rp " . number_format($customer->coop_balance, 0, ',', '.') . ') tidak mencukupi untuk tagihan Rp ' . number_format($payableAfterVoucher, 0, ',', '.') . '.',
                ], 422);
            }
            $rfidPaidAmount = $payableAfterVoucher;
        } elseif ($paymentMethod === 'voucher') {
            if ($voucherAmount < $payableAfterDiscount) {
                return response()->json(['success' => false, 'message' => 'Voucher tidak mencukupi untuk pembayaran penuh. Silakan pilih metode Tunai atau Kartu RFID.'], 422);
            }
        } elseif ($paymentMethod === 'split') {
            if (!$customer) {
                return response()->json(['success' => false, 'message' => 'Data pelanggan kartu RFID wajib dipilih untuk metode split.'], 422);
            }
            $rfidPaidAmount = min((float) $customer->coop_balance, $payableAfterVoucher);
            $remainingToPay = max(0.0, $payableAfterVoucher - $rfidPaidAmount);
            $cashReceived = (float) ($request->cash_paid ?: $remainingToPay);
            if ($cashReceived < $remainingToPay) {
                return response()->json([
                    'success' => false,
                    'message' => 'Uang tunai kurang. Sisa tagihan setelah saldo RFID adalah Rp ' . number_format($remainingToPay, 0, ',', '.') . '.',
                ], 422);
            }
            $cashPaidAmount = $cashReceived;
            $changeAmount = max(0.0, $cashReceived - $remainingToPay);
        } else {
            $cashReceived = (float) ($request->cash_paid ?: $payableAfterVoucher);
            if ($cashReceived < $payableAfterVoucher && $paymentMethod === 'cash') {
                return response()->json([
                    'success' => false,
                    'message' => 'Uang tunai yang diterima (Rp ' . number_format($cashReceived, 0, ',', '.') . ') kurang dari total tagihan (Rp ' . number_format($payableAfterVoucher, 0, ',', '.') . ').',
                ], 422);
            }
            $cashPaidAmount = $cashReceived;
            $changeAmount = max(0.0, $cashReceived - $payableAfterVoucher);
        }

        DB::beginTransaction();
        try {
            $transactionCode = 'WRG-' . Carbon::now()->format('Ymd') . '-' . strtoupper(Str::random(4));
            $items = collect($items)->map(function ($item) use ($productsMap) {
                $prod = !empty($item['id']) ? $productsMap->get($item['id']) : null;
                $item['cost_price'] = (float) ($prod?->cost_price ?? 0);
                return $item;
            })->all();

            CoopTransaction::create([
                'transaction_code' => $transactionCode,
                'cashier_id'       => $cashier->id,
                'user_id'          => $customer instanceof User ? $customer->id : null,
                'member_id'        => $customer instanceof CoopMember ? $customer->id : null,
                'voucher_id'       => $voucher?->id,
                'discount_id'      => $appliedDiscount?->id,
                'payment_method'   => $paymentMethod,
                'total_amount'     => $totalGross,
                'discount_amount'  => $discountAmount,
                'discount_name'    => $appliedDiscount?->name,
                'voucher_amount'   => $voucherAmount,
                'rfid_paid_amount' => $rfidPaidAmount,
                'cash_paid_amount' => $cashPaidAmount,
                'change_amount'    => $changeAmount,
                'bon_amount'       => $bonAmount,
                'bon_paid_amount'  => 0,
                'bon_status'       => $bonStatus,
                'items'            => $items,
                'notes'            => $request->notes,
            ]);

            if ($rfidPaidAmount > 0 && $customer) {
                $customer->deductCoopBalance($rfidPaidAmount, 'pos_purchase', $transactionCode, "Pembelian di Koperasi Rabbani ({$transactionCode})", $cashier);
            }

            if ($voucher && $voucherAmount > 0) {
                $voucher->update([
                    'status'             => 'claimed',
                    'claimed_at'         => now(),
                    'redeemed_by'        => $cashier->id,
                    'redemption_notes'   => "Digunakan pada transaksi {$transactionCode}",
                    'transaction_code'   => $transactionCode,
                    'transaction_amount' => $totalGross,
                    'discount_amount'    => $voucherAmount,
                ]);
            }

            foreach ($items as $item) {
                if (!empty($item['id'])) {
                    $prod = $productsMap->get($item['id']);
                    if ($prod && $prod->stock >= $item['qty']) {
                        $prod->decrement('stock', $item['qty']);
                    }
                }
            }

            DB::commit();
            $storeInfo = $this->storeInfo();

            return response()->json([
                'success' => true,
                'message' => "Transaksi {$transactionCode} berhasil! Struk siap dicetak.",
                'data' => [
                    'transaction_code' => $transactionCode,
                    'date_time'        => Carbon::now()->locale('id')->isoFormat('D MMM YY, HH:mm'),
                    'cashier_name'     => $cashier->name,
                    'customer_name'    => $customer?->name ?: 'Pelanggan Umum',
                    'customer_nip'     => $customer instanceof CoopMember ? $customer->member_code : ($customer?->nip ?: '-'),
                    'payment_method'   => $paymentMethod,
                    'items'            => $items,
                    'total_gross'      => $totalGross,
                    'discount_name'    => $appliedDiscount?->name,
                    'discount_amount'  => $discountAmount,
                    'voucher_code'     => $voucher?->voucher_code,
                    'voucher_amount'   => $voucherAmount,
                    'payable_amount'   => $payableAfterVoucher,
                    'rfid_paid_amount' => $rfidPaidAmount,
                    'cash_paid_amount' => $cashPaidAmount,
                    'change_amount'    => $changeAmount,
                    'bon_amount'       => $bonAmount,
                    'customer_balance' => $customer ? (float) $customer->fresh()->coop_balance : null,
                    'store_name'       => $storeInfo['name'],
                    'store_address'    => $storeInfo['address'],
                    'store_phone'      => $storeInfo['phone'],
                    'receipt_footer'   => $storeInfo['receipt_footer'],
                ],
            ], 201);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan saat memproses transaksi: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function redeem(Request $request)
    {
        $request->validate([
            'voucher_id'         => 'required|exists:habit_vouchers,id',
            'transaction_amount' => 'nullable|numeric|min:0',
            'paid_amount'        => 'nullable|numeric|min:0',
            'items_summary'      => 'nullable|string|max:500',
            'notes'              => 'nullable|string|max:255',
        ]);

        $voucher = HabitVoucher::with('user')->findOrFail($request->voucher_id);
        if ($voucher->isRedeemed()) {
            return response()->json(['success' => false, 'message' => "Voucher {$voucher->voucher_code} sudah pernah digunakan."], 422);
        }
        if ($voucher->isExpired()) {
            return response()->json(['success' => false, 'message' => "Voucher {$voucher->voucher_code} sudah kedaluwarsa."], 422);
        }

        $cashier = auth()->user();
        $voucherValue = $voucher->getRewardNumericValue();
        $transactionAmount = (float) ($request->transaction_amount ?: $voucherValue);
        $discountAmount = min($voucherValue, $transactionAmount);
        $payableAmount = max(0, $transactionAmount - $discountAmount);
        $paidAmount = (float) ($request->paid_amount ?: $payableAmount);
        $changeAmount = max(0, $paidAmount - $payableAmount);
        $transactionCode = 'WRG-VCR-' . Carbon::now()->format('Ymd') . '-' . strtoupper(Str::random(4));

        $voucher->update([
            'status'             => 'claimed',
            'claimed_at'         => now(),
            'redeemed_by'        => $cashier->id,
            'redemption_notes'   => $request->notes ?: 'Penukaran Langsung Voucher di POS Koperasi',
            'transaction_code'   => $transactionCode,
            'transaction_amount' => $transactionAmount,
            'discount_amount'    => $discountAmount,
            'paid_amount'        => $paidAmount,
            'change_amount'      => $changeAmount,
            'items_summary'      => $request->items_summary ?: 'Penukaran ' . $voucher->reward_value,
        ]);

        return response()->json([
            'success' => true,
            'message' => "Voucher {$voucher->voucher_code} berhasil ditukarkan.",
            'data'    => $voucher->fresh(),
        ]);
    }

    public function cancel(int $id)
    {
        $trx = CoopTransaction::with(['customer', 'member', 'voucher'])->find($id);
        if ($trx) {
            DB::beginTransaction();
            try {
                $owner = $trx->customer ?? $trx->member;
                if ($trx->rfid_paid_amount > 0 && $owner) {
                    $owner->addCoopBalance($trx->rfid_paid_amount, 'refund', $trx->transaction_code, "Refund Pembatalan Transaksi {$trx->transaction_code}", auth()->user());
                }
                if ($trx->voucher) {
                    $trx->voucher->update([
                        'status'           => 'active',
                        'claimed_at'       => null,
                        'redeemed_by'      => null,
                        'redemption_notes' => null,
                        'transaction_code' => null,
                    ]);
                }
                if (is_array($trx->items)) {
                    foreach ($trx->items as $it) {
                        if (!empty($it['id'])) {
                            CoopProduct::where('id', $it['id'])->increment('stock', $it['qty']);
                        }
                    }
                }
                $code = $trx->transaction_code;
                $trx->delete();
                DB::commit();

                return response()->json([
                    'success' => true,
                    'message' => "Transaksi {$code} berhasil dibatalkan (Void). Saldo & status voucher telah dikembalikan.",
                ]);
            } catch (\Exception $e) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'Gagal membatalkan transaksi: ' . $e->getMessage()], 500);
            }
        }

        $voucher = HabitVoucher::find($id);
        if ($voucher) {
            $voucher->update([
                'status'             => 'active',
                'claimed_at'         => null,
                'redeemed_by'        => null,
                'redemption_notes'   => null,
                'transaction_code'   => null,
                'transaction_amount' => 0,
                'discount_amount'    => 0,
                'paid_amount'        => 0,
                'change_amount'      => 0,
            ]);
            return response()->json(['success' => true, 'message' => "Voucher {$voucher->voucher_code} berhasil di-void."]);
        }

        return response()->json(['success' => false, 'message' => 'Data transaksi tidak ditemukan.'], 404);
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
