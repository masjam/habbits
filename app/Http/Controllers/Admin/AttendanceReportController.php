<?php

namespace App\Http\Controllers\Admin;

use App\Exports\AttendanceDailyExport;
use App\Exports\AttendanceMonthlyExport;
use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\Division;
use App\Models\Setting;
use App\Models\SpecialSchedule;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Maatwebsite\Excel\Facades\Excel;

class AttendanceReportController extends Controller
{
    public function index(Request $request)
    {
        $currentMonth = $request->input('month', Carbon::today()->format('Y-m'));
        
        // Validasi format YYYY-MM
        try {
            $monthCarbon = Carbon::parse($currentMonth . '-01');
        } catch (\Exception $e) {
            $currentMonth = Carbon::today()->format('Y-m');
            $monthCarbon = Carbon::parse($currentMonth . '-01');
        }

        $startOfMonth = $monthCarbon->copy()->startOfMonth()->format('Y-m-d');
        $endOfMonth = $monthCarbon->copy()->endOfMonth()->format('Y-m-d');
        $daysInMonth = $monthCarbon->daysInMonth;

        // Tanggal terpilih untuk mode detail harian
        $defaultDate = (Carbon::today()->format('Y-m') === $currentMonth) 
            ? Carbon::today()->format('Y-m-d') 
            : $startOfMonth;
        $selectedDate = $request->input('date', $defaultDate);
        
        // Mode tampilan: 'monthly' (default) atau 'daily'
        $viewMode = $request->input('view_mode', 'monthly');

        $divisionFilter = $request->input('division');
        $statusFilter = $request->input('status');
        $search = $request->input('search');

        // Helper format tanggal Y-m-d untuk mencocokkan Carbon object dan string
        $formatDate = function ($date) {
            if ($date instanceof \Carbon\Carbon) {
                return $date->format('Y-m-d');
            }
            return substr((string) $date, 0, 10);
        };

        // Query seluruh user pegawai (kecuali admin & superadmin)
        $userQuery = User::whereIn('id', User::getNonAdminUserIds());

        if ($divisionFilter) {
            $userQuery->where('divisi', $divisionFilter);
        }

        if ($search) {
            $userQuery->where('name', 'like', "%{$search}%");
        }

        $allUsers = $userQuery->with('dutySchedules')->orderBy('name')->get();

        // Ambil semua data presensi di bulan ini
        $monthlyAttendances = Attendance::with('approver')->whereBetween('date', [$startOfMonth, $endOfMonth])
            ->whereIn('user_id', $allUsers->pluck('id'))
            ->get();

        // Hitung hari kerja efektif yang sudah berlalu di bulan ini (Senin - Jumat)
        $today = Carbon::today();
        $isCurrentMonth = ($today->format('Y-m') === $currentMonth);
        $effectiveEndDay = $isCurrentMonth ? $today->day : $daysInMonth;

        $activeSpecialSchedules = SpecialSchedule::getActiveCached();
        $holidayMap = \App\Models\Holiday::getActiveDatesMap();

        $workdaysCount = 0;
        $daysList = [];
        for ($d = 1; $d <= $daysInMonth; $d++) {
            $dateObj = Carbon::parse($currentMonth . '-' . str_pad($d, 2, '0', STR_PAD_LEFT));
            $isWeekend = $dateObj->isWeekend();
            $isPastOrToday = ($d <= $effectiveEndDay);
            $targetDateStr = $dateObj->format('Y-m-d');
            $isHoliday = isset($holidayMap[$targetDateStr]);

            // Cek apakah tanggal ini masuk dalam rentang jadwal khusus yang aktif
            $matchedSpecial = $activeSpecialSchedules->first(function ($s) use ($targetDateStr) {
                $start = $s->start_date ? $s->start_date->format('Y-m-d') : null;
                $end = $s->end_date ? $s->end_date->format('Y-m-d') : null;
                return $start && $end && $targetDateStr >= $start && $targetDateStr <= $end;
            });
            
            if (!$isWeekend && !$isHoliday && $isPastOrToday) {
                $workdaysCount++;
            }

            // Hitung total hadir di tanggal tersebut (hanya jika absen datang DAN pulang)
            $dayAtts = $monthlyAttendances->filter(function($a) use ($formatDate, $targetDateStr) {
                return $formatDate($a->date) === $targetDateStr
                    && in_array($a->status, ['hadir', 'terlambat', 'dinas_luar'])
                    && !empty($a->time_in)
                    && !empty($a->time_out);
            });
            $daysList[] = [
                'day'                    => $d,
                'date'                   => $targetDateStr,
                'day_name'               => $dateObj->locale('id')->isoFormat('dd'),
                'is_weekend'             => $isWeekend,
                'is_holiday'             => $isHoliday,
                'holiday_name'           => $holidayMap[$targetDateStr] ?? null,
                'is_today'               => $dateObj->isToday(),
                'is_future'              => $isCurrentMonth && ($d > $today->day),
                'is_special'             => (bool) $matchedSpecial,
                'special_name'           => $matchedSpecial?->name,
                'special_time_in'        => $matchedSpecial?->time_in ? substr($matchedSpecial->time_in, 0, 5) : null,
                'special_time_out'       => $matchedSpecial?->time_out ? substr($matchedSpecial->time_out, 0, 5) : null,
                'special_late_tolerance' => $matchedSpecial?->late_tolerance,
                'total_hadir'            => $dayAtts->count(),
            ];
        }

        $effectiveWorkdays = max(1, $workdaysCount);

        // Rekap Matriks Bulanan per User
        $monthlyReportData = $allUsers->map(function ($u) use ($monthlyAttendances, $effectiveWorkdays, $daysInMonth, $currentMonth, $formatDate) {
            $userAtts = $monthlyAttendances->where('user_id', $u->id)->keyBy(fn($a) => $formatDate($a->date));
            $schedule = $u->getEffectiveWorkSchedule();

            $hadirCount = 0;
            $terlambatCount = 0;
            $dinasLuarCount = 0;
            $pulangCepatCount = 0;
            $pureOntimeCount = 0;
            $sakitCount = 0;
            $izinCount = 0;
            $cutiCount = 0;
            $alpaCount = 0;

            $dailyRecords = [];
            for ($d = 1; $d <= $daysInMonth; $d++) {
                $dateKey = $currentMonth . '-' . str_pad($d, 2, '0', STR_PAD_LEFT);
                $att = $userAtts->get($dateKey);

                if ($att) {
                    // Pegawai HANYA dihitung presensi jika absen datang (time_in) DAN pulang (time_out)
                    $hasBothTimes = !empty($att->time_in) && !empty($att->time_out);

                    if ($hasBothTimes) {
                        if ($att->status === 'hadir') $hadirCount++;
                        elseif ($att->status === 'terlambat') $terlambatCount++;
                        elseif ($att->status === 'dinas_luar') $dinasLuarCount++;
                    }

                    // Hitung status ketidakhadiran (sakit/izin/cuti/alpa — tidak perlu time_in/out)
                    if ($att->status === 'sakit') $sakitCount++;
                    elseif ($att->status === 'izin') $izinCount++;
                    elseif ($att->status === 'cuti') $cutiCount++;
                    elseif ($att->status === 'alpa') $alpaCount++;

                    // Cek pulang mendahului / pulang cepat jika ada time_out dan jadwal work_end
                    $daySchedule = $u->getEffectiveWorkSchedule($dateKey);
                    $isPulangCepat = false;
                    if ($att->time_out && !empty($daySchedule['work_end'])) {
                        $outTime = substr($att->time_out, 0, 5);
                        $endTime = substr($daySchedule['work_end'], 0, 5);
                        if ($outTime < $endTime) {
                            $isPulangCepat = true;
                            $pulangCepatCount++;
                        }
                    }
                    
                    $isPureOntime = false;
                    if ($hasBothTimes && in_array($att->status, ['hadir', 'dinas_luar']) && $att->time_in && !empty($daySchedule['work_start'])) {
                        $inTime = substr($att->time_in, 0, 5);
                        $startTime = substr($daySchedule['work_start'], 0, 5);
                        if ($inTime <= $startTime) {
                            $isPureOntime = true;
                            $pureOntimeCount++;
                        }
                    }

                    $dailyRecords[$d] = [
                        'id'                     => $att->id,
                        'date'                   => $dateKey,
                        'time_in'                => $att->time_in ? substr($att->time_in, 0, 5) : null,
                        'time_out'               => $att->time_out ? substr($att->time_out, 0, 5) : null,
                        'status'                 => $att->status,
                        'is_complete'            => $hasBothTimes,
                        'is_pulang_cepat'        => $isPulangCepat,
                        'is_pure_ontime'         => $isPureOntime,
                        'is_early_departure'     => (bool) ($att->is_early_departure || $isPulangCepat),
                        'early_departure_reason' => $att->early_departure_reason,
                        'approval_status'        => $att->approval_status ?? 'approved',
                        'approval_type'          => $att->approval_type ?? 'none',
                        'rejection_note'         => $att->rejection_note,
                        'attachment'             => $att->attachment,
                        'is_overtime'            => (bool) $att->is_overtime,
                        'overtime_minutes'       => $att->overtime_minutes,
                        'overtime_activity'      => $att->overtime_activity,
                        'distance_in'            => $att->distance_in,
                        'distance_out'           => $att->distance_out,
                        'lat_in'                 => $att->lat_in,
                        'lng_in'                 => $att->lng_in,
                        'lat_out'                => $att->lat_out,
                        'lng_out'                => $att->lng_out,
                        'photo_in'               => $att->photo_in,
                        'photo_out'              => $att->photo_out,
                        'notes'                  => $att->notes,
                        'late_reason'            => $att->late_reason,
                        'late_photo'             => $att->late_photo,
                    ];
                } else {
                    $dailyRecords[$d] = null;
                }
            }

            $totalKehadiran = $hadirCount + $terlambatCount + $dinasLuarCount;
            $belumHadirCount = max(0, $effectiveWorkdays - $totalKehadiran - $sakitCount - $izinCount - $cutiCount - $alpaCount);
            $rate = round(($totalKehadiran / $effectiveWorkdays) * 100);

            return [
                'user_id'            => $u->id,
                'name'               => $u->name,
                'nip'                => $u->nip,
                'divisi'             => $u->divisi,
                'avatar'             => $u->avatar,
                'work_schedule'      => $schedule['work_start'] . ' - ' . $schedule['work_end'],
                'work_start'         => $schedule['work_start'],
                'work_end'           => $schedule['work_end'],
                'is_custom_schedule' => $schedule['is_custom'],
                'total_hadir'        => $hadirCount,
                'total_terlambat'    => $terlambatCount,
                'total_dinas_luar'   => $dinasLuarCount,
                'total_pulang_cepat' => $pulangCepatCount,
                'total_pure_ontime'  => $pureOntimeCount,
                'total_sakit'        => $sakitCount,
                'total_izin'         => $izinCount,
                'total_cuti'         => $cutiCount,
                'total_alpa'         => $alpaCount,
                'total_kehadiran'    => $totalKehadiran,
                'total_belum_hadir'  => $belumHadirCount,
                'total_hari_kerja'   => $effectiveWorkdays,
                'attendance_rate'    => min(100, $rate),
                'daily_records'      => $dailyRecords,
            ];
        });

        // Detail Harian pada Tanggal Terpilih ($selectedDate)
        $dailyAttendances = $monthlyAttendances->filter(fn($a) => $formatDate($a->date) === $selectedDate)->keyBy('user_id');
        $dailyReportData = $allUsers->map(function ($u) use ($dailyAttendances, $selectedDate) {
            $att = $dailyAttendances->get($u->id);
            $schedule = $u->getEffectiveWorkSchedule($selectedDate);

            // Cek kelengkapan presensi datang dan pulang
            $hasBothTimes = !empty($att?->time_in) && !empty($att?->time_out);

            $isPulangCepat = false;
            if ($att?->time_out && !empty($schedule['work_end'])) {
                $outTime = substr($att->time_out, 0, 5);
                $endTime = substr($schedule['work_end'], 0, 5);
                if ($outTime < $endTime) {
                    $isPulangCepat = true;
                }
            }
            
            $isPureOntime = false;
            if ($hasBothTimes && in_array($att?->status, ['hadir', 'dinas_luar']) && $att?->time_in && !empty($schedule['work_start'])) {
                $inTime = substr($att->time_in, 0, 5);
                $startTime = substr($schedule['work_start'], 0, 5);
                if ($inTime <= $startTime) {
                    $isPureOntime = true;
                }
            }

            return [
                'user_id'                => $u->id,
                'name'                   => $u->name,
                'nip'                    => $u->nip,
                'divisi'                 => $u->divisi,
                'avatar'                 => $u->avatar,
                'work_schedule'          => $schedule['work_start'] . ' - ' . $schedule['work_end'],
                'work_start'             => $schedule['work_start'],
                'work_end'               => $schedule['work_end'],
                'late_tolerance'         => $schedule['late_tolerance'],
                'is_custom_schedule'     => $schedule['is_custom'],
                'attendance_id'          => $att?->id,
                'time_in'                => $att?->time_in ? substr($att->time_in, 0, 5) : null,
                'time_out'               => $att?->time_out ? substr($att->time_out, 0, 5) : null,
                'distance_in'            => $att?->distance_in,
                'distance_out'           => $att?->distance_out,
                'lat_in'                 => $att?->lat_in,
                'lng_in'                 => $att?->lng_in,
                'lat_out'                => $att?->lat_out,
                'lng_out'                => $att?->lng_out,
                'status'                 => $att ? $att->status : 'belum_hadir',
                'is_complete'            => $hasBothTimes,
                'is_pulang_cepat'        => $isPulangCepat,
                'is_pure_ontime'         => $isPureOntime,
                'is_early_departure'     => (bool) ($att?->is_early_departure || $isPulangCepat),
                'early_departure_reason' => $att?->early_departure_reason,
                'approval_status'        => $att?->approval_status ?? 'approved',
                'approval_type'          => $att?->approval_type ?? 'none',
                'rejection_note'         => $att?->rejection_note,
                'attachment'             => $att?->attachment,
                'approved_by_name'       => $att?->approver?->name,
                'is_overtime'            => (bool) $att?->is_overtime,
                'overtime_minutes'       => $att?->overtime_minutes,
                'overtime_activity'      => $att?->overtime_activity,
                'photo_in'               => $att?->photo_in,
                'photo_out'              => $att?->photo_out,
                'notes'                  => $att?->notes,
                'late_reason'            => $att?->late_reason,
                'late_photo'             => $att?->late_photo,
            ];
        });

        // Statistik Bulanan (Hanya hitung hadir/terlambat/dinas_luar yang lengkap datang dan pulang)
        $totalUsers = $allUsers->count();
        $avgAttendanceRate = $totalUsers > 0 ? round($monthlyReportData->avg('attendance_rate')) : 0;
        $validMonthlyAttendances = $monthlyAttendances->filter(fn($a) => !empty($a->time_in) && !empty($a->time_out));

        $monthlyStats = [
            'total_pegawai'              => $totalUsers,
            'avg_attendance_rate'        => $avgAttendanceRate,
            'total_hadir_sebulan'        => $validMonthlyAttendances->where('status', 'hadir')->count(),
            'total_terlambat_sebulan'    => $validMonthlyAttendances->where('status', 'terlambat')->count(),
            'total_dinas_luar_sebulan'   => $validMonthlyAttendances->where('status', 'dinas_luar')->count(),
            'total_sakit_sebulan'        => $monthlyAttendances->where('status', 'sakit')->count(),
            'total_izin_sebulan'         => $monthlyAttendances->where('status', 'izin')->count(),
            'total_cuti_sebulan'         => $monthlyAttendances->where('status', 'cuti')->count(),
            'total_alpa_sebulan'         => $monthlyAttendances->where('status', 'alpa')->count(),
            'total_izin_sakit_sebulan'   => $monthlyAttendances->whereIn('status', ['izin', 'sakit', 'cuti'])->count(),
            'total_pulang_cepat_sebulan' => $monthlyReportData->sum('total_pulang_cepat'),
            'total_pending_approval'     => $monthlyAttendances->where('approval_status', 'pending')->count(),
            'total_belum_lengkap'        => $monthlyAttendances->filter(fn($a) => in_array($a->status, ['hadir', 'terlambat', 'dinas_luar']) && (empty($a->time_in) || empty($a->time_out)))->count(),
            'effective_workdays'         => $effectiveWorkdays,
        ];

        // Statistik Harian pada Tanggal Terpilih (Dihitung hadir jika absen datang dan pulang)
        $validDailyAttendances = $dailyAttendances->filter(fn($a) => !empty($a->time_in) && !empty($a->time_out));
        $belumLengkapCount = $dailyAttendances->filter(fn($a) => in_array($a->status, ['hadir', 'terlambat', 'dinas_luar']) && (empty($a->time_in) || empty($a->time_out)))->count();
        $dailyIzinSakitAlpaCount = $dailyAttendances->whereIn('status', ['izin', 'sakit', 'cuti', 'alpa'])->count();

        $dailyStats = [
            'total_pegawai'    => $totalUsers,
            'hadir'            => $validDailyAttendances->where('status', 'hadir')->count(),
            'terlambat'        => $validDailyAttendances->where('status', 'terlambat')->count(),
            'dinas_luar'       => $validDailyAttendances->where('status', 'dinas_luar')->count(),
            'sakit'            => $dailyAttendances->where('status', 'sakit')->count(),
            'izin'             => $dailyAttendances->where('status', 'izin')->count(),
            'cuti'             => $dailyAttendances->where('status', 'cuti')->count(),
            'alpa'             => $dailyAttendances->where('status', 'alpa')->count(),
            'izin_sakit'       => $dailyAttendances->whereIn('status', ['izin', 'sakit', 'cuti'])->count(),
            'pulang_cepat'     => $dailyReportData->where('is_pulang_cepat', true)->where('is_complete', true)->count(),
            'pending_approval' => $dailyAttendances->where('approval_status', 'pending')->count(),
            'belum_lengkap'    => $belumLengkapCount,
            'belum_hadir'      => max(0, $totalUsers - ($validDailyAttendances->count() + $dailyIzinSakitAlpaCount + $belumLengkapCount)),
        ];

        // Daftar Seluruh Permohonan yang Menunggu Review di Bulan Terpilih
        $pendingApprovals = $monthlyAttendances->where('approval_status', 'pending')
            ->map(function ($att) use ($allUsers, $formatDate) {
                $u = $allUsers->firstWhere('id', $att->user_id) ?? $att->user;
                $dateStr = $formatDate($att->date);
                $schedule = $u ? $u->getEffectiveWorkSchedule($dateStr) : null;
                return [
                    'id'                     => $att->id,
                    'attendance_id'          => $att->id,
                    'user_id'                => $att->user_id,
                    'userName'               => $u?->name ?? 'Pegawai',
                    'name'                   => $u?->name ?? 'Pegawai',
                    'nip'                    => $u?->nip,
                    'divisi'                 => $u?->divisi,
                    'avatar'                 => $u?->avatar,
                    'date'                   => $dateStr,
                    'formatted_date'         => Carbon::parse($dateStr)->locale('id')->isoFormat('dddd, D MMMM Y'),
                    'status'                 => $att->status,
                    'time_in'                => $att->time_in ? substr($att->time_in, 0, 5) : null,
                    'time_out'               => $att->time_out ? substr($att->time_out, 0, 5) : null,
                    'is_early_departure'     => (bool) $att->is_early_departure,
                    'early_departure_reason' => $att->early_departure_reason,
                    'approval_status'        => $att->approval_status,
                    'approval_type'          => $att->approval_type,
                    'notes'                  => $att->notes,
                    'attachment'             => $att->attachment,
                    'work_schedule'          => $schedule ? ($schedule['work_start'] . ' - ' . $schedule['work_end']) : '-',
                ];
            })->values();

        // Terapkan Filter Status pada data tabel
        if ($statusFilter) {
            if ($statusFilter === 'pending') {
                $dailyReportData = $dailyReportData->where('approval_status', 'pending')->values();
                $monthlyReportData = $monthlyReportData->filter(function ($row) {
                    return collect($row['daily_records'])->contains(fn($r) => $r && ($r['approval_status'] ?? null) === 'pending');
                })->values();
            } elseif ($statusFilter === 'belum_lengkap') {
                $dailyReportData = $dailyReportData->where('is_complete', false)->whereIn('status', ['hadir', 'terlambat', 'dinas_luar'])->values();
                $monthlyReportData = $monthlyReportData->filter(function ($row) {
                    return collect($row['daily_records'])->contains(fn($r) => $r && in_array($r['status'] ?? '', ['hadir', 'terlambat', 'dinas_luar']) && empty($r['is_complete']));
                })->values();
            } elseif (in_array($statusFilter, ['hadir', 'terlambat', 'dinas_luar', 'sakit', 'izin', 'cuti', 'alpa'])) {
                $dailyReportData = $dailyReportData->where('status', $statusFilter)->values();
                $monthlyReportData = $monthlyReportData->filter(function ($row) use ($statusFilter) {
                    $key = 'total_' . $statusFilter;
                    return ($row[$key] ?? 0) > 0;
                })->values();
            } else {
                $dailyReportData = $dailyReportData->where('status', $statusFilter)->values();
            }
        }

        $divisions = Division::orderBy('name')->get();

        $settings = Setting::allCached();
        $officeLocation = [
            'latitude'       => (float) ($settings['presensi_latitude'] ?? -7.7956),
            'longitude'      => (float) ($settings['presensi_longitude'] ?? 110.3695),
            'radius_meters'  => (int) ($settings['presensi_radius_meters'] ?? 100),
            'work_start'     => $settings['presensi_work_start'] ?? '07:00',
            'work_end'       => $settings['presensi_work_end'] ?? '15:00',
            'late_tolerance' => (int) ($settings['presensi_late_tolerance'] ?? 15),
        ];

        // Cek apakah tanggal terpilih merupakan Jadwal Khusus
        $selectedSpecial = $activeSpecialSchedules->first(function ($s) use ($selectedDate) {
            $start = $s->start_date ? $s->start_date->format('Y-m-d') : null;
            $end = $s->end_date ? $s->end_date->format('Y-m-d') : null;
            return $start && $end && $selectedDate >= $start && $selectedDate <= $end;
        });
        $selectedDateSpecial = $selectedSpecial ? [
            'name'           => $selectedSpecial->name,
            'time_in'        => $selectedSpecial->time_in ? substr($selectedSpecial->time_in, 0, 5) : null,
            'time_out'       => $selectedSpecial->time_out ? substr($selectedSpecial->time_out, 0, 5) : null,
            'late_tolerance' => $selectedSpecial->late_tolerance,
        ] : null;

        return Inertia::render('Admin/Attendance/Index', [
            'monthlyReportData'   => $monthlyReportData,
            'dailyReportData'     => $dailyReportData,
            'monthlyStats'        => $monthlyStats,
            'dailyStats'          => $dailyStats,
            'pendingApprovals'    => $pendingApprovals,
            'daysList'            => $daysList,
            'daysInMonth'         => $daysInMonth,
            'selectedDateSpecial' => $selectedDateSpecial,
            'officeLocation'      => $officeLocation,
            'filters'           => [
                'month'     => $currentMonth,
                'date'      => $selectedDate,
                'view_mode' => $viewMode,
                'division'  => $divisionFilter,
                'status'    => $statusFilter,
                'search'    => $search,
            ],
            'formattedMonth'    => $monthCarbon->locale('id')->isoFormat('MMMM Y'),
            'formattedDate'     => Carbon::parse($selectedDate)->locale('id')->isoFormat('dddd, D MMMM Y'),
            'divisions'         => $divisions,
            'allUsers'          => $allUsers->map(fn($u) => ['id' => $u->id, 'name' => $u->name, 'nip' => $u->nip, 'divisi' => $u->divisi]),
            'kiosk_token'       => Setting::get('kiosk_api_token'),
            'isSuperadmin'      => (bool) (auth()->user()?->isActualSuperadmin() || auth()->user()?->hasRole('superadmin')),
            'isAdmin'           => (bool) (auth()->user()?->hasRole('admin') || auth()->user()?->hasRole('superadmin') || auth()->user()?->isActualSuperadmin()),
        ]);
    }

