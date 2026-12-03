<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class HistoryController extends Controller
{
    public function index(Request $request)
    {
        $user = Auth::user();

        $query = DB::table('habit_logs')
            ->select(DB::raw('DATE(tanggal) as tanggal'), DB::raw('SUM(skor_diperoleh) as total_skor'))
            ->where('user_id', $user->id);

        if ($request->filled('month')) {
            try {
                $month = Carbon::parse($request->input('month') . '-01');
                $query->whereBetween('tanggal', [
                    $month->copy()->startOfMonth()->format('Y-m-d'),
                    $month->copy()->endOfMonth()->format('Y-m-d'),
                ]);
            } catch (\Throwable $e) {
                $query->limit(60);
            }
        } else {
            $query->limit(60);
        }

        $history = $query
            ->groupBy(DB::raw('DATE(tanggal)'))
            ->orderBy('tanggal', 'desc')
            ->get();

        return response()->json([
            'success' => true,
            'message' => 'Data riwayat berhasil diambil',
            'data' => $history
        ]);
    }

    public function show(Request $request, $date)
    {
        $user = Auth::user();

        // Get all active habits
        $habits = \App\Models\Habit::allActiveCached();

        // Get logs for the specified date
        $logs = \App\Models\HabitLog::where('user_id', $user->id)
            ->where('tanggal', $date)
            ->get()
            ->keyBy('habit_id');

        $details = [];
        foreach ($habits as $habit) {
            $log = $logs->get($habit->id);
            $details[] = [
                'habit_id' => $habit->id,
                'nama_habit' => $habit->nama_habit,
                'skor_maksimal' => $habit->skor_maksimal,
                'is_done' => $log != null,
                'skor_diperoleh' => $log ? $log->skor_diperoleh : 0,
                'nilai_input' => $log ? $log->nilai_input : null,
                'satuan' => $habit->satuan,
            ];
        }

        return response()->json([
            'success' => true,
            'message' => 'Detail riwayat berhasil diambil',
            'data' => [
                'tanggal' => $date,
                'details' => $details
            ]
        ]);
    }
}
