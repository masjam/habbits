<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\DashboardController as ApiDashboardController;
use App\Http\Controllers\Api\FormHabitController as ApiFormHabitController;

Route::post('/login', [\App\Http\Controllers\Api\AuthController::class, 'login'])
    ->middleware('throttle:api-login');

// Endpoint Push Absensi Fingerprint (ADMS / Script Sync)
Route::post('/fingerprint/sync', [\App\Http\Controllers\Api\FingerprintController::class, 'sync'])
    ->middleware('throttle:60,1');

// Tahap 3: Verifikasi Publik QR Code
Route::get('/verifikasi-surat/{uuid}', [\App\Http\Controllers\Api\PublicVerificationController::class, 'verifySuratKeluar'])
    ->middleware('throttle:30,1');
Route::get('/verifikasi-surat/{uuid}/download', [\App\Http\Controllers\System\PublicVerificationController::class, 'downloadSuratKeluar'])
    ->middleware('throttle:30,1');
Route::get('/verifikasi-notulen/{uuid}', [\App\Http\Controllers\Api\PublicVerificationController::class, 'verifyNotulen'])
    ->middleware('throttle:30,1');

// Tahap 5: Kiosk RFID Scan (Publik dengan Kiosk API Token)
Route::post('/kiosk-rfid/scan', [\App\Http\Controllers\Corporate\AttendanceRFIDController::class, 'processScan'])
    ->middleware('throttle:kiosk-scan');

