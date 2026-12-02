<?php

namespace Tests\Feature\Api;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MenuTest extends TestCase
{
    use RefreshDatabase;

    private function createUserWithRole(string $roleName): array
    {
        Role::firstOrCreate(['name' => $roleName]);
        $user = User::factory()->create();
        $user->assignRole($roleName);
        $token = Str::random(60);
        $user->api_token = hash('sha256', $token);
        $user->save();

        return [$user, $token];
    }

    public function test_menu_requires_authentication(): void
    {
        $this->getJson('/api/menu')->assertStatus(401);
    }

    public function test_regular_user_receives_user_menus_without_admin_or_koperasi(): void
    {
        [, $token] = $this->createUserWithRole('user');

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/menu');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure([
                'success',
                'message',
                'data' => ['roles', 'global_settings', 'kpi_nav', 'unread_count', 'direct_menus', 'menu_groups'],
            ]);

        $groupKeys = collect($response->json('data.menu_groups'))->pluck('key')->all();
        $this->assertContains('ibadah', $groupKeys);
        $this->assertContains('capaian-catatan', $groupKeys);
        $this->assertNotContains('koperasi', $groupKeys);
        $this->assertNotContains('pengaturan-sistem', $groupKeys);
    }

    public function test_koperasi_user_receives_koperasi_group(): void
    {
        [, $token] = $this->createUserWithRole('koperasi');

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/menu');

        $response->assertOk();
        $groupKeys = collect($response->json('data.menu_groups'))->pluck('key')->all();
        $this->assertContains('koperasi', $groupKeys);
        $this->assertNotContains('pengaturan-sistem', $groupKeys);
    }
}
