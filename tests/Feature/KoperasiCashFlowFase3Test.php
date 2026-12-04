<?php

namespace Tests\Feature;

use App\Models\CoopBalanceLog;
use App\Models\CoopMember;
use App\Models\CoopProduct;
use App\Models\CoopTransaction;
use App\Models\User;
use App\Services\Dashboard\DashboardContext;
use App\Services\Dashboard\KoperasiDashboardBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class KoperasiCashFlowFase3Test extends TestCase
{
    use RefreshDatabase;

    private User $kasir;
    private string $kasirToken;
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
        $this->kasirToken = Str::random(60);
        $this->kasir->api_token = hash('sha256', $this->kasirToken);
        $this->kasir->save();

        $this->pegawai = User::factory()->create(['coop_balance' => 0]);
        $this->pegawai->assignRole('user');

        $this->product = CoopProduct::create([
            'name'       => 'Air Mineral',
            'barcode'    => '8993001001',
            'category'   => 'Minuman',
            'price'      => 15000,
            'cost_price' => 10000,
            'stock'      => 20,
            'unit'       => 'Botol',
            'is_active'  => true,
        ]);
    }

    public function test_dashboard_and_pos_stats_subtract_change_and_separate_qris_from_cash(): void
    {
        // Penjualan tunai Rp 15.000, bayar Rp 50.000, kembalian Rp 35.000 -> kas laci bersih Rp 15.000
        CoopTransaction::create([
            'transaction_code' => 'WRG-F3-CASH1',
            'cashier_id'       => $this->kasir->id,
            'payment_method'   => 'cash',
            'total_amount'     => 15000,
            'cash_paid_amount' => 50000,
            'change_amount'    => 35000,
            'items'            => [['id' => $this->product->id, 'name' => 'Air Mineral', 'qty' => 1, 'price' => 15000, 'subtotal' => 15000]],
        ]);

        // Penjualan QRIS Rp 30.000 -> masuk bank, bukan kas laci
        CoopTransaction::create([
            'transaction_code' => 'WRG-F3-QRIS1',
            'cashier_id'       => $this->kasir->id,
            'payment_method'   => 'qris',
            'total_amount'     => 30000,
            'cash_paid_amount' => 30000,
            'change_amount'    => 0,
            'items'            => [['id' => $this->product->id, 'name' => 'Air Mineral', 'qty' => 2, 'price' => 15000, 'subtotal' => 30000]],
        ]);

        $dashboard = app(KoperasiDashboardBuilder::class)->build($this->kasir, new DashboardContext());
        $this->assertEquals(15000.0, $dashboard['koperasi']['payment_mix']['cash']);
        $this->assertEquals(30000.0, $dashboard['koperasi']['payment_mix']['qris']);

        $posResponse = $this->actingAs($this->kasir)->get(route('koperasi.pos'));
        $posResponse->assertInertia(fn ($page) => $page
            ->where('todayStats.cash_received', 15000)
            ->where('todayStats.qris_received', 30000)
        );
    }

    public function test_topup_supports_payment_method_and_unique_reference_id(): void
    {
        $this->assertTrue(Schema::hasColumn('coop_balance_logs', 'payment_method'));

        $this->actingAs($this->kasir)->post(route('koperasi.members.topup-user', $this->pegawai->id), [
            'amount'         => 50000,
            'payment_method' => 'transfer',
            'notes'          => 'Transfer bank',
        ])->assertRedirect();

        $this->actingAs($this->kasir)->post(route('koperasi.members.topup-user', $this->pegawai->id), [
            'amount'         => 25000,
            'payment_method' => 'cash',
            'notes'          => 'Tunai',
        ])->assertRedirect();

        $logs = CoopBalanceLog::where('type', 'topup')->get();
        $this->assertCount(2, $logs);
        $this->assertEquals(2, $logs->pluck('reference_id')->unique()->count());
        $this->assertEquals('transfer', $logs->firstWhere('amount', 50000)->payment_method);
        $this->assertEquals('cash', $logs->firstWhere('amount', 25000)->payment_method);
    }

    public function test_daily_cashflow_expenses_and_cashier_closing_work(): void
    {
        $this->assertTrue(Schema::hasTable('coop_expenses'));
        $this->assertTrue(Schema::hasTable('coop_cashier_closings'));

        // Penjualan tunai bersih 15.000
        CoopTransaction::create([
            'transaction_code' => 'WRG-F3-CF1',
            'cashier_id'       => $this->kasir->id,
            'payment_method'   => 'cash',
            'total_amount'     => 15000,
            'cash_paid_amount' => 20000,
            'change_amount'    => 5000,
            'items'            => [],
        ]);

        // Top up tunai 50.000
        $this->pegawai->addCoopBalance(50000, 'topup', 'TOPUP-TEST-1', 'Topup tunai', $this->kasir, 'cash');

        // Pengeluaran tunai 10.000
        $this->actingAs($this->kasir)->post(route('koperasi.reports.expenses.store'), [
            'expense_date'   => now()->format('Y-m-d'),
            'category'       => 'Operasional',
            'description'    => 'Beli plastik',
            'amount'         => 10000,
            'payment_method' => 'cash',
        ])->assertRedirect();

        // Tutup kasir: saldo awal 100.000 -> expected = 100.000 + 15.000 + 50.000 - 10.000 = 155.000
        $this->actingAs($this->kasir)->post(route('koperasi.reports.close-cashier'), [
            'closing_date'    => now()->format('Y-m-d'),
            'opening_balance' => 100000,
            'actual_cash'     => 150000,
            'notes'           => 'Selisih 5rb',
        ])->assertRedirect();

        $closing = \App\Models\CoopCashierClosing::whereDate('closing_date', now()->format('Y-m-d'))->first();
        $this->assertNotNull($closing);
        $this->assertEquals(100000.0, (float) $closing->opening_balance);
        $this->assertEquals(155000.0, (float) $closing->expected_cash);
        $this->assertEquals(150000.0, (float) $closing->actual_cash);
        $this->assertEquals(-5000.0, (float) $closing->difference);
    }

    public function test_reports_expose_cash_flow_deposit_debt_reconciliation_and_exports(): void
    {
        $cashFlowRes = $this->actingAs($this->kasir)->get(route('koperasi.reports', ['tab' => 'cash_flow']));
        $cashFlowRes->assertStatus(200);
        $cashFlowRes->assertInertia(fn ($page) => $page
            ->has('cashFlow')
            ->has('reconciliation')
        );

        $depositRes = $this->actingAs($this->kasir)->get(route('koperasi.reports', ['tab' => 'deposit_debt']));
        $depositRes->assertStatus(200);
        $depositRes->assertInertia(fn ($page) => $page
            ->has('depositDebt')
        );

        $this->actingAs($this->kasir)->get(route('koperasi.reports.export.cash-flow'))
            ->assertStatus(200);
        $this->actingAs($this->kasir)->get(route('koperasi.reports.export.deposit-debt'))
            ->assertStatus(200);
    }
}
