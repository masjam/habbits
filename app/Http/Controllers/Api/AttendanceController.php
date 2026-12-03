<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\Setting;
use App\Services\Base64ImageService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AttendanceController extends Controller
{
    /**
     * Data presensi hari ini, riwayat bulanan, statistik, jadwal, dan lokasi kantor.
     */
    public function index(Request $request)
    {
        $user = Auth::user();
        $today = Carbon::today()->format('Y-m-d');

        $todayAttendance = Attendance::where('user_id', $user->id)
            ->where('date', $today)
            ->first();

        $month = $request->input('month', Carbon::now()->format('Y-m'));
        try {
            $monthCarbon = Carbon::parse($month . '-01');
        } catch (\Throwable $e) {
            $monthCarbon = Carbon::now()->startOfMonth();
            $month = $monthCarbon->format('Y-m');
        }

        $monthlyAttendances = Attendance::where('user_id', $user->id)
            ->whereBetween('date', [
                $monthCarbon->copy()->startOfMonth()->format('Y-m-d'),
                $monthCarbon->copy()->endOfMonth()->format('Y-m-d'),
            ])
            ->orderBy('date', 'desc')
            ->get();

        $validAttendances = $monthlyAttendances->filter(fn($a) => !empty($a->time_in) && !empty($a->time_out));
        $stats = [
            'total_hadir'      => $validAttendances->where('status', 'hadir')->count(),
            'total_terlambat'  => $validAttendances->where('status', 'terlambat')->count(),
            'total_dinas_luar' => $validAttendances->where('status', 'dinas_luar')->count(),
            'total_izin_sakit' => $monthlyAttendances->whereIn('status', ['izin', 'sakit'])->count(),
        ];

        $office = $this->resolveOfficeAndSchedule($user, $today);

        return response()->json([
            'success' => true,
            'message' => 'Data presensi berhasil diambil.',
            'data' => [
                'todayAttendance'    => $todayAttendance,
                'monthlyAttendances' => $monthlyAttendances,
                'stats'              => $stats,
                'currentMonth'       => $month,
                'schedule'           => $office['schedule'],
                'officeLocation'     => [
                    'latitude'  => $office['latitude'],
                    'longitude' => $office['longitude'],
                    'radius'    => $office['radius'],
                ],
                'serverTime'         => Carbon::now()->format('H:i:s'),
                'serverDate'         => Carbon::now()->locale('id')->isoFormat('dddd, D MMMM Y'),
                'whatsapp_target'    => Setting::get('presensi_whatsapp_target'),
                'attendance_modes'   => [
                    'gps'         => $this->isGpsAttendanceEnabled(),
                    'rfid'        => $this->isSettingEnabled('attendance_mode_rfid'),
                    'fingerprint' => $this->isSettingEnabled('attendance_mode_fingerprint'),
                ],
            ],
        ]);
    }

    private function isSettingEnabled(string $key, bool $default = false): bool
    {
        $val = Setting::get($key);
        if ($val === null) {
            return $default;
        }
        return $val === '1' || $val === 'true' || $val === true;
    }

    private function isGpsAttendanceEnabled(): bool
    {
        return $this->isSettingEnabled('attendance_mode_gps', true);
    }

    /**
     * Presensi Masuk (Check-in).
     */
    public function checkIn(Request $request)
    {
        if (!$this->isGpsAttendanceEnabled()) {
            return response()->json([
                'success' => false,
                'message' => 'Presensi berbasis GPS sedang dinonaktifkan oleh admin.',
            ], 422);
        }

        $user = Auth::user();
        $today = Carbon::today()->format('Y-m-d');

        $existing = Attendance::where('user_id', $user->id)->where('date', $today)->first();
        if ($existing && $existing->time_in) {
            return response()->json([
                'success' => false,
                'message' => 'Anda sudah melakukan presensi masuk hari ini.',
            ], 422);
        }

        $request->validate([
            'latitude'    => 'required|numeric',
            'longitude'   => 'required|numeric',
            'photo'       => 'required|string',
            'notes'       => 'nullable|string|max:500',
            'late_reason' => 'nullable|string|max:500',
            'late_photo'  => 'nullable|string',
        ], [
            'photo.required' => 'Untuk keamanan dan mencegah Fake GPS, presensi wajib menyertakan foto selfie kamera secara langsung.',
        ]);

        $office = $this->resolveOfficeAndSchedule($user, $today);
        $distance = $this->calculateDistance(
            (float) $request->latitude,
            (float) $request->longitude,
            $office['latitude'],
            $office['longitude']
        );

        $isInsideRadius = $distance <= $office['radius'];
        $latePhotoPath = null;
        $lateReason = null;
        $status = 'hadir';

        if (!$isInsideRadius) {
            $status = 'dinas_luar';
        } else {
            $schedule = $office['schedule'];
            $workStartTime = Carbon::parse($today . ' ' . $schedule['work_start']);
            $toleranceLimit = $workStartTime->copy()->addMinutes((int) $schedule['late_tolerance'])->endOfMinute();

            if (Carbon::now()->greaterThan($toleranceLimit)) {
                $status = 'terlambat';
                $lateReason = trim($request->late_reason ?? $request->notes ?? '');
                if (empty($lateReason)) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Presensi terlambat wajib menyertakan catatan alasan keterlambatan.',
                    ], 422);
                }

                if ($request->late_photo) {
                    $latePhotoPath = Base64ImageService::store($request->late_photo, 'attendances', 'late', 'photo', 'private');
                }
            }
        }

        $photoPath = Base64ImageService::store($request->photo, 'attendances', 'checkin', 'photo', 'private');

        $attendance = Attendance::updateOrCreate(
            ['user_id' => $user->id, 'date' => $today],
            [
                'time_in'     => Carbon::now()->format('H:i:s'),
                'lat_in'      => $request->latitude,
                'lng_in'      => $request->longitude,
                'distance_in' => $distance,
                'photo_in'    => $photoPath,
                'status'      => $status,
                'notes'       => $request->notes,
                'late_reason' => $lateReason,
                'late_photo'  => $latePhotoPath,
            ]
        );

        $msg = $isInsideRadius
            ? ($status === 'terlambat'
                ? "Presensi masuk terlambat berhasil dicatat dengan alasan: {$lateReason}."
                : "Presensi masuk berhasil (hadir tepat waktu, jarak {$distance}m).")
            : "Presensi dinas luar berhasil dicatat dengan verifikasi foto selfie (jarak {$distance}m).";

        return response()->json([
            'success' => true,
            'message' => $msg,
            'data'    => $attendance,
        ]);
    }

    /**
     * Presensi Pulang (Check-out).
     */
    public function checkOut(Request $request)
    {
        if (!$this->isGpsAttendanceEnabled()) {
            return response()->json([
                'success' => false,
                'message' => 'Presensi berbasis GPS sedang dinonaktifkan oleh admin.',
            ], 422);
        }

        $user = Auth::user();
        $today = Carbon::today()->format('Y-m-d');

        $attendance = Attendance::where('user_id', $user->id)->where('date', $today)->first();
        if (!$attendance || !$attendance->time_in) {
            return response()->json([
                'success' => false,
                'message' => 'Anda belum melakukan presensi masuk hari ini.',
            ], 422);
        }

        $request->validate([
            'latitude'               => 'required|numeric',
            'longitude'              => 'required|numeric',
            'photo'                  => 'required|string',
            'is_overtime'            => 'nullable|boolean',
            'overtime_activity'      => 'nullable|string|max:1000',
            'early_departure_reason' => 'nullable|string|max:1000',
            'is_dinas_luar'          => 'nullable|boolean',
            'dinas_luar_notes'       => 'nullable|string|max:1000',
        ], [
            'photo.required' => 'Untuk keamanan dan mencegah Fake GPS, presensi pulang wajib menyertakan foto selfie kamera secara langsung.',
        ]);

        $office = $this->resolveOfficeAndSchedule($user, $today);
        $schedule = $office['schedule'];
        $distance = $this->calculateDistance(
            (float) $request->latitude,
            (float) $request->longitude,
            $office['latitude'],
            $office['longitude']
        );

        $now = Carbon::now();
        $isOvertime = false;
        $overtimeMinutes = null;
        $overtimeActivity = null;
        $isEarlyDeparture = false;
        $earlyDepartureReason = null;
        $approvalStatus = $attendance->approval_status ?? 'approved';
        $approvalType = $attendance->approval_type ?? 'none';
        $status = $attendance->status;
        $notes = $attendance->notes;

        $isDinasLuar = $request->boolean('is_dinas_luar') && $distance > $office['radius'];
        if ($isDinasLuar) {
            $status = 'dinas_luar';
            $newNote = 'Tugas Luar (Pulang): ' . $request->input('dinas_luar_notes');
            $notes = $notes ? $notes . ' | ' . $newNote : $newNote;
        }

        if (!empty($schedule['work_end']) && !$isDinasLuar) {
            $workEndTime = Carbon::parse($today . ' ' . $schedule['work_end']);

            if ($now->lessThan($workEndTime)) {
                $earlyReason = trim((string) $request->input('early_departure_reason'));
                if (empty($earlyReason)) {
                    return response()->json([
                        'success' => false,
                        'message' => "Anda pulang mendahului jadwal ({$schedule['work_end']}). Wajib menuliskan keterangan alasan izin pulang mendahului.",
                    ], 422);
                }
                $isEarlyDeparture = true;
                $earlyDepartureReason = $earlyReason;
                $approvalType = 'pulang_mendahului';
                $approvalStatus = 'pending';
            }

            if ($now->greaterThan($workEndTime)) {
                $minutesPast = (int) $workEndTime->diffInMinutes($now);
                if ($minutesPast > 60 && $request->boolean('is_overtime')) {
                    $isOvertime = true;
                    $overtimeMinutes = $minutesPast;
                    $overtimeActivity = $request->input('overtime_activity');
                }
            }
        }

        $photoPath = Base64ImageService::store($request->photo, 'attendances', 'checkout', 'photo', 'private');

        $attendance->update([
            'time_out'               => $now->format('H:i:s'),
            'lat_out'                => $request->latitude,
            'lng_out'                => $request->longitude,
            'distance_out'           => $distance,
            'photo_out'              => $photoPath,
            'status'                 => $status,
            'notes'                  => $notes,
            'is_overtime'            => $isOvertime,
            'overtime_minutes'       => $overtimeMinutes,
            'overtime_activity'      => $overtimeActivity,
            'is_early_departure'     => $isEarlyDeparture,
            'early_departure_reason' => $earlyDepartureReason,
            'approval_status'        => $approvalStatus,
            'approval_type'          => $approvalType,
        ]);

        $msg = 'Presensi pulang berhasil dicatat pada ' . $now->format('H:i');
        if ($isDinasLuar) {
            $msg .= ' (Tercatat sebagai Tugas Luar).';
        } elseif ($isEarlyDeparture) {
            $msg .= ' (Izin pulang mendahului tercatat dan menunggu persetujuan).';
        } elseif ($isOvertime) {
            $msg .= " (Lembur {$overtimeMinutes} menit).";
        }

        return response()->json([
            'success' => true,
            'message' => $msg,
            'data'    => $attendance->fresh(),
        ]);
    }

    /**
     * Pengajuan Izin / Sakit / Pulang Cepat / Dinas Luar.
     */
    public function storePermit(Request $request)
    {
        $user = Auth::user();
        $request->validate([
            'date'       => 'required|date',
            'status'     => 'required|in:izin,sakit,pulang_cepat,dinas_luar',
            'time_out'   => 'nullable|string',
            'notes'      => 'required|string|max:1000',
            'attachment' => 'nullable|file|mimes:jpg,jpeg,png,pdf,doc,docx|max:5120',
        ]);

        $settings = Setting::allCached();
        $schedule = $user->getEffectiveWorkSchedule($request->date);
        $workStart = !empty($schedule['work_start']) ? $schedule['work_start'] : ($settings['presensi_work_start'] ?? '07:00');
        $workEnd = !empty($schedule['work_end']) ? $schedule['work_end'] : ($settings['presensi_work_end'] ?? '15:00');

        $existing = Attendance::where('user_id', $user->id)->where('date', $request->date)->first();

        if (in_array($request->status, ['izin', 'sakit']) && $existing && ($existing->time_in || $existing->time_out) && !in_array($existing->status, ['izin', 'sakit'])) {
            return response()->json([
                'success' => false,
                'message' => 'Anda sudah tercatat melakukan presensi kehadiran pada tanggal tersebut.',
            ], 422);
        }

        $attachmentPath = $request->hasFile('attachment')
            ? $request->file('attachment')->store('attachments/permits', 'private')
            : $existing?->attachment;

        $formattedDate = Carbon::parse($request->date)->locale('id')->isoFormat('D MMMM Y');

        if ($request->status === 'dinas_luar') {
            $timeOut = Carbon::parse($request->date . ' ' . $workEnd)->addMinutes(30)->format('H:i:s');
            $timeIn = $existing?->time_in ?? (strlen($workStart) === 5 ? $workStart . ':00' : $workStart);
            $dinasNotes = 'Dinas Luar: ' . $request->notes;

            $attendance = Attendance::updateOrCreate(
                ['user_id' => $user->id, 'date' => $request->date],
                [
                    'time_in'         => $timeIn,
                    'time_out'        => $timeOut,
                    'status'          => 'dinas_luar',
                    'approval_status' => 'pending',
                    'approval_type'   => 'dinas_luar',
                    'notes'           => $existing?->notes ? ($existing->notes . ' | ' . $dinasNotes) : $dinasNotes,
                    'attachment'      => $attachmentPath,
                    'rejection_note'  => null,
                ]
            );

            $outFormatted = substr($timeOut, 0, 5);
            return response()->json([
                'success' => true,
                'message' => "Permohonan Dinas Luar tanggal {$formattedDate} berhasil dicatat. Jam pulang otomatis dicatat pukul {$outFormatted} (30 menit setelah jam kerja selesai).",
                'data'    => $attendance,
            ]);
        }

        if ($request->status === 'pulang_cepat') {
            $todayStr = Carbon::today()->format('Y-m-d');
            $workEndCarbon = Carbon::parse($request->date . ' ' . $workEnd);
            $workEndFormatted = substr($workEnd, 0, 5);
            $now = Carbon::now();

            if ($request->date < $todayStr) {
                return response()->json([
                    'success' => false,
                    'message' => 'Izin pulang cepat tidak dapat diajukan untuk tanggal yang sudah lewat.',
                ], 422);
            }

            if ($request->date === $todayStr && $now->greaterThanOrEqualTo($workEndCarbon)) {
                return response()->json([
                    'success' => false,
                    'message' => "Izin pulang cepat hanya dapat diajukan sebelum jam kerja selesai (sebelum pukul {$workEndFormatted}). Jam kerja hari ini telah selesai, silakan lakukan presensi pulang biasa.",
                ], 422);
            }

            if ($existing && $existing->time_out && !$existing->is_early_departure) {
                return response()->json([
                    'success' => false,
                    'message' => 'Anda sudah tercatat melakukan presensi kepulangan pada tanggal ini.',
                ], 422);
            }

            $requestedOut = $request->input('time_out');
            if (!empty($requestedOut)) {
                $timeOut = strlen($requestedOut) === 5 ? $requestedOut . ':00' : Carbon::parse($requestedOut)->format('H:i:s');
            } else {
                $timeOut = ($request->date === $todayStr)
                    ? $now->format('H:i:s')
                    : $workEndCarbon->copy()->subMinutes(60)->format('H:i:s');
            }

            if (Carbon::parse($request->date . ' ' . $timeOut)->greaterThanOrEqualTo($workEndCarbon)) {
                $outDisplay = substr($timeOut, 0, 5);
                return response()->json([
                    'success' => false,
                    'message' => "Jam rencana pulang cepat ({$outDisplay}) harus sebelum jam kerja selesai (pukul {$workEndFormatted}).",
                ], 422);
            }

            $timeIn = $existing?->time_in ?? (strlen($workStart) === 5 ? $workStart . ':00' : $workStart);
            $currentStatus = ($existing?->status && in_array($existing->status, ['hadir', 'terlambat', 'dinas_luar'])) ? $existing->status : 'hadir';
            $earlyNotes = 'Izin Pulang Cepat: ' . $request->notes;

            $attendance = Attendance::updateOrCreate(
                ['user_id' => $user->id, 'date' => $request->date],
                [
                    'time_in'                => $timeIn,
                    'time_out'               => $timeOut,
                    'status'                 => $currentStatus,
                    'is_early_departure'     => true,
                    'early_departure_reason' => $request->notes,
                    'approval_status'        => 'pending',
                    'approval_type'          => 'pulang_mendahului',
                    'notes'                  => $existing?->notes ? ($existing->notes . ' | ' . $earlyNotes) : $earlyNotes,
                    'attachment'             => $attachmentPath,
                    'rejection_note'         => null,
                ]
            );

            $outFormatted = substr($timeOut, 0, 5);
            return response()->json([
                'success' => true,
                'message' => "Permohonan Izin Pulang Cepat (pukul {$outFormatted}) untuk tanggal {$formattedDate} berhasil diajukan dan menunggu persetujuan Admin.",
                'data'    => $attendance,
            ]);
        }

        $attendance = Attendance::updateOrCreate(
            ['user_id' => $user->id, 'date' => $request->date],
            [
                'status'          => $request->status,
                'approval_status' => 'pending',
                'approval_type'   => $request->status,
                'notes'           => $request->notes,
                'attachment'      => $attachmentPath,
                'rejection_note'  => null,
            ]
        );

        $label = $request->status === 'izin' ? 'Izin' : 'Sakit';
        return response()->json([
            'success' => true,
            'message' => "Permohonan {$label} untuk tanggal {$formattedDate} berhasil diajukan dan menunggu persetujuan Admin.",
            'data'    => $attendance,
        ]);
    }

    /**
     * Edit keterangan alasan keterlambatan oleh pegawai yang bersangkutan.
     */
    public function updateLateReason(Request $request, Attendance $attendance)
    {
        if ($attendance->user_id !== Auth::id()) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak memiliki akses untuk mengubah data presensi ini.',
            ], 403);
        }

        if ($attendance->status !== 'terlambat') {
            return response()->json([
                'success' => false,
                'message' => 'Hanya presensi dengan status terlambat yang dapat diedit keterangannya.',
            ], 422);
        }

        $validated = $request->validate([
            'late_reason' => 'required|string|max:500',
        ], [
            'late_reason.required' => 'Keterangan alasan keterlambatan wajib diisi.',
            'late_reason.max'      => 'Keterangan maksimal 500 karakter.',
        ]);

        $attendance->update([
            'late_reason' => trim($validated['late_reason']),
        ]);

        $formattedDate = Carbon::parse($attendance->date)->locale('id')->isoFormat('D MMMM Y');

        return response()->json([
            'success' => true,
            'message' => "Keterangan keterlambatan tanggal {$formattedDate} berhasil diperbarui.",
            'data'    => $attendance->fresh(),
        ]);
    }

    private function resolveOfficeAndSchedule($user, string $date): array
    {
        $settings = Setting::allCached();
        $schedule = $user->getEffectiveWorkSchedule($date);

        return [
            'schedule'  => $schedule,
            'latitude'  => (float) (!empty($schedule['latitude']) ? $schedule['latitude'] : ($settings['presensi_latitude'] ?? -7.7956)),
            'longitude' => (float) (!empty($schedule['longitude']) ? $schedule['longitude'] : ($settings['presensi_longitude'] ?? 110.3695)),
            'radius'    => (int) (!empty($schedule['radius']) ? $schedule['radius'] : ($settings['presensi_radius_meters'] ?? 100)),
        ];
    }

    private function calculateDistance(float $lat1, float $lon1, float $lat2, float $lon2): int
    {
        $earthRadius = 6371000;
        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);

        $a = sin($dLat / 2) * sin($dLat / 2) +
            cos(deg2rad($lat1)) * cos(deg2rad($lat2)) *
            sin($dLon / 2) * sin($dLon / 2);

        return (int) round($earthRadius * 2 * atan2(sqrt($a), sqrt(1 - $a)));
    }
}