    /**
     * Ekspor rekap presensi ke file Excel (.xlsx)
     */
    public function export(Request $request)
    {
        $type = $request->input('type', 'monthly'); // 'monthly' | 'daily' | 'tugas_luar'
        $currentMonth = $request->input('month', Carbon::today()->format('Y-m'));
        $date = $request->input('date', Carbon::today()->format('Y-m-d'));
        $divisionFilter = $request->input('division');
        $userToNotify = auth()->user();

        // Dispatch Job ke Background Queue
        \App\Jobs\ProcessAttendanceExport::dispatch($type, $currentMonth, $date, $divisionFilter, $userToNotify);

        return redirect()->back()->with('success', 'Laporan sedang digenerate di background. Silakan cek menu Pesan/Notifikasi dalam beberapa menit untuk mengunduh.');
    }

    /**
     * Ekspor rekap presensi ke file PDF (Matriks Bulanan & Detail Harian)
     */
    public function exportPdf(Request $request)
    {
        @ini_set('memory_limit', '512M');
        @set_time_limit(120);

        $type = $request->input('type', 'monthly'); // 'monthly' | 'daily'
        $currentMonth = $request->input('month', Carbon::today()->format('Y-m'));
        $date = $request->input('date', Carbon::today()->format('Y-m-d'));
        $divisionFilter = $request->input('division');

        try {
            $monthCarbon = Carbon::parse($currentMonth . '-01');
        } catch (\Exception $e) {
            $currentMonth = Carbon::today()->format('Y-m');
            $monthCarbon = Carbon::parse($currentMonth . '-01');
        }

        $startOfMonth = $monthCarbon->copy()->startOfMonth()->format('Y-m-d');
        $endOfMonth = $monthCarbon->copy()->endOfMonth()->format('Y-m-d');
        $daysInMonth = $monthCarbon->daysInMonth;

        $formatDate = function ($d) {
            if ($d instanceof \Carbon\Carbon) {
                return $d->format('Y-m-d');
            }
            return substr((string) $d, 0, 10);
        };

        $userQuery = User::whereIn('id', User::getNonAdminUserIds());
        if ($divisionFilter) {
            $userQuery->where('divisi', $divisionFilter);
        }
        $allUsers = $userQuery->with('dutySchedules')->orderBy('name')->get();

        $monthlyAttendances = Attendance::with('approver')->whereBetween('date', [$startOfMonth, $endOfMonth])
            ->whereIn('user_id', $allUsers->pluck('id'))
            ->get();

        $activeSpecialSchedules = SpecialSchedule::getActiveCached();

        if ($type === 'daily') {
            $dailyAttendances = $monthlyAttendances->filter(fn($a) => $formatDate($a->date) === $date)->keyBy('user_id');
            
            $dailyReportData = $allUsers->map(function ($u) use ($dailyAttendances, $date) {
                $att = $dailyAttendances->get($u->id);
                $schedule = $u->getEffectiveWorkSchedule($date);

                $isPulangCepat = false;
                if ($att?->time_out && !empty($schedule['work_end'])) {
                    $outTime = substr($att->time_out, 0, 5);
                    $endTime = substr($schedule['work_end'], 0, 5);
                    if ($outTime < $endTime) {
                        $isPulangCepat = true;
                    }
                }

                $notes = $att?->notes;
                if ($att?->late_reason) {
                    $lateText = "Terlambat: {$att->late_reason}";
                    $notes = $notes ? "{$notes} | {$lateText}" : $lateText;
                }
                if ($att?->is_early_departure && $att?->early_departure_reason) {
                    $edText = "Pulang Mendahului: {$att->early_departure_reason}";
                    $notes = $notes ? "{$notes} | {$edText}" : $edText;
                }

                return [
                    'name'            => $u->name,
                    'nip'             => $u->nip,
                    'divisi'          => $u->divisi,
                    'work_schedule'   => ($schedule['work_start'] ?? '07:00') . ' - ' . ($schedule['work_end'] ?? '15:00'),
                    'time_in'         => $att?->time_in ? substr($att->time_in, 0, 5) : null,
                    'time_out'        => $att?->time_out ? substr($att->time_out, 0, 5) : null,
                    'status'          => $att ? $att->status : 'belum_hadir',
                    'is_pulang_cepat' => $isPulangCepat,
                    'notes'           => $notes,
                ];
            });

            // Cek jadwal khusus aktif pada tanggal terpilih
            $selectedSpecial = $activeSpecialSchedules->first(function ($s) use ($date) {
                $start = $s->start_date ? $s->start_date->format('Y-m-d') : null;
                $end = $s->end_date ? $s->end_date->format('Y-m-d') : null;
                return $start && $end && $date >= $start && $date <= $end;
            });
            $selectedDateSpecial = $selectedSpecial ? [
                'name'           => $selectedSpecial->name,
                'time_in'        => substr($selectedSpecial->time_in, 0, 5),
                'time_out'       => substr($selectedSpecial->time_out, 0, 5),
                'late_tolerance' => $selectedSpecial->late_tolerance,
            ] : null;

            $formattedDate = Carbon::parse($date)->locale('id')->isoFormat('dddd, D MMMM Y');

            $pdf = Pdf::setOptions(['isHtml5ParserEnabled' => true, 'isRemoteEnabled' => false])
                ->loadView('pdf.attendance-daily', [
                    'dailyReportData'     => $dailyReportData,
                    'formattedDate'       => $formattedDate,
                    'selectedDateSpecial' => $selectedDateSpecial,
                    'divisionFilter'      => $divisionFilter,
                ]);
            $pdf->setPaper('A4', 'portrait');

            $fileName = "Rekap_Presensi_Harian_" . str_replace('-', '', $date) . ".pdf";
            return $pdf->stream($fileName);
        }

        // Mode Rekap Bulanan Matriks (Default)
        $today = Carbon::today();
        $isCurrentMonth = ($today->format('Y-m') === $currentMonth);
        $effectiveEndDay = $isCurrentMonth ? $today->day : $daysInMonth;

        $workdaysCount = 0;
        $daysList = [];
        $specialSchedulesList = [];

        $holidayMap = \App\Models\Holiday::getActiveDatesMap();
        for ($d = 1; $d <= $daysInMonth; $d++) {
            $dateObj = Carbon::parse($currentMonth . '-' . str_pad($d, 2, '0', STR_PAD_LEFT));
            $isWeekend = $dateObj->isWeekend();
            $isPastOrToday = ($d <= $effectiveEndDay);
            $targetDateStr = $dateObj->format('Y-m-d');
            $isHoliday = isset($holidayMap[$targetDateStr]);

            $matchedSpecial = $activeSpecialSchedules->first(function ($s) use ($targetDateStr) {
                $start = $s->start_date ? $s->start_date->format('Y-m-d') : null;
                $end = $s->end_date ? $s->end_date->format('Y-m-d') : null;
                return $start && $end && $targetDateStr >= $start && $targetDateStr <= $end;
            });

            if (!$isWeekend && !$isHoliday && $isPastOrToday) {
                $workdaysCount++;
            }

            if ($matchedSpecial && !isset($specialSchedulesList[$matchedSpecial->id])) {
                $specialSchedulesList[$matchedSpecial->id] = [
                    'name'     => $matchedSpecial->name,
                    'time_in'  => substr($matchedSpecial->time_in, 0, 5),
                    'time_out' => substr($matchedSpecial->time_out, 0, 5),
                ];
            }

            $daysList[] = [
                'day'                    => $d,
                'date'                   => $targetDateStr,
                'day_name'               => $dateObj->locale('id')->isoFormat('dd'),
                'is_weekend'             => $isWeekend,
                'is_holiday'             => $isHoliday,
                'holiday_name'           => $holidayMap[$targetDateStr] ?? null,
                'is_today'               => $dateObj->isToday(),
                'is_special'             => (bool) $matchedSpecial,
                'special_name'           => $matchedSpecial?->name,
            ];
        }

        $effectiveWorkdays = max(1, $workdaysCount);

        $monthlyReportData = $allUsers->map(function ($u) use ($monthlyAttendances, $effectiveWorkdays, $daysInMonth, $currentMonth, $formatDate) {
            $userAtts = $monthlyAttendances->where('user_id', $u->id)->keyBy(fn($a) => $formatDate($a->date));
            $schedule = $u->getEffectiveWorkSchedule();

            $hadirCount = 0;
            $terlambatCount = 0;
            $dinasLuarCount = 0;
            $pulangCepatCount = 0;
            $pureOntimeCount = 0;
            $sakitCount = 0;
            $izinCount = 0;
            $cutiCount = 0;
            $alpaCount = 0;

            $dailyRecords = [];
            for ($d = 1; $d <= $daysInMonth; $d++) {
                $dateKey = $currentMonth . '-' . str_pad($d, 2, '0', STR_PAD_LEFT);
                $att = $userAtts->get($dateKey);

                if ($att) {
                    $hasBothTimes = !empty($att->time_in) && !empty($att->time_out);
                    if ($hasBothTimes) {
                        if ($att->status === 'hadir') $hadirCount++;
                        elseif ($att->status === 'terlambat') $terlambatCount++;
                        elseif ($att->status === 'dinas_luar') $dinasLuarCount++;
                    }

                    if ($att->status === 'sakit') $sakitCount++;
                    elseif ($att->status === 'izin') $izinCount++;
                    elseif ($att->status === 'cuti') $cutiCount++;
                    elseif ($att->status === 'alpa') $alpaCount++;

                    $daySchedule = $u->getEffectiveWorkSchedule($dateKey);
                    $isPulangCepat = false;
                    if ($att->time_out && !empty($daySchedule['work_end'])) {
                        $outTime = substr($att->time_out, 0, 5);
                        $endTime = substr($daySchedule['work_end'], 0, 5);
                        if ($outTime < $endTime) {
                            $isPulangCepat = true;
                            if ($hasBothTimes) $pulangCepatCount++;
                        }
                    }

                    $isPureOntime = false;
                    if ($hasBothTimes && in_array($att->status, ['hadir', 'dinas_luar']) && $att->time_in && !empty($daySchedule['work_start'])) {
                        $inTime = substr($att->time_in, 0, 5);
                        $startTime = substr($daySchedule['work_start'], 0, 5);
                        if ($inTime <= $startTime) {
                            $isPureOntime = true;
                            $pureOntimeCount++;
                        }
                    }

                    $dailyRecords[$d] = [
                        'status'          => $att->status,
                        'time_in'         => $att->time_in ? substr($att->time_in, 0, 5) : null,
                        'time_out'        => $att->time_out ? substr($att->time_out, 0, 5) : null,
                        'is_complete'     => $hasBothTimes,
                        'is_pulang_cepat' => $isPulangCepat,
                        'is_pure_ontime'  => $isPureOntime,
                    ];
                } else {
                    $dailyRecords[$d] = null;
                }
            }

            $totalKehadiran = $hadirCount + $terlambatCount + $dinasLuarCount;
            $rate = round(($totalKehadiran / $effectiveWorkdays) * 100);

            return [
                'name'               => $u->name,
                'nip'                => $u->nip,
                'divisi'             => $u->divisi,
                'total_hadir'        => $hadirCount,
                'total_terlambat'    => $terlambatCount,
                'total_dinas_luar'   => $dinasLuarCount,
                'total_pulang_cepat' => $pulangCepatCount,
                'total_pure_ontime'  => $pureOntimeCount,
                'total_sakit'        => $sakitCount,
                'total_izin'         => $izinCount,
                'total_cuti'         => $cutiCount,
                'total_alpa'         => $alpaCount,
                'total_kehadiran'    => $totalKehadiran,
                'attendance_rate'    => min(100, $rate),
                'daily_records'      => $dailyRecords,
            ];
        });

        $monthName = $monthCarbon->locale('id')->isoFormat('MMMM Y');

        $pdf = Pdf::setOptions(['isHtml5ParserEnabled' => true, 'isRemoteEnabled' => false])
            ->loadView('pdf.attendance-monthly', [
                'monthlyReportData'    => $monthlyReportData,
                'daysList'             => $daysList,
                'monthName'            => $monthName,
                'divisionFilter'       => $divisionFilter,
                'specialSchedulesList' => array_values($specialSchedulesList),
            ]);
        $pdf->setPaper('A4', 'landscape');

        $fileName = "Rekap_Presensi_Bulanan_" . str_replace('-', '', $currentMonth) . ".pdf";
        return $pdf->stream($fileName);
    }

