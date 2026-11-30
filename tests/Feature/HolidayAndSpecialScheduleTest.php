<?php

namespace Tests\Feature;

use App\Models\Holiday;
use App\Models\Setting;
use App\Models\SpecialSchedule;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class HolidayAndSpecialScheduleTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;
    protected User $pegawaiA;
    protected User $pegawaiB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([RoleSeeder::class]);
        Setting::updateOrCreate(['key' => 'maintenance_mode'], ['value' => '0']);
        Setting::updateOrCreate(['key' => 'feature_presensi'], ['value' => '1']);

        $this->admin = User::factory()->create(['password' => Hash::make('password')]);
        $this->admin->assignRole('admin');

        $this->pegawaiA = User::factory()->create(['name' => 'Pegawai A', 'password' => Hash::make('password')]);
        $this->pegawaiA->assignRole('user');

        $this->pegawaiB = User::factory()->create(['name' => 'Pegawai B', 'password' => Hash::make('password')]);
        $this->pegawaiB->assignRole('user');
    }

    public function test_admin_can_sync_online_holidays_and_preserve_manual_holidays(): void
    {
        $this->actingAs($this->pegawaiA)
            ->postJson(route('admin.holidays.sync'), ['year' => 2026])
            ->assertStatus(403);

        // Manual holiday on 2026-01-01 must not be overwritten by online sync
        $this->actingAs($this->admin)
            ->post(route('admin.holidays.store'), [
                'date' => '2026-01-01',
                'name' => 'Libur Manual Sekolah',
                'is_active' => true,
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $icsBody = implode("\r\n", [
            'BEGIN:VCALENDAR',
            'BEGIN:VEVENT',
            'DTSTART;VALUE=DATE:20260101',
            'DESCRIPTION:Hari libur nasional',
            'SUMMARY:Tahun Baru 2026 Online',
            'END:VEVENT',
            'BEGIN:VEVENT',
            'DTSTART;VALUE=DATE:20260817',
            'DESCRIPTION:Hari libur nasional',
            'SUMMARY:HUT RI ke-81',
            'END:VEVENT',
            'BEGIN:VEVENT',
            'DTSTART;VALUE=DATE:20261222',
            'DESCRIPTION:Perayaan',
            'SUMMARY:Hari Ibu',
            'END:VEVENT',
            'END:VCALENDAR',
        ]);

        Http::fake([
            'https://calendar.google.com/*' => Http::response($icsBody, 200),
            'https://date.nager.at/*' => Http::response([], 200),
        ]);

        $this->actingAs($this->admin)
            ->post(route('admin.holidays.sync'), ['year' => 2026])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertDatabaseHas('holidays', [
            'date' => '2026-01-01',
            'name' => 'Libur Manual Sekolah',
            'source' => 'manual',
        ]);
        $this->assertDatabaseHas('holidays', [
            'date' => '2026-08-17',
            'name' => 'HUT RI ke-81',
            'source' => 'online',
        ]);
    }

    public function test_effective_workdays_exclude_weekends_and_active_holidays(): void
    {
        // 2026-11-30 is Monday; 2026-11-28 is Saturday; 2026-11-29 is Sunday
        $this->assertTrue(Holiday::isEffectiveWorkday(Carbon::parse('2026-11-30')));
        $this->assertFalse(Holiday::isEffectiveWorkday(Carbon::parse('2026-11-28')));
        $this->assertFalse(Holiday::isEffectiveWorkday(Carbon::parse('2026-11-29')));

        Holiday::create([
            'date' => '2026-11-30',
            'name' => 'Libur Khusus',
            'source' => 'manual',
            'is_active' => true,
        ]);

        $this->assertFalse(Holiday::isEffectiveWorkday(Carbon::parse('2026-11-30')));
        $schedule = $this->pegawaiA->getEffectiveWorkSchedule('2026-11-30');
        $this->assertTrue($schedule['is_off_day']);
        $this->assertTrue($schedule['is_holiday']);
        $this->assertSame('Libur Khusus', $schedule['holiday_name']);

        // Attendance report for 2026-11 (21 weekdays minus 1 holiday = 20 effective workdays)
        Carbon::setTestNow(Carbon::parse('2026-11-30 10:00:00', 'Asia/Jakarta'));
        $this->actingAs($this->admin)
            ->get(route('admin.attendance.index', ['month' => '2026-11']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('monthlyReportData.0.total_hari_kerja', 20)
            );
        Carbon::setTestNow();
    }

    public function test_special_schedule_can_target_selected_employees_or_all(): void
    {
        // Holiday on 2026-12-25 (Friday)
        Holiday::create([
            'date' => '2026-12-25',
            'name' => 'Hari Raya',
            'source' => 'manual',
            'is_active' => true,
        ]);

        // Selected special schedule only for Pegawai A
        $this->actingAs($this->admin)
            ->post(route('admin.special-schedules.store'), [
                'name' => 'Piket Libur',
                'start_date' => '2026-12-25',
                'end_date' => '2026-12-25',
                'time_in' => '08:00',
                'time_out' => '12:00',
                'is_active' => true,
                'target_type' => 'selected',
                'user_ids' => [$this->pegawaiA->id],
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $schedA = $this->pegawaiA->getEffectiveWorkSchedule('2026-12-25');
        $schedB = $this->pegawaiB->getEffectiveWorkSchedule('2026-12-25');

        $this->assertTrue($schedA['is_special'] ?? false);
        $this->assertFalse($schedA['is_off_day']);
        $this->assertSame('08:00', substr((string) $schedA['work_start'], 0, 5));

        $this->assertFalse($schedB['is_special'] ?? false);
        $this->assertTrue($schedB['is_off_day']);
        $this->assertTrue($schedB['is_holiday'] ?? false);

        // Update to all employees
        $schedule = SpecialSchedule::first();
        $this->actingAs($this->admin)
            ->put(route('admin.special-schedules.update', $schedule), [
                'name' => 'Masuk Semua',
                'start_date' => '2026-12-25',
                'end_date' => '2026-12-25',
                'time_in' => '08:30',
                'time_out' => '13:00',
                'is_active' => true,
                'target_type' => 'all',
                'user_ids' => [],
            ])
            ->assertRedirect();

        $schedBAll = $this->pegawaiB->getEffectiveWorkSchedule('2026-12-25');
        $this->assertTrue($schedBAll['is_special'] ?? false);
        $this->assertFalse($schedBAll['is_off_day']);
    }

    public function test_admin_can_export_attendance_pdf_monthly_and_daily(): void
    {
        $this->actingAs($this->admin)
            ->get(route('admin.attendance.export-pdf', ['type' => 'monthly', 'month' => '2026-11']))
            ->assertOk();

        $this->actingAs($this->admin)
            ->get(route('admin.attendance.export-pdf', ['type' => 'daily', 'date' => '2026-11-30']))
            ->assertOk();
    }
}
