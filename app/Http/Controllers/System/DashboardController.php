<?php

namespace App\Http\Controllers\System;

use App\Http\Controllers\Controller;

use App\Models\Habit;
use App\Models\HabitLog;
use App\Models\MenstruationLog;
use App\Models\User;
use App\Services\Dashboard\DashboardContext;
use App\Services\Dashboard\DashboardResolver;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class DashboardController extends Controller
{
    public function index(Request $request, DashboardResolver $resolver)
    {
        $user = Auth::user();
        $ctx = new DashboardContext();
        $builder = $resolver->resolve($user);
        $roleKey = $builder->roleKey();

        $dashboard = $builder->build($user, $ctx);
        $deferred = Inertia::defer(fn () => $builder->buildDeferred($user, $ctx));

        if (in_array($roleKey, ['admin', 'superadmin'], true)) {
            $admin = $dashboard['admin'] ?? [];
            return Inertia::render('Admin/Dashboard', [
                'dashboard' => $dashboard,
                'deferred' => $deferred,
                // Baseline contract keys
                'skorHariIni' => $admin['habit_today']['score_today'] ?? 0,
                'skorMaksimalHariIni' => $admin['habit_today']['max_score_today'] ?? 0,
                'totalPegawai' => $admin['total_employees'] ?? 0,
                'dailyChartData' => [],
                'monthlyChartData' => [],
                'semester' => $ctx->now->month <= 6 ? 'Semester 1' : 'Semester 2',
                'tahun' => $ctx->now->year,
                'targetRatio' => [
                    'hit' => 0,
                    'miss' => 0,
                    'target' => (float) $ctx->setting('monthly_target_score', 80),
                ],
            ]);
        }

        if ($roleKey === 'user') {
            return $this->userDashboard($request, $user, [
                'dashboard' => $dashboard,
                'deferred' => $deferred,
            ]);
        }

        return Inertia::render('Dashboard', [
            'dashboard' => $dashboard,
            'deferred' => $deferred,
        ]);
    }

    /**
     * Dashboard khusus untuk role tambahan (Tata Usaha, Kurikulum, Kepala Sekolah, Admin).
     */
    public function roleDashboard(Request $request, DashboardResolver $resolver, string $role)
    {
        $user = Auth::user();
        $ctx = new DashboardContext();
        $builder = $resolver->resolveForRole($user, $role);
        $dashboard = $builder->build($user, $ctx);
        $deferred = Inertia::defer(fn () => $builder->buildDeferred($user, $ctx));

        if (in_array($builder->roleKey(), ['admin', 'superadmin'], true)) {
            $admin = $dashboard['admin'] ?? [];
            return Inertia::render('Admin/Dashboard', [
                'dashboard' => $dashboard,
                'deferred' => $deferred,
                'skorHariIni' => $admin['habit_today']['score_today'] ?? 0,
                'skorMaksimalHariIni' => $admin['habit_today']['max_score_today'] ?? 0,
                'totalPegawai' => $admin['total_employees'] ?? 0,
                'dailyChartData' => [],
                'monthlyChartData' => [],
                'semester' => $ctx->now->month <= 6 ? 'Semester 1' : 'Semester 2',
                'tahun' => $ctx->now->year,
                'targetRatio' => [
                    'hit' => 0,
                    'miss' => 0,
                    'target' => (float) $ctx->setting('monthly_target_score', 80),
                ],
            ]);
        }

        if ($builder->roleKey() === 'user') {
            return $this->userDashboard($request, $user, [
                'dashboard' => $dashboard,
                'deferred' => $deferred,
            ]);
        }

        return Inertia::render('Dashboard', [
            'dashboard' => $dashboard,
            'deferred' => $deferred,
        ]);
    }

    /**
     * Dashboard khusus pengguna (Pegawai).
     */
    private function userDashboard(Request $request, User $user, array $extraProps = [])
    {
        $targetUserId  = $user->id;
        $selectedMonth = (int) $request->query('month', date('n'));
        $selectedYear  = (int) $request->query('year', date('Y'));

        $version = HabitLog::getUserDashboardVersion($targetUserId);
        $cacheKey = "user_dashboard_{$targetUserId}_{$version}_{$selectedMonth}_{$selectedYear}";

        $dashboardData = \Illuminate\Support\Facades\Cache::remember($cacheKey, 60, function () use ($user, $targetUserId, $selectedMonth, $selectedYear) {
            $allHabits = Habit::allCachedById();

            // ─── 1. Identifikasi Mode Haid ─────────────────────────────────────────
            $isSedangHaid = false;
            if ($user->gender === 'P') {
                $isSedangHaid = MenstruationLog::where('user_id', $targetUserId)
                    ->whereNull('waktu_selesai')
                    ->exists();
            }

            // ─── 2. Rekap Harian (Bulan Pilihan) & Statistik Skor ──────────────────
            $today        = Carbon::today();
            $startOfMonth = Carbon::now()->startOfMonth();
            $endOfMonth   = Carbon::now()->endOfMonth();

            $targetDate = Carbon::createFromDate($selectedYear, $selectedMonth, 1);
            $startOfSelectedMonth = $targetDate->copy()->startOfMonth();
            $endOfSelectedMonth = $targetDate->copy()->endOfMonth();
            $startOfSelectedMonthStr = $startOfSelectedMonth->format('Y-m-d');
            $endOfSelectedMonthStr = $endOfSelectedMonth->format('Y-m-d');

            $dailyRaw = HabitLog::where('user_id', $targetUserId)
                ->whereBetween('tanggal', [$startOfSelectedMonthStr, $endOfSelectedMonthStr])
                ->select('tanggal', DB::raw('SUM(skor_diperoleh) as total_skor'))
                ->groupBy('tanggal')
                ->orderBy('tanggal', 'asc')
                ->get()
                ->keyBy(fn($row) => Carbon::parse($row->tanggal)->format('Y-m-d'));

            $dailyChartData = collect();
            $daysInSelectedMonth = $targetDate->daysInMonth;
            for ($i = 1; $i <= $daysInSelectedMonth; $i++) {
                $date = $targetDate->copy()->day($i)->format('Y-m-d');
                $dailyChartData->push([
                    'tanggal' => $date,
                    'skor'    => isset($dailyRaw[$date]) ? (int) $dailyRaw[$date]->total_skor : 0,
                ]);
            }

            $skorBulanDipilih = (int) $dailyRaw->sum('total_skor');

            $todayStr = $today->format('Y-m-d');
            $startOfMonthStr = $startOfMonth->format('Y-m-d');
            $endOfMonthStr = $endOfMonth->format('Y-m-d');

            if ($selectedMonth === (int)$today->month && $selectedYear === (int)$today->year) {
                $skorBulanIni = $skorBulanDipilih;
                $skorHariIni  = isset($dailyRaw[$todayStr]) ? (int) $dailyRaw[$todayStr]->total_skor : 0;
            } else {
                $currentScores = HabitLog::where('user_id', $targetUserId)
                    ->whereBetween('tanggal', [$startOfMonthStr, $endOfMonthStr])
                    ->selectRaw("
                        SUM(CASE WHEN tanggal = ? THEN skor_diperoleh ELSE 0 END) as skor_hari_ini,
                        SUM(skor_diperoleh) as skor_bulan_ini
                    ", [$todayStr])
                    ->first();

                $skorHariIni  = (int) ($currentScores->skor_hari_ini ?? 0);
                $skorBulanIni = (int) ($currentScores->skor_bulan_ini ?? 0);
            }

            // ─── 4. Grafik 6 Bulanan (Semester) ────────────────────────────────────
            $currentMonth = Carbon::now()->month;
            $currentYear  = Carbon::now()->year;
            $isSemester1  = $currentMonth <= 6;
            $startMonth   = $isSemester1 ? 1 : 7;
            $endMonth     = $isSemester1 ? 6 : 12;

            $namaBulanId = [
                1  => 'Januari',   2  => 'Februari',  3  => 'Maret',
                4  => 'April',     5  => 'Mei',        6  => 'Juni',
                7  => 'Juli',      8  => 'Agustus',    9  => 'September',
                10 => 'Oktober',   11 => 'November',   12 => 'Desember',
            ];

            $startSemesterDate = Carbon::createFromDate($currentYear, $startMonth, 1)->startOfMonth()->format('Y-m-d');
            $endSemesterDate = Carbon::createFromDate($currentYear, $endMonth, 1)->endOfMonth()->format('Y-m-d');

            $monthlyRaw = HabitLog::where('user_id', $targetUserId)
                ->whereBetween('tanggal', [$startSemesterDate, $endSemesterDate])
                ->select(
                    DB::raw('MONTH(tanggal) as bulan'),
                    DB::raw('SUM(skor_diperoleh) as total_skor')
                )
                ->groupBy('bulan')
                ->get()
                ->keyBy('bulan');

            $monthlyChartData = collect();
            for ($m = $startMonth; $m <= $endMonth; $m++) {
                $monthlyChartData->push([
                    'bulan' => $namaBulanId[$m],
                    'skor'  => isset($monthlyRaw[$m]) ? (int) $monthlyRaw[$m]->total_skor : 0,
                ]);
            }

            // ─── 5. Gamification (Badges & Streak) ───────────────────────────────────
            $userBadges = \Illuminate\Support\Facades\DB::table('user_badges')
                ->join('badges', 'user_badges.badge_id', '=', 'badges.id')
                ->where('user_badges.user_id', $targetUserId)
                ->select('badges.*', 'user_badges.unlocked_at')
                ->orderBy('user_badges.unlocked_at', 'desc')
                ->get();
                
            // ─── 6. Analytical Insight (Habit Paling Sering Kosong Bulan Ini) ──────
            $insightMessage = null;
            if ($endOfMonth->isFuture() || $endOfMonth->isToday()) {
                $worstHabit = HabitLog::where('user_id', $targetUserId)
                    ->whereBetween('tanggal', [$startOfMonthStr, $todayStr])
                    ->where('skor_diperoleh', 0)
                    ->selectRaw('habit_id, count(*) as missed_count')
                    ->groupBy('habit_id')
                    ->orderBy('missed_count', 'desc')
                    ->first();

                if ($worstHabit && $worstHabit->missed_count >= 3) {
                    $h = $allHabits->get($worstHabit->habit_id);
                    if ($h && !$h->is_pengganti_haid) {
                        $insightMessage = "Anda telah melewatkan '{$h->nama_habit}' sebanyak {$worstHabit->missed_count} kali bulan ini. Yuk, tingkatkan lagi besok!";
                    }
                }
            }

        // ─── 7. Cek Tanggal Kosong / Terlewat ────────────────────────────────────
        $todayStr = Carbon::today()->format('Y-m-d');
        $yesterday = Carbon::yesterday();
        $userCreatedAt = Carbon::parse($user->created_at)->startOfDay();
        
        $startAllowed = Carbon::today()->day <= 5 
            ? Carbon::today()->subMonth()->startOfMonth() 
            : Carbon::today()->startOfMonth();

        if ($startAllowed->lt($userCreatedAt)) {
            $startAllowed = $userCreatedAt->copy();
        }

        $missedDates = [];
        if ($yesterday->gte($startAllowed)) {
            $filledDates = HabitLog::where('user_id', $targetUserId)
                ->whereBetween('tanggal', [$startAllowed->format('Y-m-d'), $yesterday->format('Y-m-d')])
                ->selectRaw('DATE(tanggal) as log_date')
                ->groupByRaw('DATE(tanggal)')
                ->havingRaw('SUM(skor_diperoleh) > 0')
                ->pluck('log_date')
                ->map(fn($d) => Carbon::parse($d)->format('Y-m-d'))
                ->toArray();

            $currentDate = $startAllowed->copy();
            while ($currentDate->lte($yesterday)) {
                $dateStr = $currentDate->format('Y-m-d');
                if (!in_array($dateStr, $filledDates)) {
                    $missedDates[] = $dateStr;
                }
                $currentDate->addDay();
            }
        }
        
        rsort($missedDates);

        $announcement = \App\Models\Setting::get('announcement_text');

        $activeHabits = Habit::allActiveCached();
        $skorMaksimalHariIni = (int) ($isSedangHaid
            ? $activeHabits->where('hide_saat_haid', false)->sum('skor_maksimal')
            : $activeHabits->where('is_pengganti_haid', false)->sum('skor_maksimal'));

        $daysInMonth = Carbon::now()->daysInMonth;
        $skorMaksimalBulanIni = $skorMaksimalHariIni * $daysInMonth;
        $skorMaksimalBulanDipilih = $skorMaksimalHariIni * $daysInSelectedMonth;

        $settingTargetValue = \App\Models\Setting::get('monthly_target_score');
        $adminTargetBulanan = $settingTargetValue !== null ? (float) $settingTargetValue : 80.0;
        $adminTargetSkorMinimal = (int) round($skorMaksimalBulanIni * ($adminTargetBulanan / 100));
        
        $targetBulanan = $adminTargetBulanan;
        $divisionTarget = null;
        if (!empty($user->divisi)) {
            $divisionTargets = \App\Models\Division::getTargetsMap();
            $divisionTarget = $divisionTargets[$user->divisi] ?? null;
        }

        if ($user->status_kehadiran !== 'Aktif' && !is_null($user->target_tidak_aktif)) {
            $targetBulanan = (float) $user->target_tidak_aktif;
        } elseif (!is_null($user->personal_target)) {
            $targetBulanan = (float) $user->personal_target;
        } elseif (!is_null($divisionTarget)) {
            $targetBulanan = (float) $divisionTarget;
        }

        $targetSkorMinimal = (int) round($skorMaksimalBulanIni * ($targetBulanan / 100));

        // ─── 8. Habit Analytics (Sholat Wajib, Rawatib, Quran) ───────────────────
        $habitAnalytics = [
            'sholat_wajib' => ['JM' => 0, 'JR' => 0, 'M' => 0, 'frekuensi' => 0],
            'sholat_rawatib' => ['Qobliyah' => 0, 'Badiyah' => 0, 'frekuensi' => 0],
            'quran' => ['durasi' => 0, 'frekuensi' => 0],
            'others' => []
        ];

        $monthlyLogs = HabitLog::select('id', 'user_id', 'habit_id', 'tanggal', 'nilai_input', 'details')
            ->where('user_id', $targetUserId)
            ->whereBetween('tanggal', [$startOfMonthStr, $todayStr])
            ->get();
        
        foreach ($monthlyLogs as $log) {
            $details = $log->details;
            if (!is_array($details)) {
                $details = [];
            }

            $habit = $allHabits->get($log->habit_id);
            if ($habit && $habit->template === 'sholat_wajib') {
                if (!empty($details)) {
                    $waktus = ['subuh', 'dhuhur', 'asar', 'maghrib', 'isya'];
                    foreach ($waktus as $w) {
                        if (isset($details[$w])) {
                            $val = $details[$w];
                            if ($val === 'JM') $habitAnalytics['sholat_wajib']['JM']++;
                            elseif ($val === 'JD' || $val === 'JR') $habitAnalytics['sholat_wajib']['JR']++;
                            elseif ($val === 'M') $habitAnalytics['sholat_wajib']['M']++;
                            
                            $habitAnalytics['sholat_wajib']['frekuensi']++;
                        }
                    }
                }
            } elseif ($habit && $habit->template === 'sholat_rawatib') {
                if (!empty($details)) {
                    $qKeys = ['subuh_q', 'dhuhur_q', 'asar_q', 'maghrib_q', 'isya_q'];
                    $bKeys = ['dhuhur_b', 'maghrib_b', 'isya_b'];
                    foreach ($qKeys as $k) {
                        if (!empty($details[$k])) {
                            $habitAnalytics['sholat_rawatib']['Qobliyah']++;
                            $habitAnalytics['sholat_rawatib']['frekuensi']++;
                        }
                    }
                    foreach ($bKeys as $k) {
                        if (!empty($details[$k])) {
                            $habitAnalytics['sholat_rawatib']['Badiyah']++;
                            $habitAnalytics['sholat_rawatib']['frekuensi']++;
                        }
                    }
                }
            } elseif ($habit && $habit->template === 'quran') {
                if ($log->nilai_input > 0) {
                    $habitAnalytics['quran']['frekuensi']++;
                }
                if (!empty($details) && isset($details['durasi']) && is_numeric($details['durasi'])) {
                    $habitAnalytics['quran']['durasi'] += (int) $details['durasi'];
                }
            } elseif ($habit) {
                if ($log->nilai_input > 0) {
                    $namaHabit = $habit->nama_habit;
                    if (!isset($habitAnalytics['others'][$namaHabit])) {
                        $habitAnalytics['others'][$namaHabit] = 0;
                    }
                    $habitAnalytics['others'][$namaHabit]++;
                }
            }
        }

        // --- Calculate Radar Chart Data (Days Target Achieved) ---
        $radarChartDataBackend = [];
        $dailySums = [];
        foreach ($monthlyLogs as $log) {
            $habit = $allHabits->get($log->habit_id);
            if ($habit) {
                $dateKey = Carbon::parse($log->tanggal)->format('Y-m-d');
                $hid = $log->habit_id;
                
                if (!isset($dailySums[$dateKey])) $dailySums[$dateKey] = [];
                if (!isset($dailySums[$dateKey][$hid])) $dailySums[$dateKey][$hid] = 0;
                
                $dailySums[$dateKey][$hid] += (float) $log->nilai_input;
            }
        }

        foreach ($dailySums as $date => $habitsLog) {
            foreach ($habitsLog as $hid => $sum) {
                $habit = $allHabits->get($hid);
                if (!$habit) continue;
                $target = (float) $habit->target_pencapaian;
                $habitName = $habit->nama_habit;
                
                if (!isset($radarChartDataBackend[$habitName])) {
                    $radarChartDataBackend[$habitName] = 0;
                }
                
                if ($target > 0 && $sum >= $target) {
                    $radarChartDataBackend[$habitName]++;
                }
            }
        }
        
        $todayStr = Carbon::today()->format('Y-m-d');
        $hasClockedInToday = \App\Models\Attendance::where('user_id', $targetUserId)
            ->where('date', $todayStr)
            ->exists();
            
        $featurePresensiActive = \App\Models\Setting::getBoolean('feature_presensi');

        $shouldShowPresensiNotif = false;
        if ($featurePresensiActive && !$hasClockedInToday) {
            $schedule = clone $user; // Create a temporary object to avoid altering user
            $workSchedule = $user->getEffectiveWorkSchedule($todayStr);
            if (!empty($workSchedule['work_start'])) {
                $workStartTime = Carbon::parse($todayStr . ' ' . $workSchedule['work_start']);
                if (Carbon::now()->greaterThan($workStartTime)) {
                    $shouldShowPresensiNotif = true;
                }
            } else {
                // If no specific schedule is found, default to showing it if we can't determine
                $shouldShowPresensiNotif = true; 
            }
        }

        // ─── 9. Rekap Presensi Bulan Ini & Semester ──────────────────────────────
        $presensiBulanIniRaw = \App\Models\Attendance::where('user_id', $targetUserId)
            ->whereBetween('date', [$startOfSelectedMonth->format('Y-m-d'), $endOfSelectedMonth->format('Y-m-d')])
            ->orderBy('date', 'desc')
            ->get(['date', 'time_in', 'time_out', 'status']);
            
        $presensiBulanIni = $presensiBulanIniRaw->map(function($p) {
            return [
                'tanggal' => $p->date,
                'check_in' => $p->time_in,
                'check_out' => $p->time_out,
                'status' => $p->status
            ];
        });

        $semesterAttendances = \App\Models\Attendance::where('user_id', $targetUserId)
            ->whereBetween('date', [$startSemesterDate, $endSemesterDate])
            ->get(['time_in', 'time_out', 'status']);

        $validSemesterAttendances = $semesterAttendances->filter(fn($a) => !empty($a->time_in) && !empty($a->time_out));

        $semesterPresensiSummary = [
            'tepat_waktu' => $validSemesterAttendances->where('status', 'hadir')->count(),
            'terlambat'   => $validSemesterAttendances->where('status', 'terlambat')->count(),
            'izin'        => $semesterAttendances->whereIn('status', ['izin', 'sakit', 'dinas_luar'])->count(),
        ];

        return [
            'skorHariIni'      => (int) $skorHariIni,
            'skorMaksimalHariIni'=> (int) $skorMaksimalHariIni,
            'skorBulanIni'     => (int) $skorBulanIni,
            'skorMaksimalBulanIni'=> (int) $skorMaksimalBulanIni,
            'skorBulanDipilih' => (int) $skorBulanDipilih,
            'skorMaksimalBulanDipilih' => (int) $skorMaksimalBulanDipilih,
            'targetSkorMinimal'=> $targetSkorMinimal,
            'targetBulanan'    => $targetBulanan,
            'adminTargetBulanan' => $adminTargetBulanan,
            'adminTargetSkorMinimal' => $adminTargetSkorMinimal,
            'isPersonalTarget' => !is_null($user->personal_target),
            'isSedangHaid'     => $isSedangHaid,
            'dailyChartData'   => $dailyChartData instanceof \Illuminate\Support\Collection ? $dailyChartData->toArray() : $dailyChartData,
            'monthlyChartData' => $monthlyChartData instanceof \Illuminate\Support\Collection ? $monthlyChartData->toArray() : $monthlyChartData,
            'semester'         => $isSemester1 ? 'Semester 1' : 'Semester 2',
            'tahun'            => $currentYear,
            'leaderboard'      => [], // Pindah ke Laporan
            'isTrackingOther'  => false,
            'targetUser'       => [
                'id' => $user->id, 
                'name' => $user->name, 
                'gender' => $user->gender,
                'current_streak' => $user->current_streak ?? 0,
                'longest_streak' => $user->longest_streak ?? 0
            ],
            'userBadges'       => $userBadges instanceof \Illuminate\Support\Collection ? $userBadges->toArray() : $userBadges,
            'insightMessage'   => $insightMessage,
            'pegawaiList'      => [],
            'missedDates'      => $missedDates,
            'announcement'     => $announcement,
            'habitAnalytics'   => $habitAnalytics,
            'radarChartDataBackend' => $radarChartDataBackend,
            'hasClockedInToday'=> $hasClockedInToday,
            'shouldShowPresensiNotif' => $shouldShowPresensiNotif,
            'featurePresensiActive' => $featurePresensiActive,
            'selectedMonth'    => (int) $selectedMonth,
            'selectedYear'     => (int) $selectedYear,
            'presensiBulanIni' => $presensiBulanIni instanceof \Illuminate\Support\Collection ? $presensiBulanIni->toArray() : $presensiBulanIni,
            'semesterPresensiSummary' => $semesterPresensiSummary,
        ];
        });

        return Inertia::render('Dashboard', array_merge($dashboardData, $extraProps));
    }

    /**
     * Dashboard khusus Admin (Agregat Seluruh Pegawai).
     */
    private function adminDashboard(Request $request)
    {
        $version = HabitLog::getAdminDashboardVersion();
        $cacheKey = "admin_dashboard_{$version}";

        $dashboardData = \Illuminate\Support\Facades\Cache::remember($cacheKey, 300, function () {
            $today = Carbon::today();
            $startOfMonth = Carbon::now()->startOfMonth()->format('Y-m-d');
            $endOfMonth   = Carbon::now()->endOfMonth()->format('Y-m-d');
            
            $nonAdminIds = User::getNonAdminUserIds();
            $totalPegawai = count($nonAdminIds);
            if ($totalPegawai === 0) $totalPegawai = 1; // Prevent div by 0 just in case

            // Hitung Maksimal Skor (sehari) dinamis berdasarkan jumlah skor maksimal semua habit aktif (standar non-haid)
            $skorMaksimalHarianPerUser = Habit::allActiveCached()
                ->where('is_pengganti_haid', false)
                ->sum('skor_maksimal');
            if ($skorMaksimalHarianPerUser == 0) $skorMaksimalHarianPerUser = 100; // Fallback

            $skorMaksimalHarianSeluruhPegawai = $totalPegawai * $skorMaksimalHarianPerUser;

            // ─── GRAFIK HARIAN (Bulan Berjalan) ───────────────────────────────
            $dailyRaw = HabitLog::whereIn('user_id', $nonAdminIds)
                ->whereBetween('tanggal', [$startOfMonth, $endOfMonth])
                ->select('tanggal', DB::raw('SUM(skor_diperoleh) as total_skor'))
                ->groupBy('tanggal')
                ->orderBy('tanggal', 'asc')
                ->get()
                ->keyBy(fn($row) => Carbon::parse($row->tanggal)->format('Y-m-d'));

            $dailyChartData = collect();
            $daysInMonth = $today->daysInMonth;
            $startOfMonthCarbon = Carbon::now()->startOfMonth();
            for ($i = 0; $i < $daysInMonth; $i++) {
                $date = $startOfMonthCarbon->copy()->addDays($i)->format('Y-m-d');
                $rawSkor = isset($dailyRaw[$date]) ? (float) $dailyRaw[$date]->total_skor : 0;
                $persentase = ($skorMaksimalHarianSeluruhPegawai > 0) ? ($rawSkor / $skorMaksimalHarianSeluruhPegawai) * 100 : 0;

                $dailyChartData->push([
                    'tanggal' => $date,
                    'skor'    => round($persentase, 1),
                    'maks'    => 100
                ]);
            }

            // ─── GRAFIK 6 BULANAN (Semester) ────────────────────────────────────
            $currentMonth = Carbon::now()->month;
            $currentYear  = Carbon::now()->year;
            $isSemester1  = $currentMonth <= 6;
            $startMonth   = $isSemester1 ? 1 : 7;
            $endMonth     = $isSemester1 ? 6 : 12;

            $namaBulanId = [
                1  => 'Jan.', 2  => 'Feb.', 3  => 'Mar.',
                4  => 'Apr.', 5  => 'Mei',   6  => 'Jun.',
                7  => 'Jul.', 8  => 'Ags.', 9  => 'Sep.',
                10 => 'Okt.', 11 => 'Nov.', 12 => 'Des.',
            ];

            $startSemesterDate = Carbon::createFromDate($currentYear, $startMonth, 1)->startOfMonth()->format('Y-m-d');
            $endSemesterDate = Carbon::createFromDate($currentYear, $endMonth, 1)->endOfMonth()->format('Y-m-d');

            $monthlyRaw = HabitLog::whereIn('user_id', $nonAdminIds)
                ->whereBetween('tanggal', [$startSemesterDate, $endSemesterDate])
                ->select(
                    DB::raw('MONTH(tanggal) as bulan'),
                    DB::raw('SUM(skor_diperoleh) as total_skor')
                )
                ->groupBy('bulan')
                ->get()
                ->keyBy('bulan');

            $monthlyChartData = collect();
            for ($m = $startMonth; $m <= $endMonth; $m++) {
                // Hari dalam bulan M
                $daysInThisMonth = Carbon::createFromDate($currentYear, $m, 1)->daysInMonth;
                $skorMaksBulanIni = $totalPegawai * $skorMaksimalHarianPerUser * $daysInThisMonth;
                
                $rawSkor = isset($monthlyRaw[$m]) ? (float) $monthlyRaw[$m]->total_skor : 0;
                $persentase = ($skorMaksBulanIni > 0) ? ($rawSkor / $skorMaksBulanIni) * 100 : 0;

                $monthlyChartData->push([
                    'bulan' => $namaBulanId[$m],
                    'skor'  => round($persentase, 1),
                    'maks'  => 100
                ]);
            }

            $skorHariIni = $dailyRaw[$today->format('Y-m-d')]->total_skor ?? 0;

            // ─── TARGET RATIO BULAN INI ─────────────────────────────────────────
            $settingTargetValue = \App\Models\Setting::get('monthly_target_score');
            $targetBulanan = $settingTargetValue !== null ? (float) $settingTargetValue : 80.0;
            
            $usersSkor = User::whereIn('id', $nonAdminIds)
                ->select('id')
                ->withSum(
                    ['habitLogs' => fn($q) => $q->whereBetween('tanggal', [$startOfMonth, $endOfMonth])],
                    'skor_diperoleh'
                )
                ->get();
                
            $skorMaksimalSebulanUser = $skorMaksimalHarianPerUser * $daysInMonth;
            $targetHitCount = 0;
            $targetMissCount = 0;
            
            foreach($usersSkor as $u) {
                $skorUser = (float) $u->habit_logs_sum_skor_diperoleh;
                $persentase = ($skorMaksimalSebulanUser > 0) ? ($skorUser / $skorMaksimalSebulanUser) * 100 : 0;
                if ($persentase >= $targetBulanan) {
                    $targetHitCount++;
                } else {
                    $targetMissCount++;
                }
            }

            return [
                'skorHariIni'          => (int) $skorHariIni,
                'skorMaksimalHariIni'  => $skorMaksimalHarianSeluruhPegawai,
                'totalPegawai'         => $totalPegawai,
                'dailyChartData'       => $dailyChartData instanceof \Illuminate\Support\Collection ? $dailyChartData->toArray() : $dailyChartData,
                'monthlyChartData'     => $monthlyChartData instanceof \Illuminate\Support\Collection ? $monthlyChartData->toArray() : $monthlyChartData,
                'semester'             => $isSemester1 ? 'Semester 1' : 'Semester 2',
                'tahun'                => $currentYear,
                'targetRatio'          => [
                    'hit' => $targetHitCount,
                    'miss' => $targetMissCount,
                    'target' => $targetBulanan
                ]
            ];
        });

        return Inertia::render('Admin/Dashboard', $dashboardData);
    }
}
