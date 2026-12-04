<?php

namespace Tests\Feature;

use App\Models\CoopBalanceLog;
use App\Models\Habit;
use App\Models\HabitLog;
use App\Models\HabitVoucher;
use App\Models\Setting;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class HabitVoucherTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'user', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'koperasi', 'guard_name' => 'web']);
    }

    public function test_user_can_view_habit_vouchers_page(): void
    {
        $user = User::factory()->create();
        $user->assignRole('user');

        $response = $this->actingAs($user)->get(route('habit.vouchers'));
        $response->assertStatus(200);
    }

    public function test_target_achievement_reads_admin_setting(): void
    {
        $user = User::factory()->create();
        $user->assignRole('user');

        // Admin set target ke 85%
        Setting::updateOrCreate(
            ['key' => 'monthly_target_score'],
            ['value' => '85']
        );

        $target = HabitVoucher::getEffectiveTargetForUser($user);
        $this->assertEquals(85.0, $target);

        // Ubah target admin ke 75%
        Setting::updateOrCreate(
            ['key' => 'monthly_target_score'],
            ['value' => '75']
        );

        $target = HabitVoucher::getEffectiveTargetForUser($user);
        $this->assertEquals(75.0, $target);
    }

    public function test_voucher_is_generated_by_admin(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        $user = User::factory()->create();
        $user->assignRole('user');

        Setting::updateOrCreate(
            ['key' => 'monthly_target_score'],
            ['value' => '80']
        );

        $habit = Habit::create([
            'nama_habit' => 'Sholat Berjamaah',
            'deskripsi' => 'Sholat berjamaah 5 waktu',
            'skor_maksimal' => 10,
            'is_active' => true,
            'is_pengganti_haid' => false,
        ]);

        $today = Carbon::today();
        $daysInMonth = $today->daysInMonth;
        $totalScoresToAchieve = (int) round(0.9 * 10 * $daysInMonth);
        
        // Simpan log habit agar user mencapai 90%
        HabitLog::create([
            'user_id' => $user->id,
            'habit_id' => $habit->id,
            'tanggal' => $today->format('Y-m-d'),
            'nilai_input' => 1,
            'skor_diperoleh' => $totalScoresToAchieve,
        ]);

        // User membuka halaman voucher: voucher belum terbit karena belum di-generate admin
        $this->actingAs($user)->get(route('habit.vouchers'));
        $this->assertDatabaseMissing('habit_vouchers', [
            'user_id' => $user->id,
            'period'  => $today->format('Y-m'),
        ]);

        // Admin generate voucher untuk user
        $response = $this->actingAs($admin)->post(route('admin.vouchers.generate'), [
            'period'  => $today->format('Y-m'),
            'user_id' => $user->id,
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('habit_vouchers', [
            'user_id'      => $user->id,
            'period'       => $today->format('Y-m'),
            'status'       => 'active',
            'generated_by' => $admin->id,
        ]);
    }

    public function test_admin_or_koperasi_can_redeem_voucher(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        $user = User::factory()->create();
        $user->assignRole('user');

        $voucher = HabitVoucher::create([
            'user_id' => $user->id,
            'voucher_code' => 'SDAM-VCR-202611-TEST01',
            'period' => '2026-11',
            'title' => 'Voucher Apresiasi Habit November 2026',
            'reward_title' => 'Reward Apresiasi Habit',
            'reward_value' => 'Voucher Belanja Koperasi Rp 50.000',
            'target_percentage' => 80.0,
            'achieved_percentage' => 88.5,
            'status' => 'active',
            'valid_until' => Carbon::today()->addDays(30)->format('Y-m-d'),
        ]);

        // Verifikasi penukaran di koperasi
        $response = $this->actingAs($admin)->post(route('admin.vouchers.redeem'), [
            'voucher_id' => $voucher->id,
            'notes'      => 'Ditukarkan di Koperasi Sekolah',
        ]);

        $response->assertRedirect();
        $voucher->refresh();
        $this->assertEquals('claimed', $voucher->status);
        $this->assertTrue($voucher->isRedeemed());
        $this->assertNotNull($voucher->claimed_at);
        $this->assertEquals($admin->id, $voucher->redeemed_by);

        // Batalkan penukaran (unredeem)
        $unredeemResponse = $this->actingAs($admin)->post(route('admin.vouchers.unredeem', $voucher->id));
        $unredeemResponse->assertRedirect();
        $voucher->refresh();
        $this->assertEquals('active', $voucher->status);
        $this->assertFalse($voucher->isRedeemed());
        $this->assertNull($voucher->claimed_at);
    }

    public function test_admin_can_cancel_unredeemed_issued_voucher(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        $user = User::factory()->create();
        $user->assignRole('user');

        $voucher = HabitVoucher::create([
            'user_id' => $user->id,
            'voucher_code' => 'SDAM-VCR-202611-CANCEL1',
            'period' => '2026-11',
            'title' => 'Voucher Apresiasi Habit November 2026',
            'reward_title' => 'Reward Apresiasi Habit',
            'reward_value' => 'Voucher Belanja Koperasi Rp 50.000',
            'target_percentage' => 80.0,
            'achieved_percentage' => 85.0,
            'status' => 'active',
            'valid_until' => Carbon::today()->addDays(30)->format('Y-m-d'),
        ]);

        $response = $this->actingAs($admin)->post(route('admin.vouchers.cancel', $voucher->id));
        $response->assertRedirect();
        $this->assertDatabaseMissing('habit_vouchers', ['id' => $voucher->id]);
    }

    public function test_employee_can_revert_rfid_transfer_while_balance_sufficient(): void
    {
        $user = User::factory()->create(['coop_balance' => 0]);
        $user->assignRole('user');

        $voucher = HabitVoucher::create([
            'user_id' => $user->id,
            'voucher_code' => 'SDAM-VCR-202611-RFID01',
            'period' => '2026-11',
            'title' => 'Voucher Apresiasi Habit November 2026',
            'reward_title' => 'Reward Apresiasi Habit',
            'reward_value' => 'Voucher Belanja Koperasi Rp 50.000',
            'discount_amount' => 50000,
            'target_percentage' => 80.0,
            'achieved_percentage' => 90.0,
            'status' => 'active',
            'valid_until' => Carbon::today()->addDays(30)->format('Y-m-d'),
        ]);

        // Transfer ke saldo kartu RFID
        $this->actingAs($user)->post(route('habit.vouchers.convert-to-rfid', $voucher->id))
            ->assertRedirect();

        $user->refresh();
        $voucher->refresh();
        $this->assertEquals(50000.0, (float) $user->coop_balance);
        $this->assertTrue($voucher->isRedeemed());
        $this->assertStringStartsWith('TOPUP-VCR-', (string) $voucher->transaction_code);

        // Batalkan transfer RFID
        $this->actingAs($user)->post(route('habit.vouchers.revert-rfid', $voucher->id))
            ->assertRedirect();

        $user->refresh();
        $voucher->refresh();
        $this->assertEquals(0.0, (float) $user->coop_balance);
        $this->assertEquals('active', $voucher->status);
        $this->assertFalse($voucher->isRedeemed());
        $this->assertNull($voucher->transaction_code);
    }

    public function test_habit_vouchers_page_exposes_period_iso_valid_until_and_is_rfid_converted_props(): void
    {
        $user = User::factory()->create();
        $user->assignRole('user');

        $currentPeriod = Carbon::today()->format('Y-m');
        $prevPeriod = Carbon::today()->subMonth()->format('Y-m');
        $currentValidUntil = Carbon::today()->addDays(20)->format('Y-m-d');
        $prevValidUntil = Carbon::today()->addDays(10)->format('Y-m-d');

        HabitVoucher::create([
            'user_id' => $user->id,
            'voucher_code' => 'SDAM-VCR-CUR-001',
            'period' => $currentPeriod,
            'title' => 'Voucher Habit Bulan Ini',
            'reward_title' => 'Reward Apresiasi Habit',
            'reward_value' => 'Voucher Belanja Koperasi Rp 50.000',
            'target_percentage' => 80.0,
            'achieved_percentage' => 92.0,
            'status' => 'active',
            'valid_until' => $currentValidUntil,
        ]);

        HabitVoucher::create([
            'user_id' => $user->id,
            'voucher_code' => 'SDAM-VCR-PREV-001',
            'period' => $prevPeriod,
            'title' => 'Voucher Habit Bulan Lalu',
            'reward_title' => 'Reward Apresiasi Habit',
            'reward_value' => 'Voucher Belanja Koperasi Rp 50.000',
            'target_percentage' => 80.0,
            'achieved_percentage' => 88.0,
            'status' => 'claimed',
            'claimed_at' => now(),
            'transaction_code' => 'TOPUP-VCR-SDAM-VCR-PREV-001',
            'valid_until' => $prevValidUntil,
        ]);

        $this->actingAs($user)
            ->get(route('habit.vouchers'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('HabitVouchers/Index')
                ->where('currentVoucher.period', $currentPeriod)
                ->where('currentVoucher.valid_until', $currentValidUntil)
                ->where('currentVoucher.is_rfid_converted', false)
                ->where('voucherHistory.0.valid_until', $currentValidUntil)
                ->where('voucherHistory.0.is_rfid_converted', false)
                ->where('voucherHistory.1.valid_until', $prevValidUntil)
                ->where('voucherHistory.1.is_rfid_converted', true)
            );

        $this->actingAs($user)
            ->get(route('habit.vouchers', ['period' => $prevPeriod]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('HabitVouchers/Index')
                ->where('currentVoucher.period', $prevPeriod)
                ->where('currentVoucher.valid_until', $prevValidUntil)
                ->where('currentVoucher.is_rfid_converted', true)
            );

        $koperasiUser = User::factory()->create();
        $koperasiUser->assignRole('user');

        HabitVoucher::create([
            'user_id' => $koperasiUser->id,
            'voucher_code' => 'SDAM-VCR-KOP-001',
            'period' => $currentPeriod,
            'title' => 'Voucher Habit Koperasi',
            'reward_title' => 'Reward Apresiasi Habit',
            'reward_value' => 'Voucher Belanja Koperasi Rp 50.000',
            'target_percentage' => 80.0,
            'achieved_percentage' => 90.0,
            'status' => 'claimed',
            'claimed_at' => now(),
            'transaction_code' => 'WRG-VCR-202612-0001',
            'valid_until' => $currentValidUntil,
        ]);

        $this->actingAs($koperasiUser)
            ->get(route('habit.vouchers'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('HabitVouchers/Index')
                ->where('currentVoucher.period', $currentPeriod)
                ->where('currentVoucher.valid_until', $currentValidUntil)
                ->where('currentVoucher.is_redeemed', true)
                ->where('currentVoucher.is_rfid_converted', false)
            );
    }

    public function test_convert_voucher_to_balance_is_idempotent_on_double_call(): void
    {
        $user = User::factory()->create(['coop_balance' => 0]);
        $user->assignRole('user');

        $voucher = HabitVoucher::create([
            'user_id' => $user->id,
            'voucher_code' => 'SDAM-VCR-IDEM-01',
            'period' => Carbon::today()->format('Y-m'),
            'title' => 'Voucher Habit Idempotent',
            'reward_title' => 'Reward Apresiasi Habit',
            'reward_value' => 'Voucher Belanja Koperasi Rp 50.000',
            'discount_amount' => 50000,
            'target_percentage' => 80.0,
            'achieved_percentage' => 90.0,
            'status' => 'active',
            'valid_until' => Carbon::today()->addDays(30)->format('Y-m-d'),
        ]);

        $firstCall = $user->convertVoucherToBalance($voucher, $user);
        $secondCall = $user->convertVoucherToBalance($voucher, $user);

        $this->assertTrue($firstCall);
        $this->assertFalse($secondCall);
        $this->assertSame(50000.0, (float) $user->fresh()->coop_balance);
        $this->assertSame('claimed', $voucher->fresh()->status);
        $this->assertStringStartsWith('TOPUP-VCR-', (string) $voucher->fresh()->transaction_code);
        $this->assertSame(
            1,
            CoopBalanceLog::where('user_id', $user->id)->where('type', 'voucher_conversion')->count()
        );
    }

    public function test_double_http_post_convert_to_rfid_credits_balance_only_once(): void
    {
        $user = User::factory()->create(['coop_balance' => 0]);
        $user->assignRole('user');

        $voucher = HabitVoucher::create([
            'user_id' => $user->id,
            'voucher_code' => 'SDAM-VCR-DBLPOST-01',
            'period' => Carbon::today()->format('Y-m'),
            'title' => 'Voucher Habit Double POST',
            'reward_title' => 'Reward Apresiasi Habit',
            'reward_value' => 'Voucher Belanja Koperasi Rp 50.000',
            'discount_amount' => 50000,
            'target_percentage' => 80.0,
            'achieved_percentage' => 90.0,
            'status' => 'active',
            'valid_until' => Carbon::today()->addDays(30)->format('Y-m-d'),
        ]);

        $this->actingAs($user)
            ->post(route('habit.vouchers.convert-to-rfid', $voucher->id))
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->actingAs($user)
            ->post(route('habit.vouchers.convert-to-rfid', $voucher->id))
            ->assertRedirect()
            ->assertSessionHas('warning');

        $this->assertSame(50000.0, (float) $user->fresh()->coop_balance);
        $this->assertSame(
            1,
            CoopBalanceLog::where('user_id', $user->id)->where('type', 'voucher_conversion')->count()
        );
    }

    public function test_cross_endpoint_convert_voucher_after_employee_conversion_returns_400_and_does_not_double_credit(): void
    {
        $user = User::factory()->create(['coop_balance' => 0]);
        $user->assignRole('user');

        $cashier = User::factory()->create();
        $cashier->assignRole('koperasi');

        $voucher = HabitVoucher::create([
            'user_id' => $user->id,
            'voucher_code' => 'SDAM-VCR-RACE-01',
            'period' => Carbon::today()->format('Y-m'),
            'title' => 'Voucher Habit Race Check',
            'reward_title' => 'Reward Apresiasi Habit',
            'reward_value' => 'Voucher Belanja Koperasi Rp 50.000',
            'discount_amount' => 50000,
            'target_percentage' => 80.0,
            'achieved_percentage' => 90.0,
            'status' => 'active',
            'valid_until' => Carbon::today()->addDays(30)->format('Y-m-d'),
        ]);

        $this->actingAs($user)
            ->post(route('habit.vouchers.convert-to-rfid', $voucher->id))
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->actingAs($cashier)
            ->postJson(route('koperasi.pos.convert-voucher'), [
                'voucher_code' => $voucher->voucher_code,
            ])
            ->assertStatus(400)
            ->assertJson(['success' => false]);

        $this->assertSame(50000.0, (float) $user->fresh()->coop_balance);
        $this->assertSame(
            1,
            CoopBalanceLog::where('user_id', $user->id)->where('type', 'voucher_conversion')->count()
        );
    }

    public function test_convert_voucher_to_balance_runs_inside_transaction_and_rolls_back_on_failure(): void
    {
        $user = User::factory()->create(['coop_balance' => 0]);
        $user->assignRole('user');

        $voucher = HabitVoucher::create([
            'user_id' => $user->id,
            'voucher_code' => 'SDAM-VCR-ROLLBACK-01',
            'period' => Carbon::today()->format('Y-m'),
            'title' => 'Voucher Habit Rollback',
            'reward_title' => 'Reward Apresiasi Habit',
            'reward_value' => 'Voucher Belanja Koperasi Rp 50.000',
            'discount_amount' => 50000,
            'target_percentage' => 80.0,
            'achieved_percentage' => 90.0,
            'status' => 'active',
            'valid_until' => Carbon::today()->addDays(30)->format('Y-m-d'),
        ]);

        $levelBefore = DB::transactionLevel();
        $observedTransactionLevel = 0;

        try {
            HabitVoucher::updating(function () use (&$observedTransactionLevel) {
                $observedTransactionLevel = DB::transactionLevel();
            });

            CoopBalanceLog::creating(function () {
                throw new \RuntimeException('Simulated balance log failure');
            });

            try {
                $user->convertVoucherToBalance($voucher, $user);
                $this->fail('Expected RuntimeException was not thrown.');
            } catch (\RuntimeException $e) {
                $this->assertSame('Simulated balance log failure', $e->getMessage());
            }
        } finally {
            CoopBalanceLog::flushEventListeners();
            HabitVoucher::flushEventListeners();
            HabitVoucher::bootHasUuid();
        }

        $this->assertGreaterThanOrEqual(1, $observedTransactionLevel);
        $this->assertGreaterThan($levelBefore, $observedTransactionLevel);

        $freshVoucher = $voucher->fresh();
        $this->assertSame('active', $freshVoucher->status);
        $this->assertNull($freshVoucher->claimed_at);
        $this->assertNull($freshVoucher->transaction_code);
        $this->assertSame(0.0, (float) $user->fresh()->coop_balance);
        $this->assertSame(0, CoopBalanceLog::where('user_id', $user->id)->count());
    }
}
