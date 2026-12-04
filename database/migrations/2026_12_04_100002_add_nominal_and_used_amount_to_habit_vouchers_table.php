<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('habit_vouchers', function (Blueprint $table) {
            $table->decimal('nominal_amount', 12, 2)->default(0)->after('reward_value');
            $table->decimal('used_amount', 12, 2)->default(0)->after('discount_amount');
        });

        // Backfill data lama agar nilai nominal & terpakai tetap terjaga
        DB::table('habit_vouchers')->orderBy('id')->chunkById(200, function ($rows) {
            foreach ($rows as $row) {
                $parsedNominal = 0.0;
                if (preg_match('/(?:rp\.?|idr)\s*([\d\.,]+)/i', (string) ($row->reward_value ?? ''), $m)) {
                    $clean = preg_replace('/[^\d]/', '', $m[1]);
                    if (is_numeric($clean) && (float) $clean > 0) {
                        $parsedNominal = (float) $clean;
                    }
                }

                $discountAmount = (float) ($row->discount_amount ?? 0);
                if ($row->status === 'claimed') {
                    $nominal = $parsedNominal > 0 ? $parsedNominal : $discountAmount;
                    $used = $discountAmount;
                } else {
                    $nominal = $discountAmount > 0 ? $discountAmount : $parsedNominal;
                    $used = 0.0;
                }

                DB::table('habit_vouchers')->where('id', $row->id)->update([
                    'nominal_amount' => $nominal,
                    'used_amount'    => $used,
                ]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('habit_vouchers', function (Blueprint $table) {
            $table->dropColumn(['nominal_amount', 'used_amount']);
        });
    }
};
