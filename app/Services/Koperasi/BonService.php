<?php

namespace App\Services\Koperasi;

use App\Models\CoopBonPayment;
use App\Models\CoopMember;
use App\Models\CoopTransaction;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

class BonService
{
    /**
     * Catat pembayaran / cicilan satu transaksi BON secara atomik dengan lockForUpdate.
     *
     * @throws DomainException
     */
    public function payBon(CoopTransaction $transaction, array $validated, User $cashier): array
    {
        return DB::transaction(function () use ($transaction, $validated, $cashier) {
            $locked = CoopTransaction::where('id', $transaction->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (!in_array($locked->bon_status, ['unpaid', 'partial'], true)) {
                throw new DomainException('Transaksi BON ini sudah lunas.');
            }

            $remaining = max(0, (float) $locked->bon_amount - (float) $locked->bon_paid_amount);
            $payAmount = min((float) $validated['amount'], $remaining);
            if ($payAmount <= 0) {
                throw new DomainException('Transaksi BON ini sudah lunas.');
            }

            if ($validated['payment_method'] === 'rfid_card') {
                $owner = $locked->member_id
                    ? CoopMember::where('id', $locked->member_id)->lockForUpdate()->first()
                    : ($locked->user_id ? User::where('id', $locked->user_id)->lockForUpdate()->first() : null);

                if (!$owner || (float) $owner->coop_balance < $payAmount) {
                    throw new DomainException('Saldo Kartu RFID pelanggan tidak mencukupi untuk pelunasan BON.');
                }

                $owner->deductCoopBalance(
                    $payAmount,
                    'bon_payment',
                    $locked->transaction_code,
                    "Pelunasan BON {$locked->transaction_code}",
                    $cashier
                );
            }

            CoopBonPayment::create([
                'transaction_id' => $locked->id,
                'user_id'        => $locked->user_id,
                'member_id'      => $locked->member_id,
                'amount'         => $payAmount,
                'payment_method' => $validated['payment_method'],
                'notes'          => $validated['notes'] ?: 'Pembayaran BON Koperasi',
                'operator_id'    => $cashier->id,
                'paid_at'        => now(),
            ]);

            $newPaid = (float) $locked->bon_paid_amount + $payAmount;
            $locked->update([
                'bon_paid_amount' => $newPaid,
                'bon_status'      => $newPaid >= (float) $locked->bon_amount ? 'paid' : 'partial',
            ]);

            return [
                'transaction' => $locked->fresh(),
                'pay_amount'  => $payAmount,
            ];
        });
    }

    /**
     * Lunasi seluruh BON aktif milik satu pelanggan secara atomik dengan lockForUpdate.
     *
     * @throws DomainException
     */
    public function payBulkBon(array $validated, User $cashier): float
    {
        return DB::transaction(function () use ($validated, $cashier) {
            $column = $validated['customer_type'] === 'member' ? 'member_id' : 'user_id';
            $unpaidList = CoopTransaction::where($column, (int) $validated['customer_id'])
                ->whereIn('bon_status', ['unpaid', 'partial'])
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($unpaidList->isEmpty()) {
                throw new DomainException('Tidak ada BON aktif untuk pelanggan tersebut.');
            }

            $totalSettled = 0.0;

            foreach ($unpaidList as $trx) {
                $remaining = max(0, (float) $trx->bon_amount - (float) $trx->bon_paid_amount);
                if ($remaining <= 0) {
                    continue;
                }

                CoopBonPayment::create([
                    'transaction_id' => $trx->id,
                    'user_id'        => $trx->user_id,
                    'member_id'      => $trx->member_id,
                    'amount'         => $remaining,
                    'payment_method' => $validated['payment_method'],
                    'notes'          => $validated['notes'] ?: 'Pelunasan Sekaligus BON Koperasi',
                    'operator_id'    => $cashier->id,
                    'paid_at'        => now(),
                ]);

                $trx->update([
                    'bon_paid_amount' => $trx->bon_amount,
                    'bon_status'      => 'paid',
                ]);

                $totalSettled += $remaining;
            }

            if ($totalSettled <= 0) {
                throw new DomainException('Tidak ada BON aktif untuk pelanggan tersebut.');
            }

            return $totalSettled;
        });
    }
}
