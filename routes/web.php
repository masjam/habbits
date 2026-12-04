<?php

use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', [\App\Http\Controllers\System\WelcomeController::class, 'index'])->name('welcome');
Route::get('/verifikasi-surat/{uuid}', [\App\Http\Controllers\System\PublicVerificationController::class, 'verifySuratKeluar'])->middleware('throttle:30,1')->name('public.verifikasi-surat');
Route::get('/verifikasi-surat/{uuid}/download', [\App\Http\Controllers\System\PublicVerificationController::class, 'downloadSuratKeluar'])->middleware('throttle:30,1')->name('public.verifikasi-surat.download');
Route::get('/verifikasi-notulen/{uuid}', [\App\Http\Controllers\System\PublicVerificationController::class, 'verifyNotulen'])->middleware('throttle:30,1')->name('public.verifikasi-notulen');

// Authentication Routes
Route::get('/login', [\App\Http\Controllers\System\AuthController::class, 'showLogin'])->name('login');
Route::post('/login', [\App\Http\Controllers\System\AuthController::class, 'login'])
    ->middleware('throttle:10,1')
    ->name('login.attempt');

// Kiosk RFID
Route::get('/kiosk-rfid', [\App\Http\Controllers\Corporate\AttendanceRFIDController::class, 'kiosk'])->name('attendance.rfid.kiosk');
Route::post('/kiosk-rfid/scan', [\App\Http\Controllers\Corporate\AttendanceRFIDController::class, 'processScan'])
    ->middleware('throttle:kiosk-scan')
    ->name('attendance.rfid.scan');

