<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\HabitLog;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class KajianController extends Controller
{
    /**
     * Ambil catatan kajian (hadist & buku) pengguna per bulan/tahun.
     */
    public function index(Request $request)
    {
        $user = Auth::user();

        $selectedMonth = str_pad((string) $request->query('month', Carbon::now()->format('m')), 2, '0', STR_PAD_LEFT);
        $selectedYear = (int) $request->query('year', Carbon::now()->format('Y'));

        $startDate = Carbon::createFromDate($selectedYear, (int) $selectedMonth, 1)->startOfMonth();
        $endDate = $startDate->copy()->endOfMonth();

        $logs = HabitLog::with('habit:id,nama_habit')
            ->where('user_id', $user->id)
            ->whereBetween('tanggal', [$startDate, $endDate])
            ->whereHas('habit', fn($q) => $q->whereIn('template', ['hadist', 'buku']))
            ->whereNotNull('details')
            ->orderBy('tanggal', 'desc')
            ->get(['id', 'habit_id', 'tanggal', 'details']);

        $catatan = $logs->filter(function ($log) {
            if (!is_array($log->details)) {
                return false;
            }
            $isi = $log->details['isi'] ?? $log->details['catatan'] ?? '';
            return trim((string) $isi) !== '';
        })->values();

        return response()->json([
            'success' => true,
            'message' => 'Data catatan kajian berhasil diambil.',
            'data' => [
                'catatan'       => $catatan,
                'selectedMonth' => $selectedMonth,
                'selectedYear'  => $selectedYear,
            ],
        ]);
    }
}
