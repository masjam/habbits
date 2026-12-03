<?php

namespace Tests\Feature\Api;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsApiUser(string $roleName): array
    {
        Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
        $user = User::factory()->create();
        $user->assignRole($roleName);
        $plain = Str::random(60);
        $user->api_token = hash('sha256', $plain);
        $user->save();

        return [$user, $plain];
    }

    public function test_employee_dashboard_returns_role_and_personal_payload(): void
    {
        [, $token] = $this->actingAsApiUser('user');

        $res = $this->withToken($token)->getJson('/api/dashboard');

        $res->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.roleKey', 'user')
            ->assertJsonStructure([
                'data' => [
                    'skorHariIni',
                    'skorMaksimalHariIni',
                    'skorBulanIni',
                    'skorMaksimalBulanIni',
                    'targetBulanan',
                    'targetSkorMinimal',
                    'isSedangHaid',
                    'dailyChartData',
                    'missedDates',
                    'roleKey',
                    'dashboard' => ['roleKey', 'personal', 'announcement'],
                    'deferred',
                    'user' => ['id', 'name', 'email', 'gender', 'current_streak', 'roles'],
                ],
            ]);
    }

    public function test_admin_dashboard_resolves_admin_role_payload(): void
    {
        [, $token] = $this->actingAsApiUser('admin');

        $res = $this->withToken($token)->getJson('/api/dashboard');

        $res->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.roleKey', 'admin')
            ->assertJsonStructure([
                'data' => [
                    'roleKey',
                    'dashboard' => ['roleKey', 'admin'],
                ],
            ]);
    }
}