    /**
     * Update titik koordinat GPS & radius sekolah oleh Admin
     */
    public function updateLocation(Request $request)
    {
        $data = $request->validate([
            'latitude'       => 'required|numeric|between:-90,90',
            'longitude'      => 'required|numeric|between:-180,180',
            'radius_meters'  => 'required|numeric|min:10|max:10000',
            'work_start'     => 'nullable|string|max:10',
            'work_end'       => 'nullable|string|max:10',
            'late_tolerance' => 'nullable|numeric|min:0|max:120',
        ]);

        Setting::updateOrCreate(['key' => 'presensi_latitude'], ['value' => (string) $data['latitude']]);
        Setting::updateOrCreate(['key' => 'presensi_longitude'], ['value' => (string) $data['longitude']]);
        Setting::updateOrCreate(['key' => 'presensi_radius_meters'], ['value' => (string) $data['radius_meters']]);

        if (isset($data['work_start'])) {
            Setting::updateOrCreate(['key' => 'presensi_work_start'], ['value' => (string) $data['work_start']]);
        }
        if (isset($data['work_end'])) {
            Setting::updateOrCreate(['key' => 'presensi_work_end'], ['value' => (string) $data['work_end']]);
        }
        if (isset($data['late_tolerance'])) {
            Setting::updateOrCreate(['key' => 'presensi_late_tolerance'], ['value' => (string) $data['late_tolerance']]);
        }

        return redirect()->back()->with('success', 'Titik koordinat dan radius sekolah berhasil disimpan.');
    }

