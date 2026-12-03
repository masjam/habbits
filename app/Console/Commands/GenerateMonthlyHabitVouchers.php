<?php

namespace App\Console\Commands;

use App\Models\HabitVoucher;
use App\Models\HabitVoucherLog;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class GenerateMonthlyHabitVouchers extends Command
{
    protected $signature = 'habits:generate-vouchers {--period= : Periode YYYY-MM (default bulan sebelumnya)}';

    protected $description = 'Terbitkan otomatis voucher reward habit untuk pegawai yang memenuhi target pada bulan sebelumnya';

    public function handle(): int
    {
        $period = $this->option('period')
            ?: Carbon::now('Asia/Jakarta')->subMonth()->format('Y-m');

        if (!preg_match('/^\d{4}-\d{2}$/', $period)) {
            $this->error("Format periode tidak valid: {$period}. Gunakan YYYY-MM.");
            return self::FAILURE;
        }

        $users = User::whereIn('id', User::getNonAdminUserIds())->get();
        $createdCount = 0;

        DB::transaction(function () use ($users, $period, &$createdCount) {
            foreach ($users as $user) {
                $voucher = HabitVoucher::generateForUser($user, $period);
                if ($voucher && $voucher->wasRecentlyCreated) {
                    $createdCount++;
                    HabitVoucherLog::create([
                        'habit_voucher_id' => $voucher->id,
                        'actor_id' => null,
                        'action' => 'generated',
                        'notes' => "Penerbitan otomatis terjadwal periode {$period}",
                        'meta' => ['nominal' => $voucher->getRewardNumericValue()],
                        'created_at' => now(),
                    ]);
                }
            }
        });

        $this->info("Selesai: {$createdCount} voucher baru diterbitkan untuk periode {$period}.");
        return self::SUCCESS;
    }
}
