<?php

namespace App\Http\Controllers\Koperasi;

use App\Exports\CoopMonthlySalesReport;
use App\Exports\CoopProductTemplateExport;
use App\Exports\CoopStockOpnameReport;
use App\Http\Controllers\Controller;
use App\Imports\CoopProductImport;
use App\Models\CoopBalanceLog;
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
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Maatwebsite\Excel\Facades\Excel;

class PosController extends Controller
{
    /**
     * Ambil informasi identitas toko koperasi untuk POS dan struk belanja.
     */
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

    /**
     * Tampilkan Dashboard Ringkasan Koperasi (/koperasi/dashboard).
     */
    public function dashboard(
        \App\Services\Dashboard\KoperasiDashboardBuilder $builder
    ) {
        $user = auth()->user();
        $ctx = new \App\Services\Dashboard\DashboardContext();

        return Inertia::render('Koperasi/Dashboard', [
            'dashboard' => $builder->build($user, $ctx),
            'deferred'  => Inertia::defer(fn () => $builder->buildDeferred($user, $ctx)),
        ]);
    }

    /**
     * Tampilkan daftar voucher reward habit pegawai di modul Koperasi (/koperasi/vouchers).
     */
    public function vouchers(Request $request, CashFlowService $cashFlowService)
    {
        $today = Carbon::today('Asia/Jakarta');
        $todayStr = $today->toDateString();
        $period = $request->query('period', 'all');
        $status = $request->query('status', 'all');
        $search = trim((string) $request->query('search', ''));

        $baseQuery = HabitVoucher::query()
            ->with(['user:id,name,nip,divisi', 'redeemer:id,name'])
            ->when($period && $period !== 'all', fn ($q) => $q->where('period', $period))
            ->when($search !== '', function ($q) use ($search) {
                $q->where(function ($sub) use ($search) {
                    $sub->where('voucher_code', 'like', "%{$search}%")
                        ->orWhereHas('user', fn ($u) => $u->where('name', 'like', "%{$search}%")->orWhere('nip', 'like', "%{$search}%"));
                });
            });

        $voucherReport = $cashFlowService->voucherReport($period);

        $filteredQuery = (clone $baseQuery)
            ->when($status === 'claimed', fn ($q) => $q->where('status', 'claimed'))
            ->when($status === 'active', fn ($q) => $q->where('status', 'active')->where(fn ($sub) => $sub->whereNull('valid_until')->orWhere('valid_until', '>=', $todayStr)))
            ->when($status === 'expired', fn ($q) => $q->where('status', '!=', 'claimed')->whereNotNull('valid_until')->where('valid_until', '<', $todayStr))
            ->orderByDesc('id');

        $vouchers = $filteredQuery->paginate(15)->withQueryString()->through(function (HabitVoucher $v) {
            return [
                'id'               => $v->id,
                'voucher_code'     => $v->voucher_code,
                'period'           => $v->period,
                'title'            => $v->title,
                'reward_value'     => $v->reward_value,
                'nominal'          => $v->getRewardNumericValue(),
                'status'           => $v->isRedeemed() ? 'claimed' : ($v->isExpired() ? 'expired' : 'active'),
                'is_redeemed'      => $v->isRedeemed(),
                'is_rfid_converted' => str_starts_with((string) $v->transaction_code, 'TOPUP-VCR-'),
                'is_expired'       => $v->isExpired(),
                'valid_until'      => $v->valid_until?->format('d M Y'),
                'claimed_at'       => $v->claimed_at?->timezone('Asia/Jakarta')->format('d M Y, H:i'),
                'transaction_code' => $v->transaction_code,
                'user_name'        => $v->user?->name ?? '-',
                'user_nip'         => $v->user?->nip ?: '-',
                'user_divisi'      => $v->user?->divisi ?: 'Tanpa Divisi',
                'redeemed_by'      => $v->redeemer?->name,
            ];
        });

        $availablePeriods = [];
        for ($i = 0; $i < 6; $i++) {
            $m = $today->copy()->subMonths($i);
            $availablePeriods[] = [
                'period' => $m->format('Y-m'),
                'label'  => $m->locale('id')->isoFormat('MMMM Y'),
            ];
        }

        return Inertia::render('Koperasi/Vouchers', [
            'vouchers' => $vouchers,
            'filters' => [
                'period' => $period,
                'status' => $status,
                'search' => $search,
            ],
            'stats'            => $voucherReport['stats'],
            'periodSummary'    => $voucherReport['periodSummary'],
            'availablePeriods' => $availablePeriods,
        ]);
    }