    /**
     * Edit / Simpan Presensi Masuk & Pulang User (Khusus Superadmin)
     */
    public function updateRecord(Request $request)
    {
        $currentUser = auth()->user();
        if (!$currentUser->isActualSuperadmin() && !$currentUser->hasRole('superadmin')) {
            abort(403, 'Hanya Superadmin yang memiliki hak akses mengedit presensi pegawai.');
        }

        $data = $request->validate([
            'user_id'   => 'required|exists:users,id',
            'date'      => 'required|date',
            'time_in'   => ['nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/'],
            'time_out'  => ['nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/'],
            'status'    => 'required|in:hadir,terlambat,dinas_luar,izin,sakit,alpa,cuti',
            'notes'     => 'nullable|string|max:500',
        ]);

        $user = User::findOrFail($data['user_id']);

        $dateStr = Carbon::parse($data['date'])->format('Y-m-d');
        
        // Safely parse time, handling 'HH:MM' or 'HH:MM:SS'
        $timeIn = !empty($data['time_in']) ? (strlen($data['time_in']) === 5 ? $data['time_in'] . ':00' : Carbon::parse($data['time_in'])->format('H:i:s')) : null;
        $timeOut = !empty($data['time_out']) ? (strlen($data['time_out']) === 5 ? $data['time_out'] . ':00' : Carbon::parse($data['time_out'])->format('H:i:s')) : null;

        $updateData = [
            'time_in'  => $timeIn,
            'time_out' => $timeOut,
            'status'   => $data['status'],
            'notes'    => $data['notes'],
        ];

        // Jika diset hadir oleh superadmin, bersihkan status terlambat & pulang cepat
        if ($data['status'] === 'hadir') {
            $updateData['is_early_departure'] = false;
            $updateData['early_departure_reason'] = null;
            $updateData['late_reason'] = null;
            $updateData['late_photo'] = null;
        }

        $attendance = Attendance::updateOrCreate(
            [
                'user_id' => $data['user_id'],
                'date'    => $dateStr,
            ],
            $updateData
        );

        $formattedDate = Carbon::parse($data['date'])->locale('id')->isoFormat('D MMMM Y');
        return redirect()->back()->with('success', "Presensi {$user->name} tanggal {$formattedDate} berhasil disimpan oleh Superadmin.");
    }

