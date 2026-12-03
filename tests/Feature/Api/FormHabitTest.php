<?php

namespace Tests\Feature\Api;

use App\Models\Habit;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class FormHabitTest extends TestCase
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

    public function test_previous_month_form_is_blocked_from_day_six(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 5, 6));
        [, $token] = $this->actingAsApiUser();

        $res = $this->withToken($token)->getJson('/api/form-habit?date=2026-04-30');
        $res->assertStatus(422)->assertJsonPath('success', false);

        Carbon::setTestNow();
    }

    public function test_previous_month_form_is_allowed_before_day_six(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 5, 5));
        [, $token] = $this->actingAsApiUser();

        $res = $this->withToken($token)->getJson('/api/form-habit?date=2026-04-30');
        $res->assertOk()->assertJsonPath('success', true);

        Carbon::setTestNow();
    }

    public function test_hadist_and_buku_templates_save_correctly(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 5, 10));
        [$user, $token] = $this->actingAsApiUser();

        $hadist = Habit::create([
            'nama_habit' => 'Baca Hadits',
            'template' => 'hadist',
            'target_pencapaian' => 1,
            'skor_maksimal' => 5,
            'status_aktif' => true,
            'urutan' => 1,
        ]);

        $buku = Habit::create([
            'nama_habit' => 'Baca Buku',
            'template' => 'buku',
            'target_pencapaian' => 15,
            'skor_maksimal' => 5,
            'status_aktif' => true,
            'urutan' => 2,
        ]);

        $res = $this->withToken($token)->postJson('/api/form-habit', [
            'tanggal' => '2026-05-10',
            'logs' => [
                [
                    'habit_id' => $hadist->id,
                    'nilai_input' => 1,
                    'details' => ['keterangan' => 'Riyadhus Shalihin Bab 1'],
                ],
                [
                    'habit_id' => $buku->id,
                    'nilai_input' => 1,
                    'details' => ['judul' => 'Sirah Nabawiyah', 'durasi' => 20],
                ],
            ],
        ]);

        $res->assertOk()->assertJsonPath('success', true);
        $this->assertDatabaseHas('habit_logs', [
            'user_id' => $user->id,
            'habit_id' => $hadist->id,
            'skor_diperoleh' => 5,
        ]);
        $this->assertDatabaseHas('habit_logs', [
            'user_id' => $user->id,
            'habit_id' => $buku->id,
            'nilai_input' => 20,
            'skor_diperoleh' => 5,
        ]);

        Carbon::setTestNow();
    }
}
