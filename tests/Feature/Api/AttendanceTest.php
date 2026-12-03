<?php

namespace Tests\Feature\Api;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AttendanceTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsApiUser(): array
    {
        Role::firstOrCreate(['name' => 'user', 'guard_name' => 'web']);
        $user = User::factory()->create();
        $user->assignRole('user');
        $plain = Str::random(60);
        $user->api_token = hash('sha256', $plain);
        $user->save();

        return [$user, $plain];
    }

    public function test_presensi_endpoint_exposes_gps_setting_and_blocks_checkin_when_disabled(): void
    {
        [, $token] = $this->actingAsApiUser();

        Setting::updateOrCreate(['key' => 'attendance_mode_gps'], ['value' => '0']);
        Setting::updateOrCreate(['key' => 'attendance_mode_rfid'], ['value' => '1']);
        Setting::clearCache();

        $indexRes = $this->withToken($token)->getJson('/api/presensi');
        $indexRes->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.attendance_modes.gps', false)
            ->assertJsonPath('data.attendance_modes.rfid', true);

        $checkInRes = $this->withToken($token)->postJson('/api/presensi/check-in', [
            'latitude' => -7.7956,
            'longitude' => 110.3695,
            'photo' => 'data:image/jpeg;base64,ZmFrZQ==',
        ]);

        $checkInRes->assertStatus(422)
            ->assertJsonPath('success', false);
    }
}