    /**
     * Input Status Ketidakhadiran (Sakit/Izin/Alpa) oleh Admin
     * Admin biasa bisa menggunakan ini; superadmin sudah punya updateRecord.
     */
    public function storeLeave(Request $request)
    {
        $currentUser = auth()->user();
        // Hanya admin dan superadmin
        if (!$currentUser->hasRole('admin') && !$currentUser->hasRole('superadmin') && !$currentUser->isActualSuperadmin()) {
            abort(403, 'Hanya Admin atau Superadmin yang dapat menginput status ketidakhadiran pegawai.');
        }

        $data = $request->validate([
            'user_id'    => 'required|exists:users,id',
            'date'       => 'required|date',
            'status'     => 'required|in:sakit,izin,cuti,alpa',
            'notes'      => 'nullable|string|max:1000',
            'attachment' => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:5120',
        ]);

        $user = User::findOrFail($data['user_id']);
        $dateStr = Carbon::parse($data['date'])->format('Y-m-d');

        // Handle upload lampiran (opsional)
        $attachmentPath = null;
        if ($request->hasFile('attachment')) {
            $attachmentPath = $request->file('attachment')->store('attendance/attachments', 'private');
        }

        $updateData = [
            'status'          => $data['status'],
            'notes'           => $data['notes'] ?? null,
            'time_in'         => null,
            'time_out'        => null,
            'approval_status' => 'approved',
            'approval_type'   => in_array($data['status'], ['sakit', 'izin', 'cuti']) ? $data['status'] : 'none',
            'approved_by'     => $currentUser->id,
            'approved_at'     => now(),
        ];

        if ($attachmentPath) {
            $updateData['attachment'] = $attachmentPath;
        }

        Attendance::updateOrCreate(
            ['user_id' => $user->id, 'date' => $dateStr],
            $updateData
        );

        $formattedDate = Carbon::parse($dateStr)->locale('id')->isoFormat('D MMMM Y');
        $statusLabel = ['sakit' => 'Sakit', 'izin' => 'Izin', 'cuti' => 'Cuti', 'alpa' => 'Alpa'][$data['status']] ?? $data['status'];

        return redirect()->back()->with('success', "Status {$statusLabel} untuk {$user->name} tanggal {$formattedDate} berhasil disimpan.");
    }

