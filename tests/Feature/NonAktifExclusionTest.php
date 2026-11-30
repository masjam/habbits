<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class NonAktifExclusionTest extends TestCase
{
    use RefreshDatabase;

    public function test_non_aktif_employee_is_hidden_from_recaps_but_visible_in_user_management(): void
    {
        $this->seed([RoleSeeder::class]);
        Setting::updateOrCreate(['key' => 'maintenance_mode'], ['value' => '0']);
        Setting::updateOrCreate(['key' => 'feature_presensi'], ['value' => '1']);
        Setting::updateOrCreate(['key' => 'feature_habit'], ['value' => '1']);

        $superadmin = User::factory()->create(['password' => Hash::make('password')]);
        $superadmin->assignRole('superadmin');

        $aktif = User::factory()->create([
            'name' => 'Pegawai Aktif Satu',
            'status_kehadiran' => 'Aktif',
            'divisi' => 'Guru Kelas',
            'password' => Hash::make('password'),
        ]);
        $aktif->assignRole('user');

        $nonAktif = User::factory()->create([
            'name' => 'Pegawai Non Aktif Dua',
            'status_kehadiran' => 'Non Aktif',
            'divisi' => 'Guru Kelas',
            'password' => Hash::make('password'),
        ]);
        $nonAktif->assignRole('user');

        $this->assertContains($aktif->id, User::getNonAdminUserIds());
        $this->assertNotContains($nonAktif->id, User::getNonAdminUserIds());

        // Visible in Manajemen User for superadmin
        $this->actingAs($superadmin)
            ->get(route('admin.users.index', ['category' => 'non_aktif']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('users.data', fn ($rows) => collect($rows)->pluck('name')->contains('Pegawai Non Aktif Dua'))
            );

        // Hidden from Rekap Presensi
        $this->actingAs($superadmin)
            ->get(route('admin.attendance.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('monthlyReportData', fn ($rows) => !collect($rows)->pluck('name')->contains('Pegawai Non Aktif Dua'))
            );

        // Hidden from Laporan Habit
        $this->actingAs($superadmin)
            ->get(route('admin.laporan'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('leaderboard.data', fn ($rows) => !collect($rows)->pluck('name')->contains('Pegawai Non Aktif Dua'))
            );

        // Hidden from Rekap Jurnal Guru
        $this->actingAs($superadmin)
            ->get(route('admin.teacher-journals.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('teacherSummaries', fn ($rows) => !collect($rows)->pluck('name')->contains('Pegawai Non Aktif Dua'))
            );

        // Hidden from Evaluasi KPI
        $this->actingAs($superadmin)
            ->get(route('admin.performance.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('employees.data', fn ($rows) => !collect($rows)->pluck('name')->contains('Pegawai Non Aktif Dua'))
            );
    }
}
