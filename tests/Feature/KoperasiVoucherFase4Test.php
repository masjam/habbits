<?php

namespace Tests\Feature;

use App\Models\CoopBalanceLog;
use App\Models\CoopProduct;
use App\Models\Habit;
use App\Models\HabitVoucher;
use App\Models\Setting;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class KoperasiVoucherFase4Test extends TestCase
{
    use RefreshDatabase;

    private User $kasir;
    private User $pegawai;
    private CoopProduct $product;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'superadmin']);
        Role::firstOrCreate(['name' => 'admin']);
        Role::firstOrCreate(['name' => 'koperasi']);
        Role::firstOrCreate(['name' => 'user']);

        $this->kasir = User::factory()->create();
        $this->kasir->assignRole('koperasi');

        $this->pegawai = User::factory()->create(['coop_balance' => 0]);
        $this->pegawai->assignRole('user');

        $this->product = CoopProduct::create([
            'name'       => 'Kopi Koperasi',
            'barcode'    => '8994001001',
            'category'   => 'Minuman',
            'price'      => 20000,
            'cost_price' => 15000,
            'stock'      => 10,
            'unit'       => 'Cup',
            'is_active'  => true,
        ]);
    }

    public function test_voucher_conversion_is_non_cash_deposit_and_spent_before_topup_cash(): void
    {
        $this->assertTrue(Schema::hasColumn('users', 'voucher_balance'));

        $voucher = HabitVoucher::create([
            'user_id'             => $this->pegawai->id,
            'voucher_code'        => 'SDAM-VCR-F4-001',
            'period'              => '2026-11',
            'title'               => 'Voucher 50rb',
            'reward_title'        => 'Reward',
            'reward_value'        => 'Rp 50.000',
            'nominal_amount'      => 50000,
            'discount_amount'     => 50000,
            'target_percentage'   => 80,
            'achieved_percentage' => 90,
            'status'              => 'active',
            'valid_until'         => Carbon::tomorrow()->format('Y-m-d'),
        ]);

        // 1. Konversi voucher Rp 50.000 -> dicatat non-tunai
        $this->actingAs($this->pegawai)->post(route('habit.vouchers.convert-to-rfid', $voucher->id))
            ->assertRedirect();

        $convLog = CoopBalanceLog::where('type', 'voucher_conversion')->first();
        $this->assertNotNull($convLog);
        $this->assertEquals('voucher_non_cash', $convLog->payment_method);

        // 2. Top up tunai Rp 50.000 (total coop_balance = 100.000, voucher_balance = 50.000)
        $this->actingAs($this->kasir)->post(route('koperasi.members.topup-user', $this->pegawai->id), [
            'amount'         => 50000,
            'payment_method' => 'cash',
        ])->assertRedirect();

        // 3. Belanja Rp 20.000 via RFID -> saldo voucher dipakai duluan (sisa voucher_balance = 30.000)
        $this->actingAs($this->kasir)->post(route('koperasi.pos.checkout'), [
            'items'          => [['id' => $this->product->id, 'qty' => 1]],
            'payment_method' => 'rfid_card',
            'customer_type'  => 'user',
            'customer_id'    => $this->pegawai->id,
        ])->assertRedirect(route('koperasi.pos'));

        // Total coop_balance masih 80.000 (> 50.000), tapi sisa saldo voucher tinggal 30.000 (< 50.000),
        // sehingga pembatalan konversi voucher HARUS DITOLAK!
        $this->actingAs($this->pegawai)->post(route('habit.vouchers.revert-rfid', $voucher->id))
            ->assertSessionHas('error');

        $this->assertEquals('claimed', $voucher->fresh()->status);
        $this->assertEquals(80000.0, (float) $this->pegawai->fresh()->coop_balance);
    }

    public function test_koperasi_vouchers_report_shows_per_period_breakdown_and_school_receivable(): void
    {
        HabitVoucher::create([
            'user_id'             => $this->pegawai->id,
            'voucher_code'        => 'SDAM-VCR-RPT-1',
            'period'              => '2026-11',
            'title'               => 'Voucher 1',
            'reward_title'        => 'Reward',
            'reward_value'        => 'Rp 50.000',
            'nominal_amount'      => 50000,
            'discount_amount'     => 50000,
            'used_amount'         => 50000,
            'transaction_code'    => 'TOPUP-VCR-SDAM-VCR-RPT-1',
            'status'              => 'claimed',
            'claimed_at'          => now(),
            'valid_until'         => Carbon::tomorrow()->format('Y-m-d'),
        ]);

        $res = $this->actingAs($this->kasir)->get(route('koperasi.vouchers'));
        $res->assertStatus(200);
        $res->assertInertia(fn ($page) => $page
            ->has('stats.converted')
            ->has('stats.spent')
            ->has('stats.school_receivable')
            ->has('periodSummary')
        );
    }

    public function test_habit_voucher_and_voucher_report_controller_use_same_target_calculation(): void
    {
        Setting::updateOrCreate(['key' => 'monthly_target_score'], ['value' => '85']);
        Setting::clearCache();

        Habit::create([
            'nama_habit'    => 'Sholat',
            'skor_maksimal' => 10,
            'is_active'     => true,
        ]);

        $targetModel = HabitVoucher::getEffectiveTargetForUser($this->pegawai);
        $this->assertEquals(85.0, $targetModel);

        $maxModel = HabitVoucher::getMaxPossibleScoreForMonth(Carbon::parse('2026-11-01'));
        $this->assertEquals(300, $maxModel);
    }

    public function test_unused_and_expired_voucher_remainders_are_billed_to_school_and_separated_as_donation(): void
    {
        $period = now()->format('Y-m');

        // Voucher A: nominal 50rb, dipakai belanja 30rb -> sisa 20rb masuk donasi
        HabitVoucher::create([
            'user_id'          => $this->pegawai->id,
            'voucher_code'     => 'SDAM-VCR-PARTIAL',
            'period'           => $period,
            'title'            => 'Voucher Partial',
            'reward_title'     => 'Reward',
            'reward_value'     => 'Rp 50.000',
            'nominal_amount'   => 50000,
            'discount_amount'  => 30000,
            'used_amount'      => 30000,
            'transaction_code' => 'POS-TEST-001',
            'status'           => 'claimed',
            'claimed_at'       => now(),
            'valid_until'      => Carbon::tomorrow()->format('Y-m-d'),
        ]);

        $pegawai2 = User::factory()->create();

        // Voucher B: nominal 40rb, kedaluwarsa penuh -> 40rb masuk donasi
        HabitVoucher::create([
            'user_id'         => $pegawai2->id,
            'voucher_code'    => 'SDAM-VCR-EXPIRED',
            'period'          => $period,
            'title'           => 'Voucher Expired',
            'reward_title'    => 'Reward',
            'reward_value'    => 'Rp 40.000',
            'nominal_amount'  => 40000,
            'discount_amount' => 40000,
            'used_amount'     => 0,
            'status'          => 'active',
            'valid_until'     => Carbon::yesterday()->format('Y-m-d'),
        ]);

        $cashFlow = app(\App\Services\Koperasi\CashFlowService::class);
        $report = $cashFlow->voucherReport($period);

        $this->assertEquals(30000.0, $report['stats']['spent_value']);
        $this->assertEquals(60000.0, $report['stats']['donation_value']);
        $this->assertEquals(90000.0, $report['stats']['school_receivable']);

        $pl = $cashFlow->profitLossData((int) now()->year, (string) now()->month);
        $this->assertEquals(0.0, $pl['totals']['net_sales']);
        $this->assertEquals(60000.0, $pl['totals']['donation_income']);
    }

    public function test_pos_customer_search_returns_matching_users_with_active_vouchers(): void
    {
        HabitVoucher::create([
            'user_id'         => $this->pegawai->id,
            'voucher_code'    => 'SDAM-VCR-SEARCH',
            'period'          => now()->format('Y-m'),
            'title'           => 'Voucher Search',
            'reward_title'    => 'Reward',
            'reward_value'    => 'Rp 25.000',
            'nominal_amount'  => 25000,
            'discount_amount' => 25000,
            'status'          => 'active',
            'valid_until'     => Carbon::tomorrow()->format('Y-m-d'),
        ]);

        $res = $this->actingAs($this->kasir)->getJson(route('koperasi.pos.customers', ['q' => $this->pegawai->name]));
        $res->assertStatus(200)
            ->assertJsonFragment([
                'customer_type' => 'user',
                'id'            => $this->pegawai->id,
                'name'          => $this->pegawai->name,
            ])
            ->assertJsonFragment([
                'code' => 'SDAM-VCR-SEARCH',
            ]);
    }
}