    /**
     * Hapus Record Presensi User (Khusus Superadmin)
     */
    public function deleteRecord($id)
    {
        $currentUser = auth()->user();
        if (!$currentUser->isActualSuperadmin() && !$currentUser->hasRole('superadmin')) {
            abort(403, 'Hanya Superadmin yang memiliki hak akses menghapus presensi pegawai.');
        }

        $attendance = Attendance::findOrFail($id);
        $userName = $attendance->user?->name ?? 'Pegawai';
        $formattedDate = Carbon::parse($attendance->date)->locale('id')->isoFormat('D MMMM Y');
        
        $attendance->delete();

        return redirect()->back()->with('success', "Data presensi {$userName} pada {$formattedDate} berhasil dihapus.");
    }

    /**
     * Menyetujui atau Menolak Permohonan Izin / Sakit / Pulang Mendahului
     */
    public function updateApproval(Request $request)
    {
        $data = $request->validate([
            'attendance_id'   => 'required|exists:attendances,id',
            'approval_status' => 'required|in:approved,rejected',
            'rejection_note'  => 'required_if:approval_status,rejected|nullable|string|max:1000',
        ], [
            'rejection_note.required_if' => 'Keterangan alasan penolakan wajib diisi jika izin ditolak.',
        ]);

        $attendance = Attendance::findOrFail($data['attendance_id']);
        $attendance->update([
            'approval_status' => $data['approval_status'],
            'rejection_note'  => $data['approval_status'] === 'rejected' ? $data['rejection_note'] : null,
            'approved_by'     => auth()->id(),
            'approved_at'     => Carbon::now(),
        ]);

        $statusText = $data['approval_status'] === 'approved' ? 'disetujui' : 'ditolak';
        $userName = $attendance->user?->name ?? 'Pegawai';
        return redirect()->back()->with('success', "Permohonan izin {$userName} berhasil {$statusText}.");
    }
}