Route::middleware('auth')->group(function () {
    Route::post('/logout', [\App\Http\Controllers\System\AuthController::class, 'logout'])->name('logout');

    // Authorized Private Media Streaming Routes
    Route::get('/storage/attendance/attachments/{filename}', [\App\Http\Controllers\System\PrivateMediaController::class, 'serveAttendanceAttachment'])->where('filename', '[a-zA-Z0-9_\-\.]+');
    Route::get('/storage/attachments/permits/{filename}', [\App\Http\Controllers\System\PrivateMediaController::class, 'servePermitAttachment'])->where('filename', '[a-zA-Z0-9_\-\.]+');
    Route::get('/storage/attendances/{filename}', [\App\Http\Controllers\System\PrivateMediaController::class, 'serveAttendancePhoto'])->where('filename', '[a-zA-Z0-9_\-\.]+');
    Route::get('/storage/exports/{filename}', [\App\Http\Controllers\System\PrivateMediaController::class, 'serveExport'])->where('filename', '[a-zA-Z0-9_\-\.]+');
    Route::get('/storage/journals/{filename}', [\App\Http\Controllers\System\PrivateMediaController::class, 'serveJournalPhoto'])->where('filename', '[a-zA-Z0-9_\-\.]+');
    
    // Multi Account Routes
    Route::get('/multi-account/add', [\App\Http\Controllers\System\MultiAccountController::class, 'addAccount'])->name('multi-account.add');
    Route::get('/multi-account/cancel', [\App\Http\Controllers\System\MultiAccountController::class, 'cancelAddAccount'])->name('multi-account.cancel');
    Route::post('/multi-account/switch/{id}', [\App\Http\Controllers\System\MultiAccountController::class, 'switchAccount'])->name('multi-account.switch');
    Route::post('/multi-account/remove/{id}', [\App\Http\Controllers\System\MultiAccountController::class, 'removeAccount'])->name('multi-account.remove');

    // ─── Route Pegawai (semua role auth) ───────────────────────────────────────
    Route::get('/dashboard', [\App\Http\Controllers\System\DashboardController::class, 'index'])->name('dashboard');
    Route::get('/panduan', function () { return Inertia::render('System/Panduan'); })->name('panduan');
    Route::get('/profile', [\App\Http\Controllers\System\ProfileController::class, 'edit'])->name('profile.edit');
    Route::post('/profile', [\App\Http\Controllers\System\ProfileController::class, 'updateProfile'])->name('profile.update');
    Route::put('/profile/password', [\App\Http\Controllers\System\ProfileController::class, 'updatePassword'])->name('profile.password');

    Route::get('/habit/form', [\App\Http\Controllers\Personal\FormHabitController::class, 'index'])->name('habit.form');
    Route::post('/habit/form', [\App\Http\Controllers\Personal\FormHabitController::class, 'store'])->name('habit.form.store');
    Route::get('/habit/vouchers', [\App\Http\Controllers\Personal\HabitVoucherController::class, 'index'])->name('habit.vouchers');
    Route::post('/habit/vouchers/{voucher}/claim', [\App\Http\Controllers\Personal\HabitVoucherController::class, 'claim'])->name('habit.vouchers.claim');
    Route::post('/habit/vouchers/{voucher}/convert-to-rfid', [\App\Http\Controllers\Personal\HabitVoucherController::class, 'convertToRfid'])->name('habit.vouchers.convert-to-rfid');
    Route::post('/habit/vouchers/{voucher}/revert-rfid', [\App\Http\Controllers\Personal\HabitVoucherController::class, 'revertFromRfid'])->name('habit.vouchers.revert-rfid');
    
    Route::get('/rekap-quran', [\App\Http\Controllers\Personal\QuranRecapController::class, 'index'])->name('quran.recap');
    
    Route::get('/haid', [\App\Http\Controllers\Personal\MenstruationController::class, 'index'])->name('haid.index');
    Route::post('/haid/toggle', [\App\Http\Controllers\Personal\MenstruationController::class, 'toggle'])->name('haid.toggle');
    Route::put('/haid/{log}', [\App\Http\Controllers\Personal\MenstruationController::class, 'update'])->name('haid.update');
    
    Route::get('/kajian', [\App\Http\Controllers\Personal\KajianController::class, 'index'])->name('kajian.index');
    Route::get('/quran-hadis', [\App\Http\Controllers\Personal\QuranHadisController::class, 'index'])->name('quran.hadis');
    Route::get('/quran/sesi-hari-ini', [\App\Http\Controllers\Personal\QuranHadisController::class, 'getTodaySessions'])->name('quran.sessions.today');
    Route::post('/quran/tandai-baca', [\App\Http\Controllers\Personal\QuranHadisController::class, 'tandaiBaca'])->name('quran.tandai.baca');
    Route::delete('/quran/hapus-sesi/{sesiId}', [\App\Http\Controllers\Personal\QuranHadisController::class, 'hapusSesi'])->name('quran.hapus.sesi');
    Route::get('/dzikir', [\App\Http\Controllers\Personal\DzikirController::class, 'index'])->name('dzikir.index');
    Route::get('/qiblat', function () { return Inertia::render('Qibla/Index'); })->name('qiblat.index');
    Route::get('/hpt', function () {return Inertia::render('Hpt/Index'); })->name('hpt.index');

    // Jurnal Harian Guru
    Route::resource('teacher-journals', \App\Http\Controllers\Corporate\TeacherJournalController::class)->parameters([
        'teacher-journals' => 'teacherJournal'
    ]);

    // Notifikasi / Pesan
    Route::get('/pesan', [\App\Http\Controllers\System\NotificationController::class, 'index'])->name('notifications.index');
    Route::post('/pesan/{id}/read', [\App\Http\Controllers\System\NotificationController::class, 'markAsRead'])->name('notifications.mark-as-read');
    Route::post('/pesan/read-all', [\App\Http\Controllers\System\NotificationController::class, 'markAllAsRead'])->name('notifications.mark-all-read');

    // Presensi Pegawai
    Route::get('/presensi', [\App\Http\Controllers\Corporate\AttendanceController::class, 'index'])->name('attendance.index');
    Route::post('/presensi/check-in', [\App\Http\Controllers\Corporate\AttendanceController::class, 'checkIn'])->name('attendance.check-in');
    Route::post('/presensi/check-out', [\App\Http\Controllers\Corporate\AttendanceController::class, 'checkOut'])->name('attendance.check-out');
    Route::post('/presensi/izin', [\App\Http\Controllers\Corporate\AttendanceController::class, 'storePermit'])->name('attendance.store-permit');
    Route::patch('/presensi/{attendance}/keterangan-terlambat', [\App\Http\Controllers\Corporate\AttendanceController::class, 'updateLateReason'])->name('attendance.update-late-reason');
    
    // Kiosk RFID (Bisa diakses public atau admin khusus, ditaruh di dalam auth sbg fallback admin Kiosk, namun lebih baik ditaruh di luar middleware auth jika Kiosk dibiarkan tanpa login. Mari biarkan di auth dulu jika kiosK di-login pakai akun dummy). Tapi wait, Kiosk RFID idealnya terbuka tanpa auth.
    // Mari saya letakkan di luar auth agar bisa dipakai tanpa login.
    

    // Web Push Subscriptions & Test
    Route::post('/push-subscriptions', [\App\Http\Controllers\System\PushSubscriptionController::class, 'store'])->name('push.store');
    Route::post('/push-subscriptions/destroy', [\App\Http\Controllers\System\PushSubscriptionController::class, 'destroy'])->name('push.destroy');
    Route::get('/push-subscriptions/status', [\App\Http\Controllers\System\PushSubscriptionController::class, 'status'])->name('push.status');
    Route::get('/push-subscriptions/vapid-public-key', [\App\Http\Controllers\System\PushSubscriptionController::class, 'vapidPublicKey'])->name('push.vapid-key');
    Route::post('/push-subscriptions/test', [\App\Http\Controllers\System\PushSubscriptionController::class, 'sendTest'])->name('push.test');
    Route::post('/push-subscriptions/broadcast', [\App\Http\Controllers\System\PushSubscriptionController::class, 'sendBroadcast'])->name('push.broadcast')->middleware('role:admin|superadmin');

    // ─── Arsip Kepegawaian (E-Filing) ─────────────────────────────────────────
    Route::get('/employee-documents', [\App\Http\Controllers\Corporate\EmployeeDocumentController::class, 'index'])->name('employee-documents.index');
    Route::post('/employee-documents', [\App\Http\Controllers\Corporate\EmployeeDocumentController::class, 'store'])->name('employee-documents.store');
    Route::get('/employee-documents/{employeeDocument}/download', [\App\Http\Controllers\Corporate\EmployeeDocumentController::class, 'download'])->name('employee-documents.download');
    Route::get('/employee-documents/{employeeDocument}/preview', [\App\Http\Controllers\Corporate\EmployeeDocumentController::class, 'preview'])->name('employee-documents.preview');
    Route::delete('/employee-documents/{employeeDocument}', [\App\Http\Controllers\Corporate\EmployeeDocumentController::class, 'destroy'])->name('employee-documents.destroy');
    Route::patch('/employee-documents/{employeeDocument}/verify', [\App\Http\Controllers\Corporate\EmployeeDocumentController::class, 'verify'])->name('employee-documents.verify')->middleware('role:admin|superadmin');

    // ─── Administrasi Guru (Perangkat Pembelajaran) ───────────────────────────
    Route::get('/administrasi-guru', [\App\Http\Controllers\Corporate\TeacherAdministrationController::class, 'index'])->name('teacher-administrations.index');
    Route::post('/administrasi-guru', [\App\Http\Controllers\Corporate\TeacherAdministrationController::class, 'store'])->name('teacher-administrations.store');
    Route::post('/administrasi-guru/{teacherAdministration}', [\App\Http\Controllers\Corporate\TeacherAdministrationController::class, 'update'])->name('teacher-administrations.update');
    Route::delete('/administrasi-guru/{teacherAdministration}', [\App\Http\Controllers\Corporate\TeacherAdministrationController::class, 'destroy'])->name('teacher-administrations.destroy');
    Route::get('/administrasi-guru/{teacherAdministration}/preview', [\App\Http\Controllers\Corporate\TeacherAdministrationController::class, 'preview'])->name('teacher-administrations.preview');
    Route::get('/administrasi-guru/{teacherAdministration}/download', [\App\Http\Controllers\Corporate\TeacherAdministrationController::class, 'download'])->name('teacher-administrations.download');

    // ─── Penilaian Kinerja (KPI) ──────────────────────────────────────────────
    Route::get('/performance-evaluations', [\App\Http\Controllers\Corporate\PerformanceEvaluationController::class, 'userIndex'])->name('performance.index');
    Route::get('/performance-evaluations/assigned', [\App\Http\Controllers\Corporate\AssignedPerformanceController::class, 'index'])->name('performance.assigned.index');
    Route::get('/performance-evaluations/assigned/insight', [\App\Http\Controllers\Corporate\AssignedPerformanceController::class, 'insight'])->name('performance.assigned.insight');
    Route::post('/performance-evaluations/assigned/draft', [\App\Http\Controllers\Corporate\AssignedPerformanceController::class, 'saveDraft'])->name('performance.assigned.save-draft');
    Route::post('/performance-evaluations/assigned/submit', [\App\Http\Controllers\Corporate\AssignedPerformanceController::class, 'submit'])->name('performance.assigned.submit');

    // ─── Notulen Rapat ──────────────────────────────────────────────
    Route::get('/notulen/create', [\App\Http\Controllers\Corporate\NotulenController::class, 'create'])->name('notulen.create');
    Route::get('/notulen', [\App\Http\Controllers\Corporate\NotulenController::class, 'index'])->name('notulen.index');
    Route::post('/notulen', [\App\Http\Controllers\Corporate\NotulenController::class, 'store'])->name('notulen.store');
    Route::get('/notulen/{notulen}', [\App\Http\Controllers\Corporate\NotulenController::class, 'show'])->name('notulen.show');
    Route::get('/notulen/{notulen}/edit', [\App\Http\Controllers\Corporate\NotulenController::class, 'edit'])->name('notulen.edit');
    Route::put('/notulen/{notulen}', [\App\Http\Controllers\Corporate\NotulenController::class, 'update'])->name('notulen.update');
    Route::post('/notulen/{notulen}/hadir', [\App\Http\Controllers\Corporate\NotulenController::class, 'markHadir'])->name('notulen.hadir');
    Route::post('/notulen/{notulen}/approve', [\App\Http\Controllers\Corporate\NotulenController::class, 'approve'])->name('notulen.approve');
    Route::delete('/notulen/{notulen}', [\App\Http\Controllers\Corporate\NotulenController::class, 'destroy'])->name('notulen.destroy');
    Route::get('/notulen/{notulen}/dokumentasi/{filename}', [\App\Http\Controllers\Corporate\NotulenController::class, 'serveDokumentasi'])->name('notulen.dokumentasi');

    // ─── Fitur Chat Pegawai ───────────────────────────────────────────
    Route::get('/chat', [\App\Http\Controllers\Chat\ChatController::class, 'index'])->name('chat.index');
    Route::get('/chat/conversations', [\App\Http\Controllers\Chat\ChatController::class, 'conversations'])
        ->middleware('throttle:120,1')
        ->name('chat.conversations');
    Route::get('/chat/unread-count', [\App\Http\Controllers\Chat\ChatController::class, 'unreadTotal'])
        ->middleware('throttle:120,1')
        ->name('chat.unread-total');
    Route::post('/chat/direct/{targetUser}', [\App\Http\Controllers\Chat\ChatController::class, 'startDirect'])
        ->middleware('throttle:30,1')
        ->name('chat.direct');
    Route::post('/chat/group', [\App\Http\Controllers\Chat\ChatController::class, 'createGroup'])
        ->middleware('throttle:30,1')
        ->name('chat.group.create');
    Route::get('/chat/{conversation}/messages', [\App\Http\Controllers\Chat\ChatController::class, 'messages'])
        ->middleware('throttle:120,1')
        ->name('chat.messages');
    Route::post('/chat/{conversation}/messages', [\App\Http\Controllers\Chat\ChatController::class, 'sendMessage'])
        ->middleware('throttle:60,1')
        ->name('chat.send');
    Route::post('/chat/{conversation}/read', [\App\Http\Controllers\Chat\ChatController::class, 'markAsRead'])
        ->middleware('throttle:120,1')
        ->name('chat.read');
    Route::get('/chat/attachment/{message}', [\App\Http\Controllers\Chat\ChatController::class, 'attachment'])
        ->middleware('throttle:60,1')
        ->name('chat.attachment');

    // ─── Admin & Superadmin Routes ─────────────────────────────────────────────
    Route::middleware('role:admin|superadmin')->prefix('admin')->group(function () {
        
        // Arsip
        Route::get('/arsip-pegawai', [\App\Http\Controllers\Corporate\EmployeeDocumentController::class, 'manage'])->name('admin.employee-documents.index');

        Route::get('/presensi', [\App\Http\Controllers\Admin\AttendanceReportController::class, 'index'])->name('admin.attendance.index');
        Route::post('/presensi/approval', [\App\Http\Controllers\Admin\AttendanceReportController::class, 'updateApproval'])->name('admin.attendance.approval');
        Route::post('/presensi/location', [\App\Http\Controllers\Admin\AttendanceReportController::class, 'updateLocation'])->name('admin.attendance.location');
        Route::post('/presensi/record', [\App\Http\Controllers\Admin\AttendanceReportController::class, 'updateRecord'])->name('admin.attendance.update-record');
        Route::post('/presensi/leave', [\App\Http\Controllers\Admin\AttendanceReportController::class, 'storeLeave'])->name('admin.attendance.store-leave');
        Route::delete('/presensi/record/{id}', [\App\Http\Controllers\Admin\AttendanceReportController::class, 'deleteRecord'])->name('admin.attendance.delete-record');
        Route::get('/presensi/export', [\App\Http\Controllers\Admin\AttendanceReportController::class, 'export'])->name('admin.attendance.export');
        Route::get('/presensi/export-pdf', [\App\Http\Controllers\Admin\AttendanceReportController::class, 'exportPdf'])->name('admin.attendance.export-pdf');

        Route::get('/laporan', [\App\Http\Controllers\Admin\LaporanController::class, 'index'])->name('admin.laporan');
        Route::get('/laporan/export', [\App\Http\Controllers\Admin\LaporanController::class, 'export'])->name('admin.laporan.export');
        Route::post('/laporan/target', [\App\Http\Controllers\Admin\LaporanController::class, 'updateTarget'])->name('admin.laporan.target');
        
        // Kelola & Penukaran Voucher Habit Koperasi Sekolah
        Route::get('/vouchers', [\App\Http\Controllers\Admin\VoucherReportController::class, 'index'])->name('admin.vouchers.index');
        Route::post('/vouchers/generate', [\App\Http\Controllers\Admin\VoucherReportController::class, 'generate'])->name('admin.vouchers.generate');
        Route::post('/vouchers/redeem', [\App\Http\Controllers\Admin\VoucherReportController::class, 'redeem'])->name('admin.vouchers.redeem');
        Route::post('/vouchers/{voucher}/unredeem', [\App\Http\Controllers\Admin\VoucherReportController::class, 'unredeem'])->name('admin.vouchers.unredeem');
        Route::post('/vouchers/{voucher}/cancel', [\App\Http\Controllers\Admin\VoucherReportController::class, 'cancel'])->name('admin.vouchers.cancel');
        Route::post('/vouchers/settings', [\App\Http\Controllers\Admin\VoucherReportController::class, 'updateSettings'])->name('admin.vouchers.settings');
        
        // Letakkan rute statis sebelum wildcard {user}
        Route::get('/laporan/unfilled', [\App\Http\Controllers\Admin\LaporanController::class, 'unfilled'])
            ->name('admin.laporan.unfilled')
            ->middleware('role:superadmin');
            
        Route::get('/laporan/unfilled/export', [\App\Http\Controllers\Admin\LaporanController::class, 'unfilledExport'])
            ->name('admin.laporan.unfilled.export')
            ->middleware('role:superadmin');
            
        Route::get('/laporan/{user}', [\App\Http\Controllers\Admin\LaporanController::class, 'detail'])->name('admin.laporan.detail');

        Route::get('/habits', [\App\Http\Controllers\Admin\HabitController::class, 'index'])->name('admin.habits.index');
        Route::post('/habits/reorder', [\App\Http\Controllers\Admin\HabitController::class, 'reorder'])->name('admin.habits.reorder');
        Route::post('/habits', [\App\Http\Controllers\Admin\HabitController::class, 'store'])->name('admin.habits.store');
        Route::put('/habits/{habit}', [\App\Http\Controllers\Admin\HabitController::class, 'update'])->name('admin.habits.update');

        Route::get('/users', [\App\Http\Controllers\Admin\UserController::class, 'index'])->name('admin.users.index');
        Route::post('/users', [\App\Http\Controllers\Admin\UserController::class, 'store'])->name('admin.users.store');
        Route::post('/users/bulk-category', [\App\Http\Controllers\Admin\UserController::class, 'bulkUpdateCategory'])->name('admin.users.bulk-category');
        Route::put('/users/{user}', [\App\Http\Controllers\Admin\UserController::class, 'update'])->name('admin.users.update');
        Route::get('/users/template', [\App\Http\Controllers\Admin\UserController::class, 'downloadTemplate'])->name('admin.users.template');
        Route::post('/users/import', [\App\Http\Controllers\Admin\UserController::class, 'import'])->name('admin.users.import');
        Route::post('/users/{user}/reset-password', [\App\Http\Controllers\Admin\UserController::class, 'resetPassword'])->name('admin.users.reset-password');
        Route::delete('/users/{user}', [\App\Http\Controllers\Admin\UserController::class, 'destroy'])->name('admin.users.destroy');
        Route::post('/users/{user}/badges', [\App\Http\Controllers\Admin\UserController::class, 'assignBadge'])->name('admin.users.badges.assign');
        Route::delete('/users/{user}/badges', [\App\Http\Controllers\Admin\UserController::class, 'removeBadge'])->name('admin.users.badges.remove');

        // Jadwal Piket & Jam Kerja Harian
        Route::get('/duty-schedules', [\App\Http\Controllers\Admin\DutyScheduleController::class, 'index'])->name('admin.duty-schedules.index');
        Route::post('/duty-schedules', [\App\Http\Controllers\Admin\DutyScheduleController::class, 'store'])->name('admin.duty-schedules.store');
        Route::delete('/duty-schedules/{dutySchedule}', [\App\Http\Controllers\Admin\DutyScheduleController::class, 'destroy'])->name('admin.duty-schedules.destroy');
        Route::post('/duty-schedules/daily-work', [\App\Http\Controllers\Admin\DutyScheduleController::class, 'saveDailyWorkSchedules'])->name('admin.duty-schedules.daily-work');
        
        // Jadwal Khusus
        Route::resource('special-schedules', \App\Http\Controllers\Admin\SpecialScheduleController::class)->except(['create', 'show', 'edit'])->names([
            'index' => 'admin.special-schedules.index',
            'store' => 'admin.special-schedules.store',
            'update' => 'admin.special-schedules.update',
            'destroy' => 'admin.special-schedules.destroy',
        ]);
        Route::get('/holidays', [\App\Http\Controllers\Admin\HolidayController::class, 'index'])->name('admin.holidays.index');
        Route::post('/holidays/sync', [\App\Http\Controllers\Admin\HolidayController::class, 'syncOnline'])->name('admin.holidays.sync');
        Route::post('/holidays', [\App\Http\Controllers\Admin\HolidayController::class, 'store'])->name('admin.holidays.store');
        Route::put('/holidays/{holiday}', [\App\Http\Controllers\Admin\HolidayController::class, 'update'])->name('admin.holidays.update');
        Route::delete('/holidays/{holiday}', [\App\Http\Controllers\Admin\HolidayController::class, 'destroy'])->name('admin.holidays.destroy');

        Route::resource('divisions', \App\Http\Controllers\Admin\DivisionController::class)->except(['create', 'show', 'edit'])->names([
            'index' => 'admin.divisions.index',
            'store' => 'admin.divisions.store',
            'update' => 'admin.divisions.update',
            'destroy' => 'admin.divisions.destroy',
        ]);

        Route::get('/settings', [\App\Http\Controllers\Admin\SettingController::class, 'index'])->name('admin.settings');
        Route::get('/settings/hr', [\App\Http\Controllers\Admin\SettingController::class, 'hrIndex'])->name('admin.settings.hr');
        Route::post('/settings', [\App\Http\Controllers\Admin\SettingController::class, 'update'])->name('admin.settings.update');
        Route::post('/settings/kiosk-token', [\App\Http\Controllers\Admin\SettingController::class, 'updateKioskToken'])->name('admin.settings.kiosk-token');

        // Pengaturan Tahun Ajaran & Pengarsipan Administrasi Guru
        Route::post('/academic-years', [\App\Http\Controllers\Admin\AcademicYearController::class, 'store'])->name('admin.academic-years.store');
        Route::post('/academic-years/set-active', [\App\Http\Controllers\Admin\AcademicYearController::class, 'setActive'])->name('admin.academic-years.set-active');
        Route::post('/academic-years/toggle-archive', [\App\Http\Controllers\Admin\AcademicYearController::class, 'toggleArchive'])->name('admin.academic-years.toggle-archive');
        Route::delete('/academic-years/{year}', [\App\Http\Controllers\Admin\AcademicYearController::class, 'destroy'])->name('admin.academic-years.destroy');
        Route::get('/academic-years/{year}/export-archive', [\App\Http\Controllers\Admin\AcademicYearController::class, 'exportArchive'])->name('admin.academic-years.export-archive');
    });

    // ─── Rekap & Verifikasi Administrasi Guru + Evaluasi KPI (Admin, Superadmin, Kepala Sekolah, Kurikulum) ───
    Route::middleware('role:admin|superadmin|kepala_sekolah|kurikulum')->prefix('admin')->group(function () {
        Route::get('/teacher-administrations', [\App\Http\Controllers\Admin\TeacherAdministrationReviewController::class, 'index'])->name('admin.teacher-administrations.index');
        Route::post('/teacher-administrations/{teacherAdministration}/verify', [\App\Http\Controllers\Admin\TeacherAdministrationReviewController::class, 'verify'])->name('admin.teacher-administrations.verify');
        Route::delete('/teacher-administrations/{teacherAdministration}', [\App\Http\Controllers\Admin\TeacherAdministrationReviewController::class, 'destroy'])->name('admin.teacher-administrations.destroy');
        Route::get('/teacher-administrations/archive/{year}/download', [\App\Http\Controllers\Admin\AcademicYearController::class, 'exportArchive'])->name('admin.teacher-administrations.export-archive');
    });

    // ─── Evaluasi Kinerja KPI & Pengumuman (Admin, Superadmin, Kepala Sekolah) ───
    Route::middleware('role:admin|superadmin|kepala_sekolah')->prefix('admin')->group(function () {
        Route::get('/announcements', [\App\Http\Controllers\Admin\AnnouncementController::class, 'index'])->name('admin.announcements.index');
        Route::post('/announcements', [\App\Http\Controllers\Admin\AnnouncementController::class, 'update'])->name('admin.announcements.update');
        Route::get('/performance-evaluations', [\App\Http\Controllers\Corporate\PerformanceEvaluationController::class, 'adminIndex'])->name('admin.performance.index');
        Route::get('/performance-evaluations/insight', [\App\Http\Controllers\Corporate\PerformanceEvaluationController::class, 'insight'])->name('admin.performance.insight');
        Route::get('/performance-evaluations/export', [\App\Http\Controllers\Corporate\PerformanceEvaluationController::class, 'export'])->name('admin.performance.export');
        Route::post('/performance-evaluations', [\App\Http\Controllers\Corporate\PerformanceEvaluationController::class, 'store'])->name('admin.performance.store');
        Route::post('/performance-evaluations/{evaluation}/publish', [\App\Http\Controllers\Corporate\PerformanceEvaluationController::class, 'publish'])->name('admin.performance.publish');
        Route::post('/performance-evaluations/{evaluation}/unpublish', [\App\Http\Controllers\Corporate\PerformanceEvaluationController::class, 'unpublish'])->name('admin.performance.unpublish');
        Route::put('/performance-evaluations/rubric', [\App\Http\Controllers\Corporate\PerformanceEvaluationController::class, 'updateRubric'])->name('admin.performance.rubric.update');
        Route::post('/performance-evaluations/rubric/reset', [\App\Http\Controllers\Corporate\PerformanceEvaluationController::class, 'resetRubric'])->name('admin.performance.rubric.reset');

        // Delegasi Penilai & Antrean Persetujuan (Kepala Sekolah / Fallback Superadmin)
        Route::get('/performance-evaluations/assignments', [\App\Http\Controllers\Corporate\PerformanceDelegationController::class, 'assignmentsIndex'])->name('admin.performance.assignments.index');
        Route::post('/performance-evaluations/assignments', [\App\Http\Controllers\Corporate\PerformanceDelegationController::class, 'storeAssignment'])->name('admin.performance.assignments.store');
        Route::post('/performance-evaluations/assignments/bulk', [\App\Http\Controllers\Corporate\PerformanceDelegationController::class, 'bulkStoreAssignment'])->name('admin.performance.assignments.bulk-store');
        Route::delete('/performance-evaluations/assignments/{assignment}', [\App\Http\Controllers\Corporate\PerformanceDelegationController::class, 'revokeAssignment'])->name('admin.performance.assignments.revoke');

        Route::get('/performance-evaluations/approvals', [\App\Http\Controllers\Corporate\PerformanceDelegationController::class, 'approvalsIndex'])->name('admin.performance.approvals.index');
        Route::post('/performance-evaluations/approvals/bulk-approve', [\App\Http\Controllers\Corporate\PerformanceDelegationController::class, 'bulkApprove'])->name('admin.performance.approvals.bulk-approve');
        Route::post('/performance-evaluations/{evaluation}/approve', [\App\Http\Controllers\Corporate\PerformanceDelegationController::class, 'approve'])->name('admin.performance.approvals.approve');
        Route::post('/performance-evaluations/{evaluation}/update-and-approve', [\App\Http\Controllers\Corporate\PerformanceDelegationController::class, 'updateAndApprove'])->name('admin.performance.approvals.update-and-approve');
        Route::post('/performance-evaluations/{evaluation}/request-revision', [\App\Http\Controllers\Corporate\PerformanceDelegationController::class, 'requestRevision'])->name('admin.performance.approvals.request-revision');
        Route::post('/performance-evaluations/{evaluation}/reopen', [\App\Http\Controllers\Corporate\PerformanceDelegationController::class, 'reopen'])->name('admin.performance.reopen');

        Route::get('/teacher-journals', [\App\Http\Controllers\Admin\TeacherJournalController::class, 'index'])->name('admin.teacher-journals.index');
    });

    // ─── Superadmin Only Routes ─────────────────────────────────────────────
    Route::middleware('role:superadmin')->prefix('admin')->group(function () {
        Route::get('/login-logs', [\App\Http\Controllers\Admin\LoginLogController::class, 'index'])->name('admin.login-logs');
        Route::post('/settings/clean-photos', [\App\Http\Controllers\Admin\SettingController::class, 'cleanPhotos'])->name('admin.settings.clean-photos');
        Route::get('/system-monitor', [\App\Http\Controllers\Admin\SystemMonitorController::class, 'index'])->name('admin.system.monitor');
        Route::get('/system-monitor/api', [\App\Http\Controllers\Admin\SystemMonitorController::class, 'metrics'])->name('admin.system.monitor.api');
    });

    // ─── Maintenance Mode Controls (Khusus Super Admin) ─────────────────────
    Route::post('/admin/maintenance/switch-role', [\App\Http\Controllers\System\MaintenanceController::class, 'switchRole'])->name('admin.maintenance.switch-role');
    Route::post('/admin/maintenance/toggle', [\App\Http\Controllers\System\MaintenanceController::class, 'toggle'])->name('admin.maintenance.toggle');

    // Print, detail, & update status disposisi (bisa diakses pegawai penerima ybs, pemberi, dan tata usaha)
    Route::get('/tata-usaha/disposisi/{disposisi}/print', [\App\Http\Controllers\TataUsaha\DisposisiController::class, 'print'])->name('tata-usaha.disposisi.print');
    Route::get('/tata-usaha/disposisi/{disposisi}/detail', [\App\Http\Controllers\TataUsaha\DisposisiController::class, 'show'])->name('tata-usaha.disposisi.detail');
    Route::put('/tata-usaha/disposisi/{disposisi}/status', [\App\Http\Controllers\TataUsaha\DisposisiController::class, 'updateStatus'])->name('tata-usaha.disposisi.update-status');
    Route::get('/tata-usaha/surat-masuk/{suratMasuk}/file', [\App\Http\Controllers\TataUsaha\SuratMasukController::class, 'file'])->name('tata-usaha.surat-masuk.file');

    // ─── Dashboard Role Tambahan (Pegawai, Kurikulum, Kepala Sekolah, Admin) ───
    Route::middleware('role:user')->get('/pegawai/dashboard', [\App\Http\Controllers\System\DashboardController::class, 'roleDashboard'])
        ->defaults('role', 'user')
        ->name('pegawai.dashboard');
    Route::middleware('role:kurikulum|superadmin')->get('/kurikulum/dashboard', [\App\Http\Controllers\System\DashboardController::class, 'roleDashboard'])
        ->defaults('role', 'kurikulum')
        ->name('kurikulum.dashboard');
    Route::middleware('role:kepala_sekolah|superadmin')->get('/kepala-sekolah/dashboard', [\App\Http\Controllers\System\DashboardController::class, 'roleDashboard'])
        ->defaults('role', 'kepala_sekolah')
        ->name('kepala-sekolah.dashboard');
    Route::middleware('role:admin|superadmin')->get('/admin/dashboard', [\App\Http\Controllers\System\DashboardController::class, 'roleDashboard'])
        ->defaults('role', 'admin')
        ->name('admin.dashboard');

    // ─── Tata Usaha & Kepala Sekolah Routes ─────────────────────────────────────────────
    Route::middleware('role:tata_usaha|superadmin|kepala_sekolah')->prefix('tata-usaha')->name('tata-usaha.')->group(function () {
        Route::get('/dashboard', [\App\Http\Controllers\System\DashboardController::class, 'roleDashboard'])
            ->defaults('role', 'tata_usaha')
            ->name('dashboard');
        Route::get('/surat-masuk', [\App\Http\Controllers\TataUsaha\SuratMasukController::class, 'index'])->name('surat-masuk.index');
        Route::post('/surat-masuk', [\App\Http\Controllers\TataUsaha\SuratMasukController::class, 'store'])->name('surat-masuk.store');
        Route::put('/surat-masuk/{suratMasuk}', [\App\Http\Controllers\TataUsaha\SuratMasukController::class, 'update'])->name('surat-masuk.update');
        Route::delete('/surat-masuk/{suratMasuk}', [\App\Http\Controllers\TataUsaha\SuratMasukController::class, 'destroy'])->name('surat-masuk.destroy');

        Route::get('/pengaturan-surat', [\App\Http\Controllers\TataUsaha\SettingController::class, 'index'])->name('settings.index');
        Route::post('/pengaturan-surat', [\App\Http\Controllers\TataUsaha\SettingController::class, 'update'])->name('settings.update');

        Route::get('/surat-keluar/builder', [\App\Http\Controllers\TataUsaha\SuratKeluarController::class, 'builder'])->name('surat-keluar.builder');
        Route::get('/surat-keluar/{suratKeluar}/edit-builder', [\App\Http\Controllers\TataUsaha\SuratKeluarController::class, 'editBuilder'])->name('surat-keluar.edit-builder');
        Route::post('/surat-keluar/{suratKeluar}/update-builder', [\App\Http\Controllers\TataUsaha\SuratKeluarController::class, 'updateBuilder'])->name('surat-keluar.update-builder');
        Route::post('/surat-keluar/{suratKeluar}/approve', [\App\Http\Controllers\TataUsaha\SuratKeluarController::class, 'approve'])->name('surat-keluar.approve');
        Route::post('/surat-keluar/preview', [\App\Http\Controllers\TataUsaha\SuratKeluarController::class, 'preview'])->name('surat-keluar.preview');
        Route::post('/surat-keluar/generate', [\App\Http\Controllers\TataUsaha\SuratKeluarController::class, 'generate'])->name('surat-keluar.generate');
        Route::get('/surat-keluar', [\App\Http\Controllers\TataUsaha\SuratKeluarController::class, 'index'])->name('surat-keluar.index');
        Route::post('/surat-keluar', [\App\Http\Controllers\TataUsaha\SuratKeluarController::class, 'store'])->name('surat-keluar.store');
        Route::get('/surat-keluar/{suratKeluar}/file', [\App\Http\Controllers\TataUsaha\SuratKeluarController::class, 'file'])->name('surat-keluar.file');
        Route::delete('/surat-keluar/{suratKeluar}', [\App\Http\Controllers\TataUsaha\SuratKeluarController::class, 'destroy'])->name('surat-keluar.destroy');

        Route::get('/disposisi', [\App\Http\Controllers\TataUsaha\DisposisiController::class, 'index'])->name('disposisi.index');
        Route::post('/disposisi', [\App\Http\Controllers\TataUsaha\DisposisiController::class, 'store'])->name('disposisi.store');
        Route::put('/disposisi/{disposisi}', [\App\Http\Controllers\TataUsaha\DisposisiController::class, 'update'])->name('disposisi.update');
        Route::delete('/disposisi/{disposisi}', [\App\Http\Controllers\TataUsaha\DisposisiController::class, 'destroy'])->name('disposisi.destroy');
    });

    // ─── Modul Petugas Koperasi (Sistem POS & Penukaran Voucher) ──────────────
    Route::middleware('role:koperasi|superadmin')->prefix('koperasi')->name('koperasi.')->group(function () {
        Route::get('/dashboard', [\App\Http\Controllers\Koperasi\PosController::class, 'dashboard'])->name('dashboard');
        Route::get('/vouchers', [\App\Http\Controllers\Koperasi\PosController::class, 'vouchers'])->name('vouchers');
        Route::get('/pos', [\App\Http\Controllers\Koperasi\PosController::class, 'index'])->name('pos');
        Route::post('/pos/check', [\App\Http\Controllers\Koperasi\PosController::class, 'checkVoucher'])->name('pos.check');
        Route::post('/pos/rfid-scan', [\App\Http\Controllers\Koperasi\PosController::class, 'scanRfid'])->name('pos.rfid-scan');
        Route::get('/pos/customers', [\App\Http\Controllers\Koperasi\PosController::class, 'searchCustomers'])->name('pos.customers');
        Route::post('/pos/convert-voucher', [\App\Http\Controllers\Koperasi\PosController::class, 'convertVoucherToRfid'])->name('pos.convert-voucher');
        Route::post('/pos/checkout', [\App\Http\Controllers\Koperasi\PosController::class, 'checkout'])->name('pos.checkout');
        Route::post('/pos/redeem', [\App\Http\Controllers\Koperasi\PosController::class, 'redeem'])->name('pos.redeem');
        Route::post('/pos/cancel/{voucher}', [\App\Http\Controllers\Koperasi\PosController::class, 'cancel'])->name('pos.cancel');
        Route::get('/history', [\App\Http\Controllers\Koperasi\PosController::class, 'history'])->name('history');
        Route::get('/members', [\App\Http\Controllers\Koperasi\MemberBonController::class, 'members'])->name('members');
        Route::post('/members', [\App\Http\Controllers\Koperasi\MemberBonController::class, 'storeMember'])->name('members.store');
        Route::post('/members/pegawai/{user}/topup', [\App\Http\Controllers\Koperasi\MemberBonController::class, 'topupUser'])->name('members.topup-user');
        Route::post('/members/pegawai/{user}/bon-limit', [\App\Http\Controllers\Koperasi\MemberBonController::class, 'updateUserBonLimit'])->name('members.user-bon-limit');
        Route::post('/members/{member}/topup', [\App\Http\Controllers\Koperasi\MemberBonController::class, 'topupMember'])->name('members.topup');
        Route::delete('/members/{member}', [\App\Http\Controllers\Koperasi\MemberBonController::class, 'destroyMember'])->name('members.destroy');
        Route::get('/bon', [\App\Http\Controllers\Koperasi\MemberBonController::class, 'bonIndex'])->name('bon');
        Route::post('/bon/{transaction}/pay', [\App\Http\Controllers\Koperasi\MemberBonController::class, 'payBon'])->name('bon.pay');
        Route::post('/bon/pay-bulk', [\App\Http\Controllers\Koperasi\MemberBonController::class, 'payBulkBon'])->name('bon.pay-bulk');
        Route::get('/reports', [\App\Http\Controllers\Koperasi\ReportController::class, 'index'])->name('reports');
        Route::post('/reports/expenses', [\App\Http\Controllers\Koperasi\ReportController::class, 'storeExpense'])->name('reports.expenses.store');
        Route::post('/reports/close-cashier', [\App\Http\Controllers\Koperasi\ReportController::class, 'closeCashier'])->name('reports.close-cashier');
        Route::get('/reports/export/profit-loss', [\App\Http\Controllers\Koperasi\ReportController::class, 'exportProfitLoss'])->name('reports.export.profit-loss');
        Route::get('/reports/export/stock-history', [\App\Http\Controllers\Koperasi\ReportController::class, 'exportStockHistory'])->name('reports.export.stock-history');
        Route::get('/reports/export/member-transactions', [\App\Http\Controllers\Koperasi\ReportController::class, 'exportMemberTransactions'])->name('reports.export.member-transactions');
        Route::get('/reports/export/cash-flow', [\App\Http\Controllers\Koperasi\ReportController::class, 'exportCashFlow'])->name('reports.export.cash-flow');
        Route::get('/reports/export/deposit-debt', [\App\Http\Controllers\Koperasi\ReportController::class, 'exportDepositDebt'])->name('reports.export.deposit-debt');
        Route::get('/settings', [\App\Http\Controllers\Koperasi\PosController::class, 'settings'])->name('settings');
        Route::post('/settings', [\App\Http\Controllers\Koperasi\PosController::class, 'updateSettings'])->name('settings.update');
        Route::get('/discounts', [\App\Http\Controllers\Koperasi\DiscountController::class, 'index'])->name('discounts');
        Route::post('/discounts', [\App\Http\Controllers\Koperasi\DiscountController::class, 'store'])->name('discounts.store');
        Route::put('/discounts/{discount}', [\App\Http\Controllers\Koperasi\DiscountController::class, 'update'])->name('discounts.update');
        Route::patch('/discounts/{discount}/toggle', [\App\Http\Controllers\Koperasi\DiscountController::class, 'toggle'])->name('discounts.toggle');
        Route::delete('/discounts/{discount}', [\App\Http\Controllers\Koperasi\DiscountController::class, 'destroy'])->name('discounts.destroy');
        Route::get('/products', [\App\Http\Controllers\Koperasi\PosController::class, 'products'])->name('products');
        Route::post('/products', [\App\Http\Controllers\Koperasi\PosController::class, 'storeProduct'])->name('products.store');
        Route::delete('/products/{product}', [\App\Http\Controllers\Koperasi\PosController::class, 'destroyProduct'])->name('products.destroy');
        Route::post('/products/import', [\App\Http\Controllers\Koperasi\PosController::class, 'importProducts'])->name('products.import');
        Route::get('/stock-opname', [\App\Http\Controllers\Koperasi\PosController::class, 'stockOpname'])->name('stock-opname');
        Route::post('/stock-opname/adjust', [\App\Http\Controllers\Koperasi\PosController::class, 'adjustStock'])->name('stock-opname.adjust');
        Route::post('/stock-opname/quick-batch', [\App\Http\Controllers\Koperasi\PosController::class, 'quickBatchOpname'])->name('stock-opname.quick-batch');
        Route::get('/export/sales-monthly', [\App\Http\Controllers\Koperasi\PosController::class, 'exportMonthlySales'])->name('export.sales-monthly');
        Route::get('/export/stock-opname', [\App\Http\Controllers\Koperasi\PosController::class, 'exportStockOpname'])->name('export.stock-opname');
        Route::get('/export/product-template', [\App\Http\Controllers\Koperasi\PosController::class, 'exportTemplate'])->name('export.product-template');
    });
});

// ─── Halaman Maintenance Publik ─────────────────────────────────────────────
Route::get('/maintenance', [\App\Http\Controllers\System\MaintenanceController::class, 'index'])->name('maintenance');
