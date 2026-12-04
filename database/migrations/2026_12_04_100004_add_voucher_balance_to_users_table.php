<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->decimal('voucher_balance', 12, 2)->default(0)->after('coop_balance');
        });

        // Backfill saldo voucher non-tunai untuk user yang masih memiliki saldo
        $netVoucherByUser = DB::table('coop_balance_logs')
            ->whereIn('type', ['voucher_conversion', 'voucher_conversion_reversal'])
            ->selectRaw('user_id, SUM(amount) as net_voucher')
            ->groupBy('user_id')
            ->pluck('net_voucher', 'user_id');

        DB::table('users')->where('coop_balance', '>', 0)->orderBy('id')->chunkById(200, function ($users) use ($netVoucherByUser) {
            foreach ($users as $u) {
                $netVoucher = max(0.0, (float) ($netVoucherByUser[$u->id] ?? 0));
                $voucherBal = min((float) $u->coop_balance, $netVoucher);
                if ($voucherBal > 0) {
                    DB::table('users')->where('id', $u->id)->update(['voucher_balance' => $voucherBal]);
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('voucher_balance');
        });
    }
};