    /**
     * Tampilkan halaman utama Sistem POS Kasir Koperasi Rabbani.
     */
    public function index(Request $request, CashFlowService $cashFlowService)
    {
        $today = Carbon::today();
        $cashier = auth()->user();

        // 1. Ambil katalog produk koperasi aktif, urutkan dari yang paling sering dibeli
        $soldCounts = [];
        CoopTransaction::query()->get(['items'])->each(function ($t) use (&$soldCounts) {
            if (!is_array($t->items)) {
                return;
            }
            foreach ($t->items as $item) {
                $pid = (int) ($item['id'] ?? 0);
                if ($pid > 0) {
                    $soldCounts[$pid] = ($soldCounts[$pid] ?? 0) + (int) ($item['qty'] ?? 1);
                }
            }
        });

        $products = CoopProduct::where('is_active', true)
            ->orderBy('name')
            ->get()
            ->map(function ($p) use ($soldCounts) {
                $p->sold_count = $soldCounts[$p->id] ?? 0;
                return $p;
            })
            ->sortByDesc('sold_count')
            ->values();

        $categories = CoopProduct::where('is_active', true)
            ->distinct()
            ->pluck('category')
            ->filter()
            ->values()
            ->toArray();

        // 2. Statistik Kasir Hari Ini (dipakai bersama Web & API)
        $todayStats = $cashFlowService->todayPosStats($today);

        // 3. Transaksi Terakhir Kasir
        $recentTransactions = CoopTransaction::with(['customer', 'cashier'])
            ->orderByDesc('created_at')
            ->limit(10)
            ->get()
            ->map(function ($t) {
                return [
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
                ];
            });

        // 4. Informasi Koperasi & Diskon Aktif
        $storeInfo = $this->storeInfo();
        $activeDiscounts = CoopDiscount::activeOn()
            ->orderByDesc('discount_value')
            ->get()
            ->map(fn ($d) => [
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

        return Inertia::render('Koperasi/POS/Index', [
            'cashier'            => [
                'id'    => $cashier->id,
                'name'  => $cashier->name,
                'email' => $cashier->email,
                'role'  => $cashier->getRoleNames()->first() ?? 'Petugas Koperasi',
                'is_admin' => $cashier->hasRole('superadmin'),
            ],
            'products'           => $products,
            'categories'         => $categories,
            'activeDiscounts'    => $activeDiscounts,
            'todayStats'         => $todayStats,
            'recentTransactions' => $recentTransactions,
            'storeInfo'          => $storeInfo,
            'lastReceipt'        => session('lastReceipt'),
        ]);
    }

    /**
     * Scan / Cari Pegawai Berdasarkan Kartu RFID (Kartu Presensi Guru) atau NIP.
     */
    public function scanRfid(Request $request): JsonResponse
    {
        $input = trim((string) $request->input('rfid_uid'));

        if (!$input) {
            return response()->json([
                'success' => false,
                'message' => 'Silakan tap kartu RFID atau masukkan NIP.',
            ], 422);
        }

        $user = User::nonAdmin()
            ->where(function ($q) use ($input) {
                $q->where('rfid_uid', $input)
                  ->orWhere('nip', $input);
            })
            ->first();

        // Jika belum ketemu, coba cari nama pegawai
        if (!$user && strlen($input) >= 3) {
            $user = User::nonAdmin()->where('name', 'like', "%{$input}%")->first();
        }

        if ($user) {
            return response()->json([
                'success'  => true,
                'message'  => "Kartu RFID milik {$user->name} berhasil terdeteksi!",
                'customer' => $this->formatUserCustomer($user),
            ]);
        }

        // Cari pada Member Non-Pegawai (Wali Murid / Siswa / Umum)
        $member = CoopMember::where('is_active', true)
            ->where(function ($q) use ($input) {
                $q->where('rfid_uid', $input)
                  ->orWhere('member_code', $input)
                  ->orWhere('phone', $input);
                if (strlen($input) >= 3) {
                    $q->orWhere('name', 'like', "%{$input}%");
                }
            })
            ->first();

        if (!$member) {
            return response()->json([
                'success' => false,
                'message' => "Kartu RFID, Pegawai, atau Member '{$input}' tidak terdaftar di sistem.",
            ], 404);
        }

        return response()->json([
            'success'  => true,
            'message'  => "Member {$member->name} ({$member->type_label}) berhasil terdeteksi!",
            'customer' => $this->formatCoopMemberCustomer($member),
        ]);
    }

    /**
     * Cari daftar Pegawai / Member untuk pilihan pelanggan saat checkout POS.
     */
    public function searchCustomers(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));

        $users = User::nonAdmin()
            ->when($q !== '', function ($query) use ($q) {
                $query->where(function ($sub) use ($q) {
                    $sub->where('name', 'like', "%{$q}%")
                        ->orWhere('nip', 'like', "%{$q}%")
                        ->orWhere('rfid_uid', $q);
                });
            })
            ->orderBy('name')
            ->limit(10)
            ->get()
            ->map(fn ($u) => $this->formatUserCustomer($u));

        $members = CoopMember::where('is_active', true)
            ->when($q !== '', function ($query) use ($q) {
                $query->where(function ($sub) use ($q) {
                    $sub->where('name', 'like', "%{$q}%")
                        ->orWhere('member_code', 'like', "%{$q}%")
                        ->orWhere('rfid_uid', $q);
                });
            })
            ->orderBy('name')
            ->limit(10)
            ->get()
            ->map(fn ($m) => $this->formatCoopMemberCustomer($m));

        return response()->json([
            'customers' => $users->concat($members)->take(12)->values(),
        ]);
    }

