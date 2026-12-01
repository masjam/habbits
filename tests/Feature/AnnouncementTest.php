<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AnnouncementTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_and_kepala_sekolah_can_manage_announcement_and_employee_sees_it(): void
    {
        $this->seed([RoleSeeder::class]);
        Setting::updateOrCreate(['key' => 'maintenance_mode'], ['value' => '0']);

        $ks = User::factory()->create(['password' => Hash::make('password')]);
        $ks->assignRole('kepala_sekolah');

        $admin = User::factory()->create(['password' => Hash::make('password')]);
        $admin->assignRole('admin');

        $pegawai = User::factory()->create(['password' => Hash::make('password')]);
        $pegawai->assignRole('user');

        // Plain user cannot access or update announcements
        $this->actingAs($pegawai)
            ->getJson(route('admin.announcements.index'))
            ->assertStatus(403);

        $this->actingAs($pegawai)
            ->postJson(route('admin.announcements.update'), ['announcement_text' => 'Hack'])
            ->assertStatus(403);

        // Kepala Sekolah can open and update announcement
        $this->actingAs($ks)
            ->get(route('admin.announcements.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Admin/Announcements/Index'));

        $this->actingAs($ks)
            ->post(route('admin.announcements.update'), [
                'announcement_text' => 'Rapat evaluasi hari Jumat pukul 13.00 WIB.',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        // Admin can also update announcement
        $this->actingAs($admin)
            ->post(route('admin.announcements.update'), [
                'announcement_text' => 'Pengisian habit maksimal tanggal 5 bulan berikutnya.',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        // Employee sees updated announcement on /dashboard
        $this->actingAs($pegawai)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('dashboard.announcement', 'Pengisian habit maksimal tanggal 5 bulan berikutnya.')
            );
    }
}