Route::middleware('api.token')->group(function () {
    Route::get('/user', function (Request $request) {
        return new \App\Http\Resources\UserResource($request->user());
    });
    Route::get('/menu', [\App\Http\Controllers\Api\MenuController::class, 'index']);
    Route::get('/dashboard', [ApiDashboardController::class, 'index']);
    Route::get('/history', [\App\Http\Controllers\Api\HistoryController::class, 'index']);
    Route::get('/history/{date}', [\App\Http\Controllers\Api\HistoryController::class, 'show']);
    Route::get('/form-habit', [ApiFormHabitController::class, 'index']);
    Route::post('/form-habit', [ApiFormHabitController::class, 'store']);
    
    Route::get('/habits', [\App\Http\Controllers\Api\HabitController::class, 'index']);
    
    Route::post('/haid/toggle', [\App\Http\Controllers\Api\MenstruationController::class, 'toggle']);
    Route::get('/haid/history', [\App\Http\Controllers\Api\MenstruationController::class, 'history']);
    Route::put('/haid/{id}', [\App\Http\Controllers\Api\MenstruationController::class, 'update']);
    
    Route::get('/profile', [\App\Http\Controllers\Api\ProfileController::class, 'show']);
    Route::post('/profile/update', [\App\Http\Controllers\Api\ProfileController::class, 'updateProfile']);
    Route::put('/profile/password', [\App\Http\Controllers\Api\ProfileController::class, 'updatePassword']);

    // Tahap 1: Presensi Pegawai
    Route::get('/presensi', [\App\Http\Controllers\Api\AttendanceController::class, 'index']);
    Route::post('/presensi/check-in', [\App\Http\Controllers\Api\AttendanceController::class, 'checkIn']);
    Route::post('/presensi/check-out', [\App\Http\Controllers\Api\AttendanceController::class, 'checkOut']);
    Route::post('/presensi/izin', [\App\Http\Controllers\Api\AttendanceController::class, 'storePermit']);
    Route::patch('/presensi/{attendance}/keterangan-terlambat', [\App\Http\Controllers\Api\AttendanceController::class, 'updateLateReason']);

    // Tahap 1: Voucher Habit
    Route::get('/habit/vouchers', [\App\Http\Controllers\Api\HabitVoucherController::class, 'index']);
    Route::post('/habit/vouchers/{voucher}/claim', [\App\Http\Controllers\Api\HabitVoucherController::class, 'claim']);
    Route::post('/habit/vouchers/{voucher}/convert-to-rfid', [\App\Http\Controllers\Api\HabitVoucherController::class, 'convertToRfid']);

    // Tahap 1: Al-Qur'an, Rekap & Kajian
    Route::get('/quran/sesi-hari-ini', [\App\Http\Controllers\Personal\QuranHadisController::class, 'getTodaySessions']);
    Route::post('/quran/tandai-baca', [\App\Http\Controllers\Personal\QuranHadisController::class, 'tandaiBaca']);
    Route::delete('/quran/hapus-sesi/{sesiId}', [\App\Http\Controllers\Personal\QuranHadisController::class, 'hapusSesi']);
    Route::get('/rekap-quran', [\App\Http\Controllers\Api\QuranRecapController::class, 'index']);
    Route::get('/kajian', [\App\Http\Controllers\Api\KajianController::class, 'index']);

    // Tahap 1: Notifikasi & Push Subscription
    Route::get('/notifications', [\App\Http\Controllers\Api\NotificationController::class, 'index']);
    Route::post('/notifications/{id}/read', [\App\Http\Controllers\Api\NotificationController::class, 'markAsRead']);
    Route::post('/notifications/read-all', [\App\Http\Controllers\Api\NotificationController::class, 'markAllAsRead']);
    Route::get('/push-subscriptions/vapid-public-key', [\App\Http\Controllers\System\PushSubscriptionController::class, 'vapidPublicKey']);
    Route::get('/push-subscriptions/status', [\App\Http\Controllers\System\PushSubscriptionController::class, 'status']);
    Route::post('/push-subscriptions', [\App\Http\Controllers\System\PushSubscriptionController::class, 'store']);
    Route::post('/push-subscriptions/destroy', [\App\Http\Controllers\System\PushSubscriptionController::class, 'destroy']);
    Route::post('/push-subscriptions/test', [\App\Http\Controllers\System\PushSubscriptionController::class, 'sendTest']);

    // Tahap 2: Jurnal Harian Guru
    Route::get('/teacher-journals', [\App\Http\Controllers\Api\TeacherJournalController::class, 'index']);
    Route::post('/teacher-journals', [\App\Http\Controllers\Api\TeacherJournalController::class, 'store']);
    Route::get('/teacher-journals/{teacherJournal}', [\App\Http\Controllers\Api\TeacherJournalController::class, 'show']);
    Route::match(['put', 'patch', 'post'], '/teacher-journals/{teacherJournal}', [\App\Http\Controllers\Api\TeacherJournalController::class, 'update']);
    Route::delete('/teacher-journals/{teacherJournal}', [\App\Http\Controllers\Api\TeacherJournalController::class, 'destroy']);

    // Tahap 2: Arsip Kepegawaian (E-Filing)
    Route::get('/employee-documents', [\App\Http\Controllers\Api\EmployeeDocumentController::class, 'index']);
    Route::post('/employee-documents', [\App\Http\Controllers\Api\EmployeeDocumentController::class, 'store']);
    Route::get('/employee-documents/{employeeDocument}/preview', [\App\Http\Controllers\Corporate\EmployeeDocumentController::class, 'preview']);
    Route::get('/employee-documents/{employeeDocument}/download', [\App\Http\Controllers\Corporate\EmployeeDocumentController::class, 'download']);
    Route::delete('/employee-documents/{employeeDocument}', [\App\Http\Controllers\Api\EmployeeDocumentController::class, 'destroy']);
    Route::patch('/employee-documents/{employeeDocument}/verify', [\App\Http\Controllers\Api\EmployeeDocumentController::class, 'verify']);

    // Tahap 2: Administrasi Guru
    Route::get('/administrasi-guru', [\App\Http\Controllers\Api\TeacherAdministrationController::class, 'index']);
    Route::post('/administrasi-guru', [\App\Http\Controllers\Api\TeacherAdministrationController::class, 'store']);
    Route::match(['post', 'put', 'patch'], '/administrasi-guru/{teacherAdministration}', [\App\Http\Controllers\Api\TeacherAdministrationController::class, 'update']);
    Route::delete('/administrasi-guru/{teacherAdministration}', [\App\Http\Controllers\Api\TeacherAdministrationController::class, 'destroy']);
    Route::get('/administrasi-guru/{teacherAdministration}/preview', [\App\Http\Controllers\Corporate\TeacherAdministrationController::class, 'preview']);
    Route::get('/administrasi-guru/{teacherAdministration}/download', [\App\Http\Controllers\Corporate\TeacherAdministrationController::class, 'download']);

    // Tahap 2: Penilaian Kinerja (KPI)
    Route::get('/performance-evaluations', [\App\Http\Controllers\Api\PerformanceEvaluationController::class, 'userIndex']);
    Route::get('/performance-evaluations/assigned', [\App\Http\Controllers\Api\PerformanceEvaluationController::class, 'assignedIndex']);
    Route::get('/performance-evaluations/assigned/insight', [\App\Http\Controllers\Corporate\AssignedPerformanceController::class, 'insight']);
    Route::post('/performance-evaluations/assigned/draft', [\App\Http\Controllers\Api\PerformanceEvaluationController::class, 'saveDraft']);
    Route::post('/performance-evaluations/assigned/submit', [\App\Http\Controllers\Api\PerformanceEvaluationController::class, 'submit']);

    // Tahap 2: Notulen Rapat
    Route::get('/notulen', [\App\Http\Controllers\Api\NotulenController::class, 'index']);
    Route::get('/notulen/participants', [\App\Http\Controllers\Api\NotulenController::class, 'participants']);
    Route::post('/notulen', [\App\Http\Controllers\Api\NotulenController::class, 'store']);
    Route::get('/notulen/{notulen}', [\App\Http\Controllers\Api\NotulenController::class, 'show']);
    Route::match(['put', 'patch', 'post'], '/notulen/{notulen}', [\App\Http\Controllers\Api\NotulenController::class, 'update']);
    Route::post('/notulen/{notulen}/hadir', [\App\Http\Controllers\Api\NotulenController::class, 'markHadir']);
    Route::post('/notulen/{notulen}/approve', [\App\Http\Controllers\Api\NotulenController::class, 'approve']);
    Route::delete('/notulen/{notulen}', [\App\Http\Controllers\Api\NotulenController::class, 'destroy']);
    Route::get('/notulen/{notulen}/dokumentasi/{filename}', [\App\Http\Controllers\Corporate\NotulenController::class, 'serveDokumentasi']);

    // Tahap 2: Chat Pegawai
    Route::get('/chat/contacts', [\App\Http\Controllers\Api\ChatController::class, 'contacts']);
    Route::get('/chat/conversations', [\App\Http\Controllers\Chat\ChatController::class, 'conversations'])->middleware('throttle:120,1');
    Route::get('/chat/unread-count', [\App\Http\Controllers\Chat\ChatController::class, 'unreadTotal'])->middleware('throttle:120,1');
    Route::post('/chat/direct/{targetUser}', [\App\Http\Controllers\Chat\ChatController::class, 'startDirect'])->middleware('throttle:30,1');
    Route::post('/chat/group', [\App\Http\Controllers\Chat\ChatController::class, 'createGroup'])->middleware('throttle:30,1');
    Route::get('/chat/{conversation}/messages', [\App\Http\Controllers\Chat\ChatController::class, 'messages'])->middleware('throttle:120,1');
    Route::post('/chat/{conversation}/messages', [\App\Http\Controllers\Chat\ChatController::class, 'sendMessage'])->middleware('throttle:60,1');
    Route::post('/chat/{conversation}/read', [\App\Http\Controllers\Chat\ChatController::class, 'markAsRead'])->middleware('throttle:120,1');
    Route::get('/chat/attachment/{message}', [\App\Http\Controllers\Chat\ChatController::class, 'attachment'])->middleware('throttle:60,1');

    // Tahap 2: Disposisi Pegawai
    Route::get('/disposisi', [\App\Http\Controllers\Api\DisposisiController::class, 'index']);
    Route::get('/disposisi/{disposisi}', [\App\Http\Controllers\TataUsaha\DisposisiController::class, 'show']);
    Route::put('/disposisi/{disposisi}/status', [\App\Http\Controllers\TataUsaha\DisposisiController::class, 'updateStatus']);

    // Tahap 3: Modul Tata Usaha & Kepala Sekolah
    Route::middleware('role:tata_usaha|superadmin|kepala_sekolah')->prefix('tata-usaha')->group(function () {
        Route::get('/surat-masuk', [\App\Http\Controllers\Api\TataUsaha\SuratMasukController::class, 'index']);
        Route::post('/surat-masuk', [\App\Http\Controllers\Api\TataUsaha\SuratMasukController::class, 'store']);
        Route::match(['put', 'patch', 'post'], '/surat-masuk/{suratMasuk}', [\App\Http\Controllers\Api\TataUsaha\SuratMasukController::class, 'update']);
        Route::delete('/surat-masuk/{suratMasuk}', [\App\Http\Controllers\Api\TataUsaha\SuratMasukController::class, 'destroy']);
        Route::get('/surat-masuk/{suratMasuk}/file', [\App\Http\Controllers\TataUsaha\SuratMasukController::class, 'file']);

        Route::get('/pengaturan-surat', [\App\Http\Controllers\Api\TataUsaha\SettingController::class, 'index']);
        Route::post('/pengaturan-surat', [\App\Http\Controllers\Api\TataUsaha\SettingController::class, 'update']);

        Route::get('/surat-keluar', [\App\Http\Controllers\Api\TataUsaha\SuratKeluarController::class, 'index']);
        Route::post('/surat-keluar', [\App\Http\Controllers\Api\TataUsaha\SuratKeluarController::class, 'store']);
        Route::get('/surat-keluar/builder', [\App\Http\Controllers\Api\TataUsaha\SuratKeluarController::class, 'builder']);
        Route::post('/surat-keluar/preview', [\App\Http\Controllers\TataUsaha\SuratKeluarController::class, 'preview']);
        Route::post('/surat-keluar/generate', [\App\Http\Controllers\Api\TataUsaha\SuratKeluarController::class, 'generate']);
        Route::get('/surat-keluar/{suratKeluar}/edit-builder', [\App\Http\Controllers\Api\TataUsaha\SuratKeluarController::class, 'editBuilder']);
        Route::match(['post', 'put', 'patch'], '/surat-keluar/{suratKeluar}/update-builder', [\App\Http\Controllers\Api\TataUsaha\SuratKeluarController::class, 'updateBuilder']);
        Route::post('/surat-keluar/{suratKeluar}/approve', [\App\Http\Controllers\Api\TataUsaha\SuratKeluarController::class, 'approve']);
        Route::get('/surat-keluar/{suratKeluar}/file', [\App\Http\Controllers\TataUsaha\SuratKeluarController::class, 'file']);
        Route::delete('/surat-keluar/{suratKeluar}', [\App\Http\Controllers\Api\TataUsaha\SuratKeluarController::class, 'destroy']);

        Route::get('/disposisi', [\App\Http\Controllers\Api\TataUsaha\DisposisiController::class, 'index']);
        Route::post('/disposisi', [\App\Http\Controllers\Api\TataUsaha\DisposisiController::class, 'store']);
        Route::put('/disposisi/{disposisi}', [\App\Http\Controllers\Api\TataUsaha\DisposisiController::class, 'update']);
        Route::delete('/disposisi/{disposisi}', [\App\Http\Controllers\Api\TataUsaha\DisposisiController::class, 'destroy']);
    });

    // Tahap 4: Modul Petugas Koperasi (POS, Member/Bon, Produk, Diskon, Stock Opname, Laporan)
    Route::middleware('role:koperasi|superadmin')->prefix('koperasi')->group(function () {
        Route::get('/dashboard', [\App\Http\Controllers\Api\Koperasi\PosController::class, 'dashboard']);
        Route::get('/pos', [\App\Http\Controllers\Api\Koperasi\PosController::class, 'index']);
        Route::post('/pos/check', [\App\Http\Controllers\Koperasi\PosController::class, 'checkVoucher']);
        Route::post('/pos/rfid-scan', [\App\Http\Controllers\Koperasi\PosController::class, 'scanRfid']);
        Route::post('/pos/convert-voucher', [\App\Http\Controllers\Koperasi\PosController::class, 'convertVoucherToRfid']);
        Route::post('/pos/checkout', [\App\Http\Controllers\Api\Koperasi\PosController::class, 'checkout']);
        Route::post('/pos/redeem', [\App\Http\Controllers\Api\Koperasi\PosController::class, 'redeem']);
        Route::post('/pos/cancel/{voucher}', [\App\Http\Controllers\Api\Koperasi\PosController::class, 'cancel']);
        Route::get('/history', [\App\Http\Controllers\Api\Koperasi\PosController::class, 'history']);

        Route::get('/members', [\App\Http\Controllers\Api\Koperasi\MemberBonController::class, 'members']);
        Route::post('/members', [\App\Http\Controllers\Api\Koperasi\MemberBonController::class, 'storeMember']);
        Route::post('/members/pegawai/{user}/topup', [\App\Http\Controllers\Api\Koperasi\MemberBonController::class, 'topupUser']);
        Route::post('/members/pegawai/{user}/bon-limit', [\App\Http\Controllers\Api\Koperasi\MemberBonController::class, 'updateUserBonLimit']);
        Route::post('/members/{member}/topup', [\App\Http\Controllers\Api\Koperasi\MemberBonController::class, 'topupMember']);
        Route::delete('/members/{member}', [\App\Http\Controllers\Api\Koperasi\MemberBonController::class, 'destroyMember']);

        Route::get('/bon', [\App\Http\Controllers\Api\Koperasi\MemberBonController::class, 'bonIndex']);
        Route::post('/bon/{transaction}/pay', [\App\Http\Controllers\Api\Koperasi\MemberBonController::class, 'payBon']);
        Route::post('/bon/pay-bulk', [\App\Http\Controllers\Api\Koperasi\MemberBonController::class, 'payBulkBon']);

        Route::get('/reports', [\App\Http\Controllers\Api\Koperasi\ReportController::class, 'index']);
        Route::post('/reports/expenses', [\App\Http\Controllers\Api\Koperasi\ReportController::class, 'storeExpense']);
        Route::post('/reports/close-cashier', [\App\Http\Controllers\Api\Koperasi\ReportController::class, 'closeCashier']);
        Route::get('/reports/export/profit-loss', [\App\Http\Controllers\Koperasi\ReportController::class, 'exportProfitLoss']);
        Route::get('/reports/export/stock-history', [\App\Http\Controllers\Koperasi\ReportController::class, 'exportStockHistory']);
        Route::get('/reports/export/member-transactions', [\App\Http\Controllers\Koperasi\ReportController::class, 'exportMemberTransactions']);
        Route::get('/reports/export/cash-flow', [\App\Http\Controllers\Koperasi\ReportController::class, 'exportCashFlow']);
        Route::get('/reports/export/deposit-debt', [\App\Http\Controllers\Koperasi\ReportController::class, 'exportDepositDebt']);

        Route::get('/settings', [\App\Http\Controllers\Api\Koperasi\PosController::class, 'settings']);
        Route::post('/settings', [\App\Http\Controllers\Api\Koperasi\PosController::class, 'updateSettings']);

        Route::get('/discounts', [\App\Http\Controllers\Api\Koperasi\DiscountController::class, 'index']);
        Route::post('/discounts', [\App\Http\Controllers\Api\Koperasi\DiscountController::class, 'store']);
        Route::put('/discounts/{discount}', [\App\Http\Controllers\Api\Koperasi\DiscountController::class, 'update']);
        Route::patch('/discounts/{discount}/toggle', [\App\Http\Controllers\Api\Koperasi\DiscountController::class, 'toggle']);
        Route::delete('/discounts/{discount}', [\App\Http\Controllers\Api\Koperasi\DiscountController::class, 'destroy']);

        Route::get('/products', [\App\Http\Controllers\Api\Koperasi\PosController::class, 'products']);
        Route::post('/products', [\App\Http\Controllers\Api\Koperasi\PosController::class, 'storeProduct']);
        Route::delete('/products/{product}', [\App\Http\Controllers\Api\Koperasi\PosController::class, 'destroyProduct']);
        Route::post('/products/import', [\App\Http\Controllers\Api\Koperasi\PosController::class, 'importProducts']);

        Route::get('/stock-opname', [\App\Http\Controllers\Api\Koperasi\PosController::class, 'stockOpname']);
        Route::post('/stock-opname/adjust', [\App\Http\Controllers\Api\Koperasi\PosController::class, 'adjustStock']);
        Route::post('/stock-opname/quick-batch', [\App\Http\Controllers\Api\Koperasi\PosController::class, 'quickBatchOpname']);

        Route::get('/export/sales-monthly', [\App\Http\Controllers\Koperasi\PosController::class, 'exportMonthlySales']);
        Route::get('/export/stock-opname', [\App\Http\Controllers\Koperasi\PosController::class, 'exportStockOpname']);
        Route::get('/export/product-template', [\App\Http\Controllers\Koperasi\PosController::class, 'exportTemplate']);
    });

    // Tahap 5: Broadcast Push Notification (Admin & Superadmin)
    Route::post('/push-subscriptions/broadcast', [\App\Http\Controllers\System\PushSubscriptionController::class, 'sendBroadcast'])
        ->middleware('role:admin|superadmin');

    // Tahap 5: Modul Admin, Kurikulum, Kepala Sekolah & Superadmin
    Route::middleware('api.bridge')->prefix('admin')->group(function () {
        Route::middleware('role:admin|superadmin')->group(function () {
            Route::get('/arsip-pegawai', [\App\Http\Controllers\Corporate\EmployeeDocumentController::class, 'manage']);

            Route::get('/presensi', [\App\Http\Controllers\Admin\AttendanceReportController::class, 'index']);
            Route::post('/presensi/approval', [\App\Http\Controllers\Admin\AttendanceReportController::class, 'updateApproval']);
            Route::post('/presensi/location', [\App\Http\Controllers\Admin\AttendanceReportController::class, 'updateLocation']);
            Route::post('/presensi/record', [\App\Http\Controllers\Admin\AttendanceReportController::class, 'updateRecord']);
            Route::post('/presensi/leave', [\App\Http\Controllers\Admin\AttendanceReportController::class, 'storeLeave']);
            Route::delete('/presensi/record/{id}', [\App\Http\Controllers\Admin\AttendanceReportController::class, 'deleteRecord']);
            Route::get('/presensi/export', [\App\Http\Controllers\Admin\AttendanceReportController::class, 'export']);
            Route::get('/presensi/export-pdf', [\App\Http\Controllers\Admin\AttendanceReportController::class, 'exportPdf']);

            Route::get('/laporan', [\App\Http\Controllers\Admin\LaporanController::class, 'index']);
            Route::get('/laporan/export', [\App\Http\Controllers\Admin\LaporanController::class, 'export']);
            Route::post('/laporan/target', [\App\Http\Controllers\Admin\LaporanController::class, 'updateTarget']);
            Route::get('/laporan/unfilled', [\App\Http\Controllers\Admin\LaporanController::class, 'unfilled'])->middleware('role:superadmin');
            Route::get('/laporan/unfilled/export', [\App\Http\Controllers\Admin\LaporanController::class, 'unfilledExport'])->middleware('role:superadmin');
            Route::get('/laporan/{user}', [\App\Http\Controllers\Admin\LaporanController::class, 'detail']);

            Route::get('/vouchers', [\App\Http\Controllers\Admin\VoucherReportController::class, 'index']);
            Route::post('/vouchers/generate', [\App\Http\Controllers\Admin\VoucherReportController::class, 'generate']);
            Route::post('/vouchers/redeem', [\App\Http\Controllers\Admin\VoucherReportController::class, 'redeem']);
            Route::post('/vouchers/{voucher}/unredeem', [\App\Http\Controllers\Admin\VoucherReportController::class, 'unredeem']);
            Route::post('/vouchers/settings', [\App\Http\Controllers\Admin\VoucherReportController::class, 'updateSettings']);

            Route::get('/habits', [\App\Http\Controllers\Admin\HabitController::class, 'index']);
            Route::post('/habits/reorder', [\App\Http\Controllers\Admin\HabitController::class, 'reorder']);
            Route::post('/habits', [\App\Http\Controllers\Admin\HabitController::class, 'store']);
            Route::put('/habits/{habit}', [\App\Http\Controllers\Admin\HabitController::class, 'update']);

            Route::get('/users', [\App\Http\Controllers\Admin\UserController::class, 'index']);
            Route::post('/users', [\App\Http\Controllers\Admin\UserController::class, 'store']);
            Route::post('/users/bulk-category', [\App\Http\Controllers\Admin\UserController::class, 'bulkUpdateCategory']);
            Route::put('/users/{user}', [\App\Http\Controllers\Admin\UserController::class, 'update']);
            Route::get('/users/template', [\App\Http\Controllers\Admin\UserController::class, 'downloadTemplate']);
            Route::post('/users/import', [\App\Http\Controllers\Admin\UserController::class, 'import']);
            Route::post('/users/{user}/reset-password', [\App\Http\Controllers\Admin\UserController::class, 'resetPassword']);
            Route::delete('/users/{user}', [\App\Http\Controllers\Admin\UserController::class, 'destroy']);
            Route::post('/users/{user}/badges', [\App\Http\Controllers\Admin\UserController::class, 'assignBadge']);
            Route::delete('/users/{user}/badges', [\App\Http\Controllers\Admin\UserController::class, 'removeBadge']);

            Route::get('/duty-schedules', [\App\Http\Controllers\Admin\DutyScheduleController::class, 'index']);
            Route::post('/duty-schedules', [\App\Http\Controllers\Admin\DutyScheduleController::class, 'store']);
            Route::delete('/duty-schedules/{dutySchedule}', [\App\Http\Controllers\Admin\DutyScheduleController::class, 'destroy']);
            Route::post('/duty-schedules/daily-work', [\App\Http\Controllers\Admin\DutyScheduleController::class, 'saveDailyWorkSchedules']);

            Route::get('/special-schedules', [\App\Http\Controllers\Admin\SpecialScheduleController::class, 'index']);
            Route::post('/special-schedules', [\App\Http\Controllers\Admin\SpecialScheduleController::class, 'store']);
            Route::match(['put', 'patch'], '/special-schedules/{special_schedule}', [\App\Http\Controllers\Admin\SpecialScheduleController::class, 'update']);
            Route::delete('/special-schedules/{special_schedule}', [\App\Http\Controllers\Admin\SpecialScheduleController::class, 'destroy']);

            Route::get('/holidays', [\App\Http\Controllers\Admin\HolidayController::class, 'index']);
            Route::post('/holidays/sync', [\App\Http\Controllers\Admin\HolidayController::class, 'syncOnline']);
            Route::post('/holidays', [\App\Http\Controllers\Admin\HolidayController::class, 'store']);
            Route::put('/holidays/{holiday}', [\App\Http\Controllers\Admin\HolidayController::class, 'update']);
            Route::delete('/holidays/{holiday}', [\App\Http\Controllers\Admin\HolidayController::class, 'destroy']);

            Route::get('/divisions', [\App\Http\Controllers\Admin\DivisionController::class, 'index']);
            Route::post('/divisions', [\App\Http\Controllers\Admin\DivisionController::class, 'store']);
            Route::match(['put', 'patch'], '/divisions/{division}', [\App\Http\Controllers\Admin\DivisionController::class, 'update']);
            Route::delete('/divisions/{division}', [\App\Http\Controllers\Admin\DivisionController::class, 'destroy']);

            Route::get('/settings', [\App\Http\Controllers\Admin\SettingController::class, 'index']);
            Route::get('/settings/hr', [\App\Http\Controllers\Admin\SettingController::class, 'hrIndex']);
            Route::post('/settings', [\App\Http\Controllers\Admin\SettingController::class, 'update']);
            Route::post('/settings/kiosk-token', [\App\Http\Controllers\Admin\SettingController::class, 'updateKioskToken']);

            Route::post('/academic-years', [\App\Http\Controllers\Admin\AcademicYearController::class, 'store']);
            Route::post('/academic-years/set-active', [\App\Http\Controllers\Admin\AcademicYearController::class, 'setActive']);
            Route::post('/academic-years/toggle-archive', [\App\Http\Controllers\Admin\AcademicYearController::class, 'toggleArchive']);
            Route::delete('/academic-years/{year}', [\App\Http\Controllers\Admin\AcademicYearController::class, 'destroy']);
            Route::get('/academic-years/{year}/export-archive', [\App\Http\Controllers\Admin\AcademicYearController::class, 'exportArchive']);
        });

        Route::middleware('role:admin|superadmin|kepala_sekolah|kurikulum')->group(function () {
            Route::get('/teacher-administrations', [\App\Http\Controllers\Admin\TeacherAdministrationReviewController::class, 'index']);
            Route::post('/teacher-administrations/{teacherAdministration}/verify', [\App\Http\Controllers\Admin\TeacherAdministrationReviewController::class, 'verify']);
            Route::delete('/teacher-administrations/{teacherAdministration}', [\App\Http\Controllers\Admin\TeacherAdministrationReviewController::class, 'destroy']);
            Route::get('/teacher-administrations/archive/{year}/download', [\App\Http\Controllers\Admin\AcademicYearController::class, 'exportArchive']);
        });

        Route::middleware('role:admin|superadmin|kepala_sekolah')->group(function () {
            Route::get('/announcements', [\App\Http\Controllers\Admin\AnnouncementController::class, 'index']);
            Route::post('/announcements', [\App\Http\Controllers\Admin\AnnouncementController::class, 'update']);

            Route::get('/performance-evaluations', [\App\Http\Controllers\Corporate\PerformanceEvaluationController::class, 'adminIndex']);
            Route::get('/performance-evaluations/insight', [\App\Http\Controllers\Corporate\PerformanceEvaluationController::class, 'insight']);
            Route::get('/performance-evaluations/export', [\App\Http\Controllers\Corporate\PerformanceEvaluationController::class, 'export']);
            Route::post('/performance-evaluations', [\App\Http\Controllers\Corporate\PerformanceEvaluationController::class, 'store']);
            Route::post('/performance-evaluations/{evaluation}/publish', [\App\Http\Controllers\Corporate\PerformanceEvaluationController::class, 'publish']);
            Route::post('/performance-evaluations/{evaluation}/unpublish', [\App\Http\Controllers\Corporate\PerformanceEvaluationController::class, 'unpublish']);
            Route::put('/performance-evaluations/rubric', [\App\Http\Controllers\Corporate\PerformanceEvaluationController::class, 'updateRubric']);
            Route::post('/performance-evaluations/rubric/reset', [\App\Http\Controllers\Corporate\PerformanceEvaluationController::class, 'resetRubric']);

            Route::get('/performance-evaluations/assignments', [\App\Http\Controllers\Corporate\PerformanceDelegationController::class, 'assignmentsIndex']);
            Route::post('/performance-evaluations/assignments', [\App\Http\Controllers\Corporate\PerformanceDelegationController::class, 'storeAssignment']);
            Route::post('/performance-evaluations/assignments/bulk', [\App\Http\Controllers\Corporate\PerformanceDelegationController::class, 'bulkStoreAssignment']);
            Route::delete('/performance-evaluations/assignments/{assignment}', [\App\Http\Controllers\Corporate\PerformanceDelegationController::class, 'revokeAssignment']);

            Route::get('/performance-evaluations/approvals', [\App\Http\Controllers\Corporate\PerformanceDelegationController::class, 'approvalsIndex']);
            Route::post('/performance-evaluations/approvals/bulk-approve', [\App\Http\Controllers\Corporate\PerformanceDelegationController::class, 'bulkApprove']);
            Route::post('/performance-evaluations/{evaluation}/approve', [\App\Http\Controllers\Corporate\PerformanceDelegationController::class, 'approve']);
            Route::post('/performance-evaluations/{evaluation}/update-and-approve', [\App\Http\Controllers\Corporate\PerformanceDelegationController::class, 'updateAndApprove']);
            Route::post('/performance-evaluations/{evaluation}/request-revision', [\App\Http\Controllers\Corporate\PerformanceDelegationController::class, 'requestRevision']);
            Route::post('/performance-evaluations/{evaluation}/reopen', [\App\Http\Controllers\Corporate\PerformanceDelegationController::class, 'reopen']);

            Route::get('/teacher-journals', [\App\Http\Controllers\Admin\TeacherJournalController::class, 'index']);
        });

        Route::middleware('role:superadmin')->group(function () {
            Route::get('/login-logs', [\App\Http\Controllers\Admin\LoginLogController::class, 'index']);
            Route::post('/settings/clean-photos', [\App\Http\Controllers\Admin\SettingController::class, 'cleanPhotos']);
            Route::get('/system-monitor', [\App\Http\Controllers\Admin\SystemMonitorController::class, 'metrics']);
            Route::post('/maintenance/toggle', [\App\Http\Controllers\System\MaintenanceController::class, 'toggle']);
        });
    });

    Route::post('/logout', [\App\Http\Controllers\Api\AuthController::class, 'logout']);
});
