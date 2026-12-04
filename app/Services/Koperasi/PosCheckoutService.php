<?php

namespace App\Services\Koperasi;

use App\Models\CoopBonPayment;
use App\Models\CoopDiscount;
use App\Models\CoopMember;
use App\Models\CoopProduct;
use App\Models\CoopTransaction;
use App\Models\HabitVoucher;
use App\Models\User;
use Carbon\Carbon;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PosCheckoutService
{
    /**
     * Proses checkout POS secara atomik dengan DB::transaction dan lockForUpdate
     * pada produk, pelanggan, dan voucher. Harga, nama, dan subtotal item
     * diambil dari database, bukan dari request.
     *
     * @throws DomainException
     */
    public function checkout(array $payload, User $cashier, array $storeInfo): array
    {
        return DB::transaction(function () use ($payload, $cashier, $storeInfo) {
            $rawItems = $payload['items'] ?? [];
            $productIds = collect($rawItems)
                ->pluck('id')
                ->filter(fn ($id) => $id !== null && $id !== '')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->sort()
                ->values();

            if ($productIds->isEmpty()) {
                throw new DomainException('Semua item checkout wajib berasal dari katalog produk.');
            }

            $productsMap = CoopProduct::whereIn('id', $productIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            // Bangun ulang item dari data database dan validasi stok
            $requestedQtyByProduct = [];
            $items = [];
            $totalGross = 0.0;

            foreach ($rawItems as $rawItem) {
                $pid = isset($rawItem['id']) ? (int) $rawItem['id'] : 0;
                $qty = max(1, (int) ($rawItem['qty'] ?? 1));
                $product = $productsMap->get($pid);

                if (!$product) {
                    throw new DomainException('Produk tidak ditemukan di katalog.');
                }

                $requestedQtyByProduct[$pid] = ($requestedQtyByProduct[$pid] ?? 0) + $qty;
                if ($product->stock < $requestedQtyByProduct[$pid]) {
                    throw new DomainException("Stok {$product->name} tidak mencukupi (tersedia: {$product->stock}, diminta: {$requestedQtyByProduct[$pid]}).");
                }

                $unitPrice = (float) $product->price;
                $subtotal = $unitPrice * $qty;
                $totalGross += $subtotal;

                $items[] = [
                    'id'         => $product->id,
                    'name'       => $product->name,
                    'price'      => $unitPrice,
                    'qty'        => $qty,
                    'subtotal'   => $subtotal,
                    'cost_price' => (float) ($product->cost_price ?? 0),
                ];
            }

            $productCategoryMap = $productsMap->mapWithKeys(fn ($p) => [$p->id => $p->category])->all();

            // Lock pelanggan jika dipilih
            $customerType = $payload['customer_type'] ?? 'user';
            $customer = null;
            if (!empty($payload['customer_id'])) {
                $customerId = (int) $payload['customer_id'];
                $customer = $customerType === 'member'
                    ? CoopMember::where('id', $customerId)->lockForUpdate()->first()
                    : User::nonAdmin()->where('id', $customerId)->lockForUpdate()->first();

                if (!$customer) {
                    throw new DomainException('Data pelanggan tidak ditemukan.');
                }
            }

            $memberSubType = $customer instanceof CoopMember
                ? $customer->type
                : ($customer instanceof User ? 'pegawai' : null);

            // Hitung Diskon Promo secara server-side dari item & kategori DB
            $appliedDiscount = null;
            $discountAmount = 0.0;
            if (empty($payload['skip_discount'])) {
                if (!empty($payload['discount_id'])) {
                    $candidate = CoopDiscount::activeOn()->find((int) $payload['discount_id']);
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

            // Validasi & lock Voucher Habit jika digunakan
            $voucher = null;
            $voucherAmount = 0.0;
            $vCode = trim((string) ($payload['voucher_code'] ?? ''));
            if ($vCode !== '') {
                $voucher = HabitVoucher::where('voucher_code', $vCode)->lockForUpdate()->first();
                if (!$voucher) {
                    throw new DomainException("Kode voucher {$vCode} tidak ditemukan.");
                }
                if ($voucher->isRedeemed()) {
                    throw new DomainException("Voucher {$vCode} sudah pernah digunakan.");
                }
                if ($voucher->isExpired()) {
                    throw new DomainException("Voucher {$vCode} sudah kedaluwarsa.");
                }
                if (!$customer || !($customer instanceof User) || (int) $voucher->user_id !== (int) $customer->id) {
                    throw new DomainException("Voucher {$vCode} hanya dapat digunakan oleh pemilik voucher yang bersangkutan.");
                }

                $voucherAmount = min($voucher->getRewardNumericValue(), $payableAfterDiscount);
            }

            $payableAfterVoucher = max(0.0, $payableAfterDiscount - $voucherAmount);

            $paymentMethod = $payload['payment_method'];
            $rfidPaidAmount = 0.0;
            $cashPaidAmount = 0.0;
            $changeAmount = 0.0;
            $bonAmount = 0.0;
            $bonStatus = null;

            if ($paymentMethod === 'bon') {
                if (!$customer) {
                    throw new DomainException('Pegawai atau Member wajib dipilih untuk transaksi BON / Kasbon.');
                }

                $bonLimit = $customer instanceof CoopMember
                    ? (float) $customer->bon_limit
                    : (float) ($customer->coop_bon_limit ?? 0);

                if ($bonLimit > 0) {
                    $ownerCol = $customer instanceof CoopMember ? 'member_id' : 'user_id';
                    $currentBon = (float) CoopTransaction::where($ownerCol, $customer->id)
                        ->whereIn('bon_status', ['unpaid', 'partial'])
                        ->sum(DB::raw('bon_amount - bon_paid_amount'));

                    if (($currentBon + $payableAfterVoucher) > $bonLimit) {
                        throw new DomainException("Transaksi melebihi batas BON {$customer->name} (Limit: Rp " . number_format($bonLimit, 0, ',', '.') . ').');
                    }
                }

                $bonAmount = $payableAfterVoucher;
                $bonStatus = $bonAmount > 0 ? 'unpaid' : 'paid';
            } elseif ($paymentMethod === 'rfid_card') {
                if (!$customer) {
                    throw new DomainException('Kartu RFID pegawai / data pelanggan wajib terdeteksi untuk pembayaran kartu RFID.');
                }
                if ((float) $customer->coop_balance < $payableAfterVoucher) {
                    throw new DomainException("Saldo Kartu RFID {$customer->name} (Rp " . number_format((float) $customer->coop_balance, 0, ',', '.') . ') tidak mencukupi untuk tagihan Rp ' . number_format($payableAfterVoucher, 0, ',', '.') . '. Silakan pilih metode Split atau Tunai.');
                }
                $rfidPaidAmount = $payableAfterVoucher;
            } elseif ($paymentMethod === 'voucher') {
                if ($voucherAmount < $payableAfterDiscount) {
                    throw new DomainException('Voucher tidak mencukupi untuk pembayaran penuh. Silakan pilih metode Tunai atau Kartu RFID.');
                }
            } elseif ($paymentMethod === 'split') {
                if (!$customer) {
                    throw new DomainException('Data pelanggan kartu RFID wajib dipilih untuk metode split.');
                }
                $rfidPaidAmount = min((float) $customer->coop_balance, $payableAfterVoucher);
                $remainingToPay = max(0.0, $payableAfterVoucher - $rfidPaidAmount);
                $cashReceived = isset($payload['cash_paid']) && $payload['cash_paid'] !== null
                    ? (float) $payload['cash_paid']
                    : $remainingToPay;

                if ($cashReceived < $remainingToPay) {
                    throw new DomainException('Uang tunai kurang. Sisa tagihan setelah saldo RFID adalah Rp ' . number_format($remainingToPay, 0, ',', '.') . '.');
                }
                $cashPaidAmount = $cashReceived;
                $changeAmount = max(0.0, $cashReceived - $remainingToPay);
            } else {
                $cashReceived = isset($payload['cash_paid']) && $payload['cash_paid'] !== null
                    ? (float) $payload['cash_paid']
                    : $payableAfterVoucher;

                if ($cashReceived < $payableAfterVoucher && $paymentMethod === 'cash') {
                    throw new DomainException('Uang tunai yang diterima (Rp ' . number_format($cashReceived, 0, ',', '.') . ') kurang dari total tagihan (Rp ' . number_format($payableAfterVoucher, 0, ',', '.') . ').');
                }
                $cashPaidAmount = $cashReceived;
                $changeAmount = max(0.0, $cashReceived - $payableAfterVoucher);
            }

            $transactionCode = 'WRG-' . Carbon::now()->format('Ymd') . '-' . strtoupper(Str::random(4));

            $transaction = CoopTransaction::create([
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
                'notes'            => $payload['notes'] ?? null,
            ]);

            if ($rfidPaidAmount > 0 && $customer) {
                $customer->deductCoopBalance(
                    $rfidPaidAmount,
                    'pos_purchase',
                    $transactionCode,
                    "Pembelian di Koperasi Rabbani ({$transactionCode})",
                    $cashier
                );
            }

            if ($voucher && $voucherAmount > 0) {
                $voucher->update([
                    'status'             => 'claimed',
                    'claimed_at'         => now(),
                    'redeemed_by'        => $cashier->id,
                    'redemption_notes'   => "Digunakan pada transaksi {$transactionCode}",
                    'transaction_code'   => $transactionCode,
                    'transaction_amount' => $totalGross,
                    'used_amount'        => $voucherAmount,
                    'discount_amount'    => $voucherAmount,
                ]);
            }

            foreach ($requestedQtyByProduct as $pid => $totalQty) {
                $productsMap->get($pid)->decrement('stock', $totalQty);
            }

            $receipt = [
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
            ];

            return [
                'transaction' => $transaction,
                'receipt'     => $receipt,
            ];
        });
    }

    /**
     * Quick redeem voucher secara atomik dengan lockForUpdate.
     *
     * @throws DomainException
     */
    public function redeemVoucher(array $payload, User $cashier): HabitVoucher
    {
        return DB::transaction(function () use ($payload, $cashier) {
            $voucher = HabitVoucher::with('user')
                ->where('id', (int) $payload['voucher_id'])
                ->lockForUpdate()
                ->firstOrFail();

            if ($voucher->isRedeemed()) {
                throw new DomainException("Voucher {$voucher->voucher_code} sudah pernah digunakan.");
            }

            if ($voucher->isExpired()) {
                throw new DomainException("Voucher {$voucher->voucher_code} sudah kedaluwarsa.");
            }

            $voucherValue = $voucher->getRewardNumericValue();
            $transactionAmount = (float) (!empty($payload['transaction_amount']) ? $payload['transaction_amount'] : $voucherValue);
            $discountAmount = min($voucherValue, $transactionAmount);
            $payableAmount = max(0, $transactionAmount - $discountAmount);
            $paidAmount = (float) ($payload['paid_amount'] ?? $payableAmount);
            $changeAmount = max(0, $paidAmount - $payableAmount);

            $transactionCode = 'WRG-VCR-' . Carbon::now()->format('Ymd') . '-' . strtoupper(Str::random(4));
            $itemsSummary = !empty($payload['items_summary']) ? $payload['items_summary'] : ('Penukaran ' . $voucher->reward_value);
            $notes = !empty($payload['notes']) ? $payload['notes'] : 'Ditukarkan di Koperasi Sekolah';

            CoopTransaction::create([
                'transaction_code' => $transactionCode,
                'cashier_id'       => $cashier->id,
                'user_id'          => $voucher->user_id,
                'voucher_id'       => $voucher->id,
                'payment_method'   => $payableAmount > 0 ? 'split' : 'voucher',
                'total_amount'     => $transactionAmount,
                'discount_amount'  => 0,
                'voucher_amount'   => $discountAmount,
                'rfid_paid_amount' => 0,
                'cash_paid_amount' => $paidAmount,
                'change_amount'    => $changeAmount,
                'bon_amount'       => 0,
                'bon_paid_amount'  => 0,
                'items'            => [
                    [
                        'id'         => null,
                        'name'       => $itemsSummary,
                        'qty'        => 1,
                        'price'      => $transactionAmount,
                        'subtotal'   => $transactionAmount,
                        'cost_price' => 0,
                    ],
                ],
                'notes'            => $notes,
            ]);

            $voucher->update([
                'status'             => 'claimed',
                'claimed_at'         => now(),
                'redeemed_by'        => $cashier->id,
                'redemption_notes'   => $notes,
                'transaction_code'   => $transactionCode,
                'transaction_amount' => $transactionAmount,
                'used_amount'        => $discountAmount,
                'discount_amount'    => $discountAmount,
                'paid_amount'        => $paidAmount,
                'change_amount'      => $changeAmount,
                'items_summary'      => $itemsSummary,
            ]);

            return $voucher;
        });
    }

    /**
     * Void transaksi POS secara atomik (soft-void dengan jejak audit, tanpa hard delete).
     *
     * @throws DomainException
     */
    public function voidTransaction(int $id, User $actor, ?string $reason = null): CoopTransaction
    {
        return DB::transaction(function () use ($id, $actor, $reason) {
            $trx = CoopTransaction::withVoided()
                ->with(['customer', 'member', 'voucher', 'bonPayments'])
                ->where('id', $id)
                ->lockForUpdate()
                ->first();

            if (!$trx) {
                throw new DomainException('Data transaksi tidak ditemukan.', 404);
            }

            if ($trx->isVoided()) {
                throw new DomainException("Transaksi {$trx->transaction_code} sudah pernah dibatalkan (Void).", 422);
            }

            $owner = $trx->member_id
                ? CoopMember::where('id', $trx->member_id)->lockForUpdate()->first()
                : ($trx->user_id ? User::where('id', $trx->user_id)->lockForUpdate()->first() : null);

            // 1. Kembalikan saldo RFID dari pembayaran transaksi awal
            if ($trx->rfid_paid_amount > 0 && $owner) {
                $owner->addCoopBalance(
                    (float) $trx->rfid_paid_amount,
                    'refund',
                    $trx->transaction_code,
                    "Pengembalian saldo (Void transaksi {$trx->transaction_code})",
                    $actor
                );
            }

            // 2. Jika transaksi BON sudah pernah dicicil, catat pengembalian & kembalikan saldo RFID bila ada
            foreach ($trx->bonPayments->where('amount', '>', 0) as $payment) {
                if ($payment->payment_method === 'rfid_card' && $owner) {
                    $owner->addCoopBalance(
                        (float) $payment->amount,
                        'refund',
                        $trx->transaction_code,
                        "Pengembalian cicilan BON (Void {$trx->transaction_code})",
                        $actor
                    );
                }

                CoopBonPayment::create([
                    'transaction_id' => $trx->id,
                    'user_id'        => $trx->user_id,
                    'member_id'      => $trx->member_id,
                    'amount'         => -(float) $payment->amount,
                    'payment_method' => $payment->payment_method,
                    'notes'          => "Pengembalian cicilan BON (Void {$trx->transaction_code})",
                    'operator_id'    => $actor->id,
                    'paid_at'        => now(),
                ]);
            }

            // 3. Kembalikan status voucher tanpa menyusutkan nominal aslinya
            if ($trx->voucher) {
                $lockedVoucher = HabitVoucher::where('id', $trx->voucher->id)->lockForUpdate()->first();
                if ($lockedVoucher) {
                    $fullNominal = $lockedVoucher->getRewardNumericValue();
                    $lockedVoucher->update([
                        'status'             => 'active',
                        'claimed_at'         => null,
                        'redeemed_by'        => null,
                        'redemption_notes'   => null,
                        'transaction_code'   => null,
                        'transaction_amount' => 0,
                        'used_amount'        => 0,
                        'discount_amount'    => $fullNominal,
                        'paid_amount'        => 0,
                        'change_amount'      => 0,
                    ]);
                }
            }

            // 4. Kembalikan stok produk
            if (is_array($trx->items)) {
                foreach ($trx->items as $it) {
                    if (!empty($it['id'])) {
                        CoopProduct::where('id', (int) $it['id'])->increment('stock', (int) ($it['qty'] ?? 0));
                    }
                }
            }

            // 5. Tandai void tanpa menghapus row transaksi atau riwayat cicilan
            $trx->update([
                'voided_at'   => now(),
                'voided_by'   => $actor->id,
                'void_reason' => $reason ?: 'Dibatalkan oleh petugas koperasi',
            ]);

            return $trx;
        });
    }
}
