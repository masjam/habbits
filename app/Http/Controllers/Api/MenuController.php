<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PerformanceAssignment;
use App\Models\PerformanceEvaluation;
use App\Models\Setting;
use App\Policies\PerformanceEvaluationPolicy;
use Illuminate\Http\Request;

class MenuController extends Controller
{
    /**
     * Kembalikan struktur menu dinamis sesuai role, gender, dan feature flag (paritas Sidebar.vue & HandleInertiaRequests).
     */
    public function index(Request $request)
    {
        $user = $request->user();
        $user->loadMissing('roles');
        $roles = $user->getRoleNames()->values()->all();
        $settings = Setting::allCached();

        $allowedKeys = [
            'maintenance_mode', 'dark_mode_active', 'app_name',
            'feature_presensi', 'feature_habit', 'feature_jurnal',
            'feature_administrasi_guru', 'feature_arsip', 'feature_kpi',
            'feature_divisi', 'feature_badges', 'feature_cuti',
            'feature_idcard', 'feature_notes', 'attendance_mode_gps',
            'attendance_mode_rfid', 'attendance_mode_fingerprint',
            'gamification_active', 'monthly_target_score',
            'presensi_work_start', 'presensi_work_end', 'announcement_text',
        ];
        $globalSettings = array_intersect_key($settings, array_flip($allowedKeys));

        $hasAnyRole = fn (array $targets): bool => count(array_intersect($roles, $targets)) > 0;
        $hasRole = fn (string $role): bool => in_array($role, $roles, true);

        $featureEnabled = function (string $key) use ($globalSettings): bool {
            $val = $globalSettings[$key] ?? null;
            if (in_array($key, ['feature_presensi', 'feature_arsip', 'feature_kpi', 'feature_habit', 'feature_administrasi_guru'], true)) {
                return $val === null || $val === '1' || $val === 'true' || $val === true;
            }
            return $val === '1' || $val === 'true' || $val === true;
        };

        $jurnalVal = $globalSettings['feature_jurnal'] ?? null;
        $featureJurnalEnabled = $jurnalVal !== 'false' && $jurnalVal !== '0';
        $isFemale = $user->gender === 'P';

        $isKpiApprover = app(PerformanceEvaluationPolicy::class)->isApprover($user);
        $hasKpiAssignments = false;
        $pendingKpiApprovals = 0;
        try {
            $hasKpiAssignments = PerformanceAssignment::active()->where('assessor_id', $user->id)->exists();
            if ($isKpiApprover) {
                $pendingKpiApprovals = PerformanceEvaluation::submitted()->count();
            }
        } catch (\Throwable) {
            // Abaikan bila tabel delegasi KPI belum dimigrasi
        }

        $directMenus = array_values(array_filter([
            ['key' => 'dashboard', 'label' => 'Dashboard', 'visible' => true],
            ['key' => 'kepala-sekolah-dashboard', 'label' => 'Dashboard Kepala Sekolah', 'visible' => $hasRole('kepala_sekolah')],
            ['key' => 'pegawai-dashboard', 'label' => 'Dashboard Pegawai', 'visible' => $hasRole('user') && $hasAnyRole(['admin', 'superadmin'])],
            ['key' => 'presensiku', 'label' => 'Presensiku', 'visible' => $hasRole('user') && $featureEnabled('feature_presensi')],
            ['key' => 'input-habit', 'label' => 'Input Habit Harian', 'visible' => $hasRole('user') && $featureEnabled('feature_habit')],
        ], fn ($item) => $item['visible']));

        $rawGroups = [
            [
                'key' => 'ibadah',
                'label' => 'Ibadah & Keislaman',
                'visible' => true,
                'items' => [
                    ['key' => 'quran-hadis', 'label' => "Al-Qur'an & Hadis", 'visible' => true],
                    ['key' => 'dzikir', 'label' => 'Dzikir Pagi & Petang', 'visible' => true],
                    ['key' => 'hpt', 'label' => 'HPT Online', 'visible' => true],
                    ['key' => 'qiblat', 'label' => 'Arah Kiblat', 'visible' => true],
                ],
            ],
            [
                'key' => 'capaian-catatan',
                'label' => 'Capaian & Catatan',
                'visible' => $hasRole('user'),
                'items' => [
                    ['key' => 'rekap-quran', 'label' => 'Rekap Al-Quran', 'visible' => $hasRole('user') && $featureEnabled('feature_habit')],
                    ['key' => 'kajian', 'label' => 'Jurnal Kajian & Hadits', 'visible' => $hasRole('user') && $featureEnabled('feature_habit')],
                    ['key' => 'voucher-habit', 'label' => 'Voucher Habit', 'visible' => $hasRole('user') && $featureEnabled('feature_habit')],
                    ['key' => 'haid', 'label' => 'Catatan Haid', 'visible' => $hasRole('user') && $isFemale],
                ],
            ],
            [
                'key' => 'pekerjaan-kepegawaian',
                'label' => 'Pekerjaan & Kepegawaian',
                'visible' => $hasRole('user') && !$hasAnyRole(['admin', 'superadmin']),
                'items' => [
                    ['key' => 'jurnal-guru', 'label' => 'Jurnal Harian Guru', 'visible' => $hasRole('user') && $featureJurnalEnabled],
                    ['key' => 'administrasi-guru', 'label' => 'Administrasi Guru', 'visible' => $hasRole('user') && $featureEnabled('feature_administrasi_guru')],
                    ['key' => 'arsip-kepegawaian', 'label' => 'Arsip Kepegawaian', 'visible' => $hasRole('user') && $featureEnabled('feature_arsip')],
                    ['key' => 'rapor-kpi', 'label' => 'Rapor Kinerja (KPI)', 'visible' => $hasRole('user') && $featureEnabled('feature_kpi')],
                    ['key' => 'tugas-penilaian-kpi', 'label' => 'Tugas Penilaian Saya', 'visible' => $hasKpiAssignments && $featureEnabled('feature_kpi')],
                ],
            ],
            [
                'key' => 'komunikasi',
                'label' => 'Komunikasi & Rapat',
                'visible' => true,
                'items' => [
                    ['key' => 'notifikasi', 'label' => 'Pesan & Notifikasi', 'visible' => true],
                    ['key' => 'buat-pengumuman', 'label' => 'Buat Pengumuman', 'visible' => $hasAnyRole(['admin', 'superadmin', 'kepala_sekolah'])],
                    ['key' => 'chat', 'label' => 'Chat Pegawai', 'visible' => true],
                    ['key' => 'notulen', 'label' => 'Notulen Rapat', 'visible' => true],
                ],
            ],
            [
                'key' => 'tata-usaha',
                'label' => 'Tata Usaha',
                'visible' => $hasAnyRole(['tata_usaha', 'kepala_sekolah', 'superadmin']),
                'items' => [
                    ['key' => 'tata-usaha-dashboard', 'label' => 'Dashboard Tata Usaha', 'visible' => $hasAnyRole(['tata_usaha', 'superadmin'])],
                    ['key' => 'surat-masuk', 'label' => 'Surat Masuk', 'visible' => true],
                    ['key' => 'surat-keluar', 'label' => 'Surat Keluar', 'visible' => true],
                    ['key' => 'disposisi', 'label' => 'Disposisi', 'visible' => true],
                    ['key' => 'pengaturan-surat', 'label' => 'Pengaturan Surat', 'visible' => true, 'web_only' => true],
                ],
            ],
            [
                'key' => 'koperasi',
                'label' => 'Koperasi Rabbani',
                'visible' => $hasAnyRole(['koperasi', 'superadmin']),
                'items' => [
                    ['key' => 'koperasi-dashboard', 'label' => 'Dashboard Koperasi', 'visible' => true],
                    ['key' => 'koperasi-pos', 'label' => 'Kasir POS Voucher', 'visible' => true],
                    ['key' => 'koperasi-products', 'label' => 'Katalog Barang', 'visible' => true],
                    ['key' => 'koperasi-discounts', 'label' => 'Diskon & Promo', 'visible' => true],
                    ['key' => 'koperasi-stock-opname', 'label' => 'Stok Opname', 'visible' => true],
                    ['key' => 'koperasi-history', 'label' => 'Riwayat Transaksi', 'visible' => true],
                    ['key' => 'koperasi-reports', 'label' => 'Laporan Koperasi', 'visible' => true],
                    ['key' => 'koperasi-settings', 'label' => 'Identitas Koperasi', 'visible' => true],
                    ['key' => 'koperasi-members', 'label' => 'Member Pegawai', 'visible' => true],
                    ['key' => 'koperasi-bon', 'label' => 'BON / Piutang', 'visible' => true],
                ],
            ],
            [
                'key' => 'monitoring-guru',
                'label' => ($hasRole('kurikulum') && !$hasAnyRole(['kepala_sekolah', 'admin', 'superadmin'])) ? 'Kurikulum' : 'Monitoring Guru',
                'visible' => $hasAnyRole(['admin', 'superadmin', 'kepala_sekolah', 'kurikulum']),
                'items' => [
                    ['key' => 'kurikulum-dashboard', 'label' => 'Dashboard Kurikulum', 'visible' => $hasAnyRole(['kurikulum', 'superadmin'])],
                    ['key' => 'rekap-administrasi-guru', 'label' => 'Rekap Administrasi Guru', 'visible' => $featureEnabled('feature_administrasi_guru')],
                    ['key' => 'rekap-jurnal-guru', 'label' => 'Rekap Jurnal Guru', 'visible' => $hasAnyRole(['admin', 'superadmin', 'kepala_sekolah'])],
                    ['key' => 'evaluasi-kpi', 'label' => 'Evaluasi Kinerja (KPI)', 'visible' => $hasAnyRole(['admin', 'superadmin', 'kepala_sekolah']) && $featureEnabled('feature_kpi')],
                ],
            ],
            [
                'key' => 'presensi-jadwal',
                'label' => 'Presensi & Jadwal',
                'visible' => $hasAnyRole(['admin', 'superadmin']) && $featureEnabled('feature_presensi'),
                'items' => [
                    ['key' => 'rekap-presensi', 'label' => 'Rekap Presensi', 'visible' => true],
                    ['key' => 'jadwal-piket', 'label' => 'Jam Kerja Harian & Piket', 'visible' => true, 'web_only' => true],
                    ['key' => 'jadwal-khusus', 'label' => 'Jadwal Khusus Tertentu', 'visible' => true, 'web_only' => true],
                    ['key' => 'hari-libur', 'label' => 'Hari Libur Nasional & Instansi', 'visible' => true, 'web_only' => true],
                ],
            ],
            [
                'key' => 'habit-voucher',
                'label' => 'Habit & Reward',
                'visible' => $hasAnyRole(['admin', 'superadmin']) && $featureEnabled('feature_habit'),
                'items' => [
                    ['key' => 'semua-laporan', 'label' => 'Semua Laporan Habit', 'visible' => true],
                    ['key' => 'belum-isi-habit', 'label' => 'Cek Belum Isi Habit', 'visible' => $hasRole('superadmin')],
                    ['key' => 'voucher-koperasi', 'label' => 'Reward Habits', 'visible' => true],
                    ['key' => 'master-habit', 'label' => 'Master Data Habit', 'visible' => true, 'web_only' => true],
                ],
            ],
            [
                'key' => 'kepegawaian',
                'label' => 'Kepegawaian',
                'visible' => $hasAnyRole(['admin', 'superadmin']),
                'items' => [
                    ['key' => 'daftar-user', 'label' => 'Daftar User', 'visible' => true],
                    ['key' => 'daftar-divisi', 'label' => 'Daftar Divisi', 'visible' => $featureEnabled('feature_divisi'), 'web_only' => true],
                    ['key' => 'verifikasi-arsip', 'label' => 'Verifikasi Arsip Pegawai', 'visible' => $featureEnabled('feature_arsip')],
                ],
            ],
            [
                'key' => 'pengaturan-sistem',
                'label' => 'Pengaturan & Sistem',
                'visible' => $hasAnyRole(['admin', 'superadmin']),
                'items' => [
                    ['key' => 'settings', 'label' => 'Pengaturan Sistem', 'visible' => true, 'web_only' => true],
                    ['key' => 'settings-hr', 'label' => 'Fitur HR & Lanjutan', 'visible' => $hasRole('superadmin'), 'web_only' => true],
                    ['key' => 'login-logs', 'label' => 'Log Akses Login', 'visible' => $hasRole('superadmin'), 'web_only' => true],
                    ['key' => 'system-monitor', 'label' => 'Pemantauan Sistem', 'visible' => $hasRole('superadmin'), 'web_only' => true],
                ],
            ],
        ];

        $menuGroups = [];
        foreach ($rawGroups as $group) {
            if (!$group['visible']) {
                continue;
            }
            $visibleItems = array_values(array_filter($group['items'], fn ($item) => $item['visible']));
            if (empty($visibleItems)) {
                continue;
            }
            $menuGroups[] = [
                'key' => $group['key'],
                'label' => $group['label'],
                'items' => array_map(function ($item) {
                    unset($item['visible']);
                    return $item;
                }, $visibleItems),
            ];
        }

        return response()->json([
            'success' => true,
            'message' => 'Struktur menu berhasil diambil.',
            'data' => [
                'roles' => $roles,
                'is_actual_superadmin' => $user->isActualSuperadmin(),
                'global_settings' => $globalSettings,
                'kpi_nav' => [
                    'has_assignments' => $hasKpiAssignments,
                    'is_approver' => $isKpiApprover,
                    'pending_approvals' => $pendingKpiApprovals,
                ],
                'unread_count' => $user->getCachedUnreadNotificationsCount(),
                'direct_menus' => array_map(function ($item) {
                    unset($item['visible']);
                    return $item;
                }, $directMenus),
                'menu_groups' => $menuGroups,
            ],
        ]);
    }
}