    private function formatUserCustomer(User $user): array
    {
        $activeVouchers = HabitVoucher::where('user_id', $user->id)
            ->where('status', 'active')
            ->whereNull('claimed_at')
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhereDate('valid_until', '>=', Carbon::today()))
            ->get()
            ->map(fn ($v) => [
                'id'           => $v->id,
                'code'         => $v->voucher_code,
                'title'        => $v->title,
                'reward_title' => $v->reward_title,
                'reward_value' => $v->reward_value,
                'reward_num'   => $v->getRewardNumericValue(),
                'period'       => $v->period,
                'valid_until'  => $v->valid_until ? $v->valid_until->format('d M Y') : '-',
            ]);

        $currentBon = (float) CoopTransaction::where('user_id', $user->id)
            ->whereIn('bon_status', ['unpaid', 'partial'])
            ->sum(DB::raw('bon_amount - bon_paid_amount'));

        return [
            'customer_type'     => 'user',
            'member_sub_type'   => 'pegawai',
            'id'                => $user->id,
            'name'              => $user->name,
            'nip'               => $user->nip ?: '-',
            'divisi'            => $user->divisi ?: 'Pegawai',
            'rfid_uid'          => $user->rfid_uid ?: '-',
            'coop_balance'      => (float) $user->coop_balance,
            'formatted_balance' => 'Rp ' . number_format($user->coop_balance, 0, ',', '.'),
            'bon_limit'         => (float) ($user->coop_bon_limit ?? 0),
            'current_bon'       => $currentBon,
            'active_vouchers'   => $activeVouchers,
        ];
    }

    private function formatCoopMemberCustomer(CoopMember $member): array
    {
        $currentBon = (float) CoopTransaction::where('member_id', $member->id)
            ->whereIn('bon_status', ['unpaid', 'partial'])
            ->sum(DB::raw('bon_amount - bon_paid_amount'));

        return [
            'customer_type'     => 'member',
            'member_sub_type'   => $member->type,
            'id'                => $member->id,
            'name'              => $member->name,
            'nip'               => $member->member_code,
            'divisi'            => $member->type_label,
            'rfid_uid'          => $member->rfid_uid ?: '-',
            'coop_balance'      => (float) $member->coop_balance,
            'formatted_balance' => 'Rp ' . number_format($member->coop_balance, 0, ',', '.'),
            'bon_limit'         => (float) $member->bon_limit,
            'current_bon'       => $currentBon,
            'active_vouchers'   => [],
        ];
    }

    /**
     * API Cek / Scan Voucher Apresiasi Habit.
     */
    public function checkVoucher(Request $request): JsonResponse
    {
        $queryInput = trim((string) $request->input('code'));

        if (!$queryInput) {
            return response()->json([
                'success' => false,
                'message' => 'Silakan masukkan atau scan kode voucher.',
            ], 422);
        }

        // Parse QR payload JSON jika diperlukan
        if (str_starts_with($queryInput, '{') && str_ends_with($queryInput, '}')) {
            $decoded = json_decode($queryInput, true);
            if (is_array($decoded) && !empty($decoded['code'])) {
                $queryInput = trim($decoded['code']);
            }
        }

        $voucher = HabitVoucher::with('user')
            ->where(function ($q) use ($queryInput) {
                $q->where('voucher_code', $queryInput)
                  ->orWhere('id', $queryInput);
            })
            ->first();

        // Cari berdasarkan NIP jika belum ketemu
        if (!$voucher) {
            $voucher = HabitVoucher::with('user')
                ->whereHas('user', function ($uq) use ($queryInput) {
                    $uq->where('nip', $queryInput)
                       ->orWhere('rfid_uid', $queryInput);
                })
                ->where('status', 'active')
                ->whereNull('claimed_at')
                ->latest()
                ->first();
        }

        if (!$voucher) {
            return response()->json([
                'success' => false,
                'status'  => 'not_found',
                'message' => "Voucher dengan kata kunci '{$queryInput}' tidak ditemukan.",
            ], 404);
        }

        if ($voucher->isExpired()) {
            return response()->json([
                'success' => false,
                'status'  => 'expired',
                'message' => "Voucher {$voucher->voucher_code} telah kedaluwarsa pada " . ($voucher->valid_until ? $voucher->valid_until->format('d M Y') : '-') . ".",
                'voucher' => [
                    'code'        => $voucher->voucher_code,
                    'user_name'   => $voucher->user?->name,
                    'valid_until' => $voucher->valid_until ? $voucher->valid_until->format('d M Y') : '-',
                ],
            ], 400);
        }

        if ($voucher->isRedeemed()) {
            $redeemedBy = $voucher->redeemer?->name ?: 'Petugas Koperasi';
            $claimedAt = $voucher->claimed_at ? $voucher->claimed_at->format('d M Y, H:i') : '-';
            return response()->json([
                'success' => false,
                'status'  => 'already_redeemed',
                'message' => "Voucher {$voucher->voucher_code} sudah pernah digunakan pada {$claimedAt} ({$voucher->redemption_notes}).",
                'voucher' => [
                    'id'               => $voucher->id,
                    'code'             => $voucher->voucher_code,
                    'user_name'        => $voucher->user?->name,
                    'user_nip'         => $voucher->user?->nip ?: '-',
                    'claimed_at'       => $claimedAt,
                    'cashier_name'     => $redeemedBy,
                    'transaction_code' => $voucher->transaction_code ?: 'TRX-' . $voucher->voucher_code,
                ],
            ], 400);
        }

        $numericValue = $voucher->getRewardNumericValue();

        return response()->json([
            'success' => true,
            'status'  => 'valid',
            'message' => "Voucher {$voucher->voucher_code} valid senilai Rp " . number_format($numericValue, 0, ',', '.') . "!",
            'voucher' => [
                'id'                  => $voucher->id,
                'code'                => $voucher->voucher_code,
                'title'               => $voucher->title,
                'reward_title'        => $voucher->reward_title,
                'reward_value'        => $voucher->reward_value,
                'reward_numeric'      => $numericValue,
                'formatted_value'     => 'Rp ' . number_format($numericValue, 0, ',', '.'),
                'period'              => $voucher->period,
                'achieved_percentage' => $voucher->achieved_percentage,
                'target_percentage'   => $voucher->target_percentage,
                'valid_until'         => $voucher->valid_until ? $voucher->valid_until->format('d M Y') : '-',
                'user'                => [
                    'id'           => $voucher->user?->id,
                    'name'         => $voucher->user?->name,
                    'nip'          => $voucher->user?->nip ?: '-',
                    'divisi'       => $voucher->user?->divisi ?: '-',
                    'rfid_uid'     => $voucher->user?->rfid_uid ?: '-',
                    'coop_balance' => (float) $voucher->user?->coop_balance,
                ],
            ],
        ]);
    }

    /**
     * Konversi / Transfer Voucher ke Saldo Kartu RFID Presensi Guru oleh Kasir.
     */
    public function convertVoucherToRfid(Request $request): JsonResponse
    {
        $request->validate([
            'voucher_code' => 'required|string',
            'user_id'      => 'nullable|exists:users,id',
        ]);

        $code = trim($request->voucher_code);
        $voucher = HabitVoucher::with('user')
            ->where('voucher_code', $code)
            ->first();

        if (!$voucher) {
            return response()->json([
                'success' => false,
                'message' => "Voucher {$code} tidak ditemukan.",
            ], 404);
        }

        if ($voucher->isRedeemed()) {
            return response()->json([
                'success' => false,
                'message' => "Voucher {$code} sudah pernah digunakan atau dikonversi.",
            ], 400);
        }

        if ($voucher->isExpired()) {
            return response()->json([
                'success' => false,
                'message' => "Voucher {$code} telah kedaluwarsa.",
            ], 400);
        }

        $user = $voucher->user;
        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'Pemilik voucher tidak ditemukan.',
            ], 404);
        }

        $cashier = auth()->user();
        $success = $user->convertVoucherToBalance($voucher, $cashier);

        if (!$success) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal mentransfer voucher ke saldo kartu.',
            ], 500);
        }

        $user->refresh();
        $rewardNum = $voucher->getRewardNumericValue();

        return response()->json([
            'success'           => true,
            'message'           => "Alhamdulillah! Voucher {$voucher->voucher_code} senilai Rp " . number_format($rewardNum, 0, ',', '.') . " berhasil dimasukkan ke Saldo Kartu RFID Presensi milik {$user->name}!",
            'new_balance'       => (float) $user->coop_balance,
            'formatted_balance' => 'Rp ' . number_format($user->coop_balance, 0, ',', '.'),
            'customer'          => [
                'id'             => $user->id,
                'name'           => $user->name,
                'nip'            => $user->nip ?: '-',
                'coop_balance'   => (float) $user->coop_balance,
                'formatted_balance' => 'Rp ' . number_format($user->coop_balance, 0, ',', '.'),
            ],
        ]);
    }

    /**
     * Proses Transaksi Belanja POS Koperasi (Checkout Keranjang).
     */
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
            $transactionCode = $receipt['transaction_code'];

            return redirect()->route('koperasi.pos')
                ->with('success', "Transaksi {$transactionCode} berhasil! Struk siap dicetak.")
                ->with('lastReceipt', $receipt);
        } catch (\DomainException $e) {
            return redirect()->back()->with('error', $e->getMessage());
        } catch (\Exception $e) {
            return redirect()->back()->with('error', 'Terjadi kesalahan saat memproses transaksi: ' . $e->getMessage());
        }
    }

    /**
     * Backward-compatibility quick redeem method (langsung tukar voucher penuh tanpa keranjang barang).
     */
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
        } catch (\DomainException $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }

        $cashier = auth()->user();
        $storeInfo = $this->storeInfo();

        $receipt = [
            'transaction_code' => $voucher->transaction_code,
            'voucher_code'     => $voucher->voucher_code,
            'date_time'        => Carbon::now()->locale('id')->isoFormat('D MMM YY, HH:mm'),
            'cashier_name'     => $cashier->name,
            'customer_name'    => $voucher->user?->name ?: 'Pegawai',
            'customer_nip'     => $voucher->user?->nip ?: '-',
            'customer_divisi'  => $voucher->user?->divisi ?: '-',
            'items'            => [
                ['name' => $voucher->items_summary, 'qty' => 1, 'price' => (float) $voucher->transaction_amount, 'subtotal' => (float) $voucher->transaction_amount],
            ],
            'total_gross'      => (float) $voucher->transaction_amount,
            'voucher_amount'   => (float) $voucher->discount_amount,
            'payable_amount'   => max(0.0, (float) $voucher->transaction_amount - (float) $voucher->discount_amount),
            'rfid_paid_amount' => 0,
            'cash_paid_amount' => (float) $voucher->paid_amount,
            'change_amount'    => (float) $voucher->change_amount,
            'store_name'       => $storeInfo['name'],
            'store_address'    => $storeInfo['address'],
            'store_phone'      => $storeInfo['phone'],
            'receipt_footer'   => $storeInfo['receipt_footer'],
        ];

        return redirect()->route('koperasi.pos')
            ->with('success', "Transaksi {$voucher->transaction_code} berhasil! Voucher {$voucher->voucher_code} telah ditukarkan.")
            ->with('lastReceipt', $receipt);
    }

    /**
     * Batalkan / Void transaksi penukaran kasir.
     */
    public function cancel(Request $request, $id, PosCheckoutService $checkoutService)
    {
        try {
            $trx = $checkoutService->voidTransaction((int) $id, auth()->user(), $request->input('void_reason'));
            return redirect()->back()->with('success', "Transaksi {$trx->transaction_code} berhasil dibatalkan (Void). Saldo & status voucher telah dikembalikan.");
        } catch (\DomainException $e) {
            return redirect()->back()->with('error', $e->getMessage());
        } catch (\Exception $e) {
            return redirect()->back()->with('error', 'Gagal membatalkan transaksi: ' . $e->getMessage());
        }
    }

    /**
     * Halaman Riwayat Transaksi POS.
     */
    public function history(Request $request)
    {
        $startDate = $request->query('start_date', Carbon::today()->startOfMonth()->format('Y-m-d'));
        $endDate = $request->query('end_date', Carbon::today()->endOfMonth()->format('Y-m-d'));
        $search = $request->query('search');

        $query = CoopTransaction::with(['customer', 'member', 'cashier', 'voucher'])
            ->whereBetween('created_at', [
                Carbon::parse($startDate)->startOfDay(),
                Carbon::parse($endDate)->endOfDay(),
            ])
            ->orderByDesc('created_at');

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('transaction_code', 'like', "%{$search}%")
                  ->orWhereHas('customer', function ($uq) use ($search) {
                      $uq->where('name', 'like', "%{$search}%")
                         ->orWhere('nip', 'like', "%{$search}%")
                         ->orWhere('rfid_uid', 'like', "%{$search}%");
                  })
                  ->orWhereHas('member', function ($mq) use ($search) {
                      $mq->where('name', 'like', "%{$search}%")
                         ->orWhere('member_code', 'like', "%{$search}%")
                         ->orWhere('rfid_uid', 'like', "%{$search}%");
                  });
            });
        }

        $totalTransactions = (clone $query)->count();
        $totalSales = (clone $query)->sum('total_amount');
        $totalVouchers = (clone $query)->sum('voucher_amount');
        $totalRfid = (clone $query)->sum('rfid_paid_amount');

        $transactions = $query->paginate(20)->withQueryString();

        $transactions->getCollection()->transform(function ($t) {
            return [
                'id'               => $t->id,
                'transaction_code' => $t->transaction_code,
                'voucher_code'     => $t->voucher?->voucher_code,
                'customer_name'    => $t->customer?->name ?? $t->member?->name ?? 'Pelanggan Umum',
                'customer_nip'     => $t->customer?->nip ?? $t->member?->member_code ?? '-',
                'customer_divisi'  => $t->customer?->divisi ?? $t->member?->type_label ?? '-',
                'payment_method'   => $t->payment_method,
                'total_amount'     => (float) $t->total_amount,
                'discount_amount'  => (float) $t->discount_amount,
                'voucher_amount'   => (float) $t->voucher_amount,
                'rfid_paid_amount' => (float) $t->rfid_paid_amount,
                'cash_paid_amount' => (float) $t->cash_paid_amount,
                'change_amount'    => (float) $t->change_amount,
                'bon_amount'       => (float) $t->bon_amount,
                'bon_paid_amount'  => (float) $t->bon_paid_amount,
                'bon_status'       => $t->bon_status,
                'items'            => $t->items,
                'created_at'       => $t->created_at->locale('id')->isoFormat('D MMM YY, HH:mm'),
                'cashier_name'     => $t->cashier?->name ?: 'Kasir',
            ];
        });

        return Inertia::render('Koperasi/POS/History', [
            'transactions' => $transactions,
            'summary'      => [
                'total_transactions' => $totalTransactions,
                'total_sales'        => (float) $totalSales,
                'total_vouchers'     => (float) $totalVouchers,
                'total_rfid'         => (float) $totalRfid,
            ],
            'filters'      => [
                'start_date' => $startDate,
                'end_date'   => $endDate,
                'search'     => $search,
            ],
            'storeInfo'    => $this->storeInfo(),
            'cashier'      => auth()->user(),
        ]);
    }

    /**
     * Manajemen Katalog Produk Koperasi Sekolah.
     */
    public function products(Request $request)
    {
        $search = $request->query('search');
        $category = $request->query('category');

        $query = CoopProduct::orderBy('category')->orderBy('name');

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('barcode', 'like', "%{$search}%");
            });
        }

        if ($category) {
            $query->where('category', $category);
        }

        $products = $query->paginate(20)->withQueryString();
        $categories = CoopProduct::distinct()->pluck('category')->filter()->values();
        $catalogProducts = CoopProduct::orderBy('name')->get(['id', 'name', 'barcode', 'category', 'price', 'cost_price', 'stock', 'unit']);

        return Inertia::render('Koperasi/POS/Products', [
            'products'        => $products,
            'categories'      => $categories,
            'catalogProducts' => $catalogProducts,
            'filters'         => ['search' => $search, 'category' => $category],
            'cashier'         => auth()->user(),
        ]);
    }

    /**
     * Tambah / Edit Produk Koperasi.
     */
    public function storeProduct(Request $request)
    {
        $barcode = trim((string) $request->input('barcode', '')) ?: null;
        $request->merge(['barcode' => $barcode]);

        $request->validate([
            'id'         => 'nullable|exists:coop_products,id',
            'name'       => 'required|string|max:255',
            'barcode'    => [
                'nullable',
                'string',
                'max:100',
                Rule::unique('coop_products', 'barcode')->ignore($request->id),
            ],
            'category'   => 'required|string|max:100',
            'price'      => 'required|numeric|min:0',
            'cost_price' => 'nullable|numeric|min:0',
            'stock'      => 'required|integer|min:0',
            'unit'       => 'nullable|string|max:50',
        ], [
            'barcode.unique' => 'Barcode / SKU sudah terdaftar pada produk lain di katalog.',
        ]);

        CoopProduct::updateOrCreate(
            ['id' => $request->id],
            [
                'name'       => trim((string) $request->name),
                'barcode'    => $barcode,
                'category'   => trim((string) $request->category),
                'price'      => $request->price,
                'cost_price' => $request->cost_price ?: 0,
                'stock'      => $request->stock,
                'unit'       => $request->unit ?: 'Pcs',
                'is_active'  => true,
            ]
        );

        return redirect()->back()->with('success', 'Produk koperasi berhasil disimpan.');
    }

    /**
     * Hapus Produk Koperasi.
     */
    public function destroyProduct(CoopProduct $product)
    {
        $name = $product->name;
        $product->delete();

        return redirect()->back()->with('success', "Produk {$name} berhasil dihapus.");
    }

    /**
     * Halaman Pengaturan Identitas Koperasi.
     */
    public function settings()
    {
        return Inertia::render('Koperasi/POS/Settings', [
            'storeInfo' => $this->storeInfo(),
        ]);
    }

    /**
     * Simpan Pengaturan Identitas Koperasi.
     */
    public function updateSettings(Request $request)
    {
        $validated = $request->validate([
            'name'           => 'required|string|max:150',
            'tagline'        => 'nullable|string|max:255',
            'address'        => 'required|string|max:500',
            'phone'          => 'nullable|string|max:50',
            'receipt_footer' => 'nullable|string|max:500',
        ]);

        $map = [
            'koperasi_name'           => $validated['name'],
            'koperasi_tagline'        => $validated['tagline'] ?? '',
            'koperasi_address'        => $validated['address'],
            'koperasi_phone'          => $validated['phone'] ?? '',
            'koperasi_receipt_footer' => $validated['receipt_footer'] ?? '',
        ];

        foreach ($map as $key => $value) {
            Setting::updateOrCreate(['key' => $key], ['value' => $value]);
        }

        return redirect()->back()->with('success', 'Identitas Koperasi berhasil diperbarui.');
    }

    /**
     * Download template Excel untuk impor katalog barang.
     */
    public function exportTemplate()
    {
        return Excel::download(new CoopProductTemplateExport, 'Template_Katalog_Barang_Koperasi_SDAM.xlsx');
    }

    /**
     * Impor massal katalog barang dari file Excel.
     */
    public function importProducts(Request $request)
    {
        $request->validate([
            'file' => 'required|file|mimes:xlsx,xls,csv|max:10240',
        ]);

        $import = new CoopProductImport();
        Excel::import($import, $request->file('file'));

        return redirect()->back()->with('success', "Alhamdulillah! Berhasil mengimpor {$import->importedCount} produk baru dan memperbarui {$import->updatedCount} produk koperasi.");
    }

    /**
     * Unduh Laporan Penjualan Bulanan Koperasi (Excel).
     */
    public function exportMonthlySales(Request $request)
    {
        $period = $request->query('period', Carbon::today()->format('Y-m'));
        $filename = "Laporan_Penjualan_Koperasi_SDAM_{$period}.xlsx";

        return Excel::download(new CoopMonthlySalesReport($period), $filename);
    }

    /**
     * Unduh Laporan Stock Opname Koperasi (Excel).
     */
    public function exportStockOpname()
    {
        $dateStr = Carbon::today()->format('Ymd');
        $filename = "Laporan_Stock_Opname_Koperasi_SDAM_{$dateStr}.xlsx";

        return Excel::download(new CoopStockOpnameReport(), $filename);
    }

    /**
     * Dashboard Monitoring & Stock Opname Koperasi.
     */
    public function stockOpname(Request $request)
    {
        $allProducts = CoopProduct::where('is_active', true)->get();

        // 1. Metrik Keseluruhan (Ringkasan Eksekutif)
        $totalProducts = $allProducts->count();
        $totalUnits = (int) $allProducts->sum('stock');
        $totalCostValuation = (float) $allProducts->sum(fn($p) => $p->cost_price * $p->stock);
        $totalPotentialRevenue = (float) $allProducts->sum(fn($p) => $p->price * $p->stock);
        $potentialProfit = max(0, $totalPotentialRevenue - $totalCostValuation);

        $outOfStockCount = $allProducts->where('stock', '<=', 0)->count();
        $lowStockCount = $allProducts->filter(fn($p) => $p->stock > 0 && $p->stock <= 10)->count();
        $safeStockCount = $allProducts->where('stock', '>', 10)->count();

        // 2. Breakdown per Kategori
        $categoryBreakdown = $allProducts->groupBy('category')->map(function ($items, $category) {
            $stockCount = (int) $items->sum('stock');
            $costVal = (float) $items->sum(fn($p) => $p->cost_price * $p->stock);
            $sellVal = (float) $items->sum(fn($p) => $p->price * $p->stock);
            $outOfStock = $items->where('stock', '<=', 0)->count();
            $lowStock = $items->filter(fn($p) => $p->stock > 0 && $p->stock <= 10)->count();

            return [
                'category'       => $category,
                'items_count'    => $items->count(),
                'total_stock'    => $stockCount,
                'cost_valuation' => $costVal,
                'sell_valuation' => $sellVal,
                'out_of_stock'   => $outOfStock,
                'low_stock'      => $lowStock,
            ];
        })->values();

        // 3. Filter & Pencarian Daftar Produk untuk Stock Opname
        $query = CoopProduct::where('is_active', true);

        if ($request->filled('search')) {
            $q = trim($request->search);
            $query->where(function ($sq) use ($q) {
                $sq->where('name', 'like', "%{$q}%")
                   ->orWhere('barcode', 'like', "%{$q}%");
            });
        }

        if ($request->filled('category') && $request->category !== 'Semua') {
            $query->where('category', $request->category);
        }

        if ($request->filled('status')) {
            if ($request->status === 'out_of_stock') {
                $query->where('stock', '<=', 0);
            } elseif ($request->status === 'low_stock') {
                $query->where('stock', '>', 0)->where('stock', '<=', 10);
            } elseif ($request->status === 'safe') {
                $query->where('stock', '>', 10);
            }
        }

        // Sorting
        $sort = $request->query('sort', 'stock_asc');
        if ($sort === 'stock_desc') {
            $query->orderByDesc('stock');
        } elseif ($sort === 'stock_asc') {
            $query->orderBy('stock')->orderBy('name');
        } elseif ($sort === 'valuation_desc') {
            $query->orderByRaw('(cost_price * stock) DESC');
        } elseif ($sort === 'name_asc') {
            $query->orderBy('name');
        } else {
            $query->orderBy('stock')->orderBy('name');
        }

        $products = $query->paginate(25)->withQueryString()->through(function ($p) {
            return [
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
            ];
        });

        // 4. Riwayat Penyesuaian Stok Terakhir (Audit Logs)
        $recentLogs = CoopStockLog::with(['product', 'staff'])
            ->latest()
            ->limit(15)
            ->get()
            ->map(function ($log) {
                return [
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
                ];
            });

        $restockLogs = CoopStockLog::with(['product', 'staff'])
            ->where('type', 'restock')
            ->latest()
            ->limit(30)
            ->get()
            ->map(function ($log) {
                $qtyAdded = max(0, (int) $log->difference);
                return [
                    'id'           => $log->id,
                    'product_name' => $log->product?->name ?: 'Produk Dihapus',
                    'barcode'      => $log->product?->barcode ?: '-',
                    'unit'         => $log->product?->unit ?: 'Pcs',
                    'staff_name'   => $log->staff?->name ?: 'Sistem',
                    'stock_before' => $log->stock_before,
                    'stock_after'  => $log->stock_after,
                    'difference'   => $log->difference,
                    'total_cost'   => $qtyAdded * (float) ($log->product?->cost_price ?? 0),
                    'notes'        => $log->notes,
                    'created_at'   => $log->created_at->format('d/m/Y H:i'),
                ];
            });

        $categories = CoopProduct::where('is_active', true)->distinct()->pluck('category')->sort()->values();

        return Inertia::render('Koperasi/POS/StockOpname', [
            'metrics' => [
                'total_products'          => $totalProducts,
                'total_units'             => $totalUnits,
                'total_cost_valuation'    => $totalCostValuation,
                'total_potential_revenue' => $totalPotentialRevenue,
                'potential_profit'        => $potentialProfit,
                'out_of_stock_count'      => $outOfStockCount,
                'low_stock_count'         => $lowStockCount,
                'safe_stock_count'        => $safeStockCount,
            ],
            'categoryBreakdown' => $categoryBreakdown,
            'products'          => $products,
            'recentLogs'        => $recentLogs,
            'restockLogs'       => $restockLogs,
            'categories'        => $categories,
            'filters'           => [
                'search'   => $request->search ?? '',
                'category' => $request->category ?? '',
                'status'   => $request->status ?? 'all',
                'sort'     => $sort,
            ],
        ]);
    }

    /**
     * Penyesuaian stok produk (Stock Adjustment).
     */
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
        $difference = $newStock - $previousStock;

        // Update stok produk
        $product->update(['stock' => $newStock]);

        // Catat ke log audit
        CoopStockLog::create([
            'coop_product_id' => $product->id,
            'user_id'         => auth()->id(),
            'type'            => $request->type,
            'stock_before'    => $previousStock,
            'stock_after'     => $newStock,
            'difference'      => $difference,
            'notes'           => $request->notes ?: 'Penyesuaian stok manual',
        ]);

        return redirect()->back()->with('success', "Stok {$product->name} berhasil disesuaikan dari {$previousStock} menjadi {$newStock} {$product->unit}.");
    }

    /**
     * Batch simpan hasil hitung fisik opname cepat.
     */
    public function quickBatchOpname(Request $request)
    {
        $request->validate([
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|exists:coop_products,id',
            'items.*.physical_stock' => 'required|integer|min:0',
            'notes' => 'nullable|string|max:255',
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

        return redirect()->back()->with('success', "Alhamdulillah! Sebanyak {$updatedCount} barang berhasil disesuaikan stok fisiknya.");
    }
}
