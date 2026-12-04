<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\HabitVoucher;
use App\Models\Setting;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class HabitVoucherController extends Controller
{
    /**
     * Ambil data voucher apresiasi habit pegawai untuk periode tertentu.
     */
    public function index(Request $request)
    {
        $user = Auth::user();
        $today = Carbon::today();
        $selectedPeriod = $request->query('period', $today->format('Y-m'));

        try {
            $periodDate = Carbon::parse($selectedPeriod . '-01');
        } catch (\Exception $e) {
            $periodDate = $today->copy()->startOfMonth();
            $selectedPeriod = $periodDate->format('Y-m');
        }

        $achievement = HabitVoucher::calculateUserAchievement($user, $selectedPeriod);
        $isCurrentMonth = ($today->format('Y-m') === $selectedPeriod);
        $daysRemaining = $isCurrentMonth ? max(0, $periodDate->daysInMonth - $today->day) : 0;

        $currentVoucher = HabitVoucher::with(['redeemer', 'generator'])
            ->where('user_id', $user->id)
            ->where('period', $selectedPeriod)
            ->first();

        $voucherHistory = HabitVoucher::with(['redeemer', 'generator'])
            ->where('user_id', $user->id)
            ->orderBy('period', 'desc')
            ->get();

        $availablePeriods = [];
        for ($m = 0; $m < 6; $m++) {
            $p = $today->copy()->subMonths($m);
            $availablePeriods[] = [
                'period' => $p->format('Y-m'),
                'label'  => $p->locale('id')->isoFormat('MMMM Y'),
            ];
        }

        return response()->json([
            'success' => true,
            'message' => 'Data voucher habit berhasil diambil.',
            'data' => [
                'selectedPeriod'     => $selectedPeriod,
                'periodName'         => $periodDate->locale('id')->isoFormat('MMMM Y'),
                'isCurrentMonth'     => $isCurrentMonth,
                'daysRemaining'      => $daysRemaining,
                'totalScore'         => $achievement['total_score'],
                'maxPossibleScore'   => $achievement['max_possible_score'],
                'achievedPercentage' => $achievement['achieved_percentage'],
                'targetPercentage'   => $achievement['target_percentage'],
                'targetScoreNeeded'  => $achievement['target_score_needed'],
                'pointsNeeded'       => $achievement['points_needed'],
                'percentageNeeded'   => $achievement['percentage_needed'],
                'isTargetReached'    => $achievement['is_target_reached'],
                'currentVoucher'     => $currentVoucher ? $this->formatVoucher($currentVoucher, includeDetails: true) : null,
                'voucherHistory'     => $voucherHistory->map(fn($v) => $this->formatVoucher($v)),
                'schoolSettings'     => [
                    'reward_title'       => Setting::get('voucher_reward_title', 'Voucher Apresiasi Target Habit'),
                    'reward_value'       => Setting::get('voucher_reward_value', 'Voucher Belanja Koperasi Sekolah Rp 50.000'),
                    'reward_description' => Setting::get('voucher_reward_description', 'Penghargaan resmi atas pencapaian dan kedisiplinan pembiasaan ibadah harian. Dapat ditukarkan langsung di Koperasi Sekolah.'),
                    'redeem_location'    => 'Koperasi Sekolah SD Muhammadiyah Al Mujahidin',
                    'terms'              => Setting::get('voucher_terms', "1. Voucher berhak diperoleh bagi seluruh pegawai yang memenuhi target habit yang ditetapkan oleh sekolah.\n2. Voucher diterbitkan secara resmi oleh Admin / Manajemen Sekolah.\n3. Voucher dapat ditukarkan langsung ke bagian Koperasi Sekolah dengan menunjukkan kode voucher atau kartu voucher ini kepada petugas koperasi.\n4. Voucher berlaku sesuai tanggal masa aktif yang tercantum pada kartu."),
                ],
                'availablePeriods'   => $availablePeriods,
                'userCoopBalance'    => (float) $user->coop_balance,
                'userRfidUid'        => $user->rfid_uid,
            ],
        ]);
    }

    /**
     * Klaim voucher di koperasi sekolah (khusus petugas koperasi / admin).
     */
    public function claim(HabitVoucher $voucher)
    {
        $user = Auth::user();

        if (!$user->canAccessKoperasiPos()) {
            return response()->json([
                'success' => false,
                'message' => 'Hanya petugas koperasi atau admin yang dapat mengonfirmasi penukaran voucher.',
            ], 403);
        }

        $result = DB::transaction(function () use ($voucher, $user) {
            $locked = HabitVoucher::where('id', $voucher->id)->lockForUpdate()->firstOrFail();

            if ($locked->isRedeemed()) {
                return [
                    'status'  => 422,
                    'success' => false,
                    'message' => 'Voucher ini sudah pernah ditukarkan di Koperasi Sekolah.',
                ];
            }

            if ($locked->isExpired()) {
                return [
                    'status'  => 422,
                    'success' => false,
                    'message' => 'Masa berlaku voucher ini telah berakhir.',
                ];
            }

            $locked->update([
                'status'           => 'claimed',
                'claimed_at'       => now(),
                'redeemed_by'      => $user->id,
                'redemption_notes' => 'Ditukarkan di Koperasi Sekolah',
            ]);

            return [
                'status'  => 200,
                'success' => true,
                'message' => 'Selamat! Voucher berhasil ditandai SUDAH DITUKARKAN di Koperasi Sekolah.',
                'data'    => $this->formatVoucher($locked->fresh(['redeemer', 'generator']), includeDetails: true),
            ];
        });

        return response()->json(
            array_filter([
                'success' => $result['success'],
                'message' => $result['message'],
                'data'    => $result['data'] ?? null,
            ], fn ($v) => $v !== null),
            $result['status']
        );
    }

    /**
     * Konversi voucher menjadi saldo kartu RFID.
     */
    public function convertToRfid(HabitVoucher $voucher)
    {
        $user = Auth::user();

        if ($voucher->user_id !== $user->id) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak berhak mentransfer voucher ini.',
            ], 403);
        }

        if ($voucher->isRedeemed()) {
            return response()->json([
                'success' => false,
                'message' => 'Voucher ini sudah pernah ditukarkan / dikonversi.',
            ], 422);
        }

        if ($voucher->isExpired()) {
            return response()->json([
                'success' => false,
                'message' => 'Voucher telah kedaluwarsa.',
            ], 422);
        }

        if (!$user->convertVoucherToBalance($voucher, $user)) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal mentransfer voucher ke saldo kartu.',
            ], 422);
        }

        $formattedAmount = 'Rp ' . number_format($voucher->getRewardNumericValue(), 0, ',', '.');
        $user->refresh();

        return response()->json([
            'success' => true,
            'message' => "Alhamdulillah! Voucher {$voucher->voucher_code} senilai {$formattedAmount} berhasil ditransfer menjadi Saldo Kartu RFID Presensi Anda. Saldo sekarang: Rp " . number_format($user->coop_balance, 0, ',', '.') . '.',
            'data'    => [
                'voucher'         => $this->formatVoucher($voucher->fresh(['redeemer', 'generator']), includeDetails: true),
                'userCoopBalance' => (float) $user->coop_balance,
            ],
        ]);
    }

    private function formatVoucher(HabitVoucher $v, bool $includeDetails = false): array
    {
        $data = [
            'id'                  => $v->id,
            'period'              => $v->period,
            'voucher_code'        => $v->voucher_code,
            'title'               => $v->title,
            'reward_title'        => $v->reward_title,
            'reward_value'        => $v->reward_value,
            'achieved_percentage' => $v->achieved_percentage,
            'target_percentage'   => $v->target_percentage,
            'status'              => $v->status,
            'is_redeemed'         => $v->isRedeemed(),
            'claimed_at'          => $v->claimed_at ? $v->claimed_at->format('d M Y, H:i') : null,
            'valid_until'         => $v->valid_until ? $v->valid_until->format('d M Y') : null,
        ];

        if ($includeDetails) {
            $data['description'] = $v->description;
            $data['redeemed_by_name'] = $v->redeemer?->name;
            $data['generated_at'] = $v->generated_at ? $v->generated_at->format('d M Y, H:i') : null;
            $data['is_expired'] = $v->isExpired();
        }

        return $data;
    }
}
