<?php

namespace Tests\Feature;

use App\Models\CoopBonPayment;
use App\Models\CoopProduct;
use App\Models\CoopTransaction;
use App\Models\HabitVoucher;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class KoperasiVoidFase2Test extends TestCase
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

        $this->pegawai = User::factory()->create(['coop_balance' => 100000]);
        $this->pegawai->assignRole('user');

        $this->product = CoopProduct::create([
            'name'       => 'Pulpen Gel',
            'barcode'    => '8992001001',
            'category'   => 'ATK',
            'price'      => 15000,
            'cost_price' => 10000,
            'stock'      => 10,
            'unit'       => 'Pcs',
            'is_active'  => true,
        ]);
    }

    public function test_void_does_not_hard_delete_and_excludes_from_reports(): void
    {
        $this->assertTrue(Schema::hasColumns('coop_transactions', ['voided_at', 'voided_by', 'void_reason']));

        $trx = CoopTransaction::create([
            'transaction_code' => 'WRG-TEST-VOID01',
            'cashier_id'       => $this->kasir->id,
            'user_id'          => $this->pegawai->id,
            'payment_method'   => 'cash',
            'total_amount'     => 30000,
            'cash_paid_amount' => 30000,
            'items'            => [['id' => $this->product->id, 'name' => 'Pulpen Gel', 'qty' => 2, 'price' => 15000, 'subtotal' => 30000]],
        ]);

        $this->actingAs($this->kasir)->post(route('koperasi.pos.cancel', $trx->id), [
            'void_reason' => 'Salah input qty',
        ])->assertRedirect();

        // Transaksi tetap ada di database dengan jejak void
        $this->assertDatabaseHas('coop_transactions', [
            'id'          => $trx->id,
            'voided_by'   => $this->kasir->id,
            'void_reason' => 'Salah input qty',
        ]);
        $this->assertNotNull(CoopTransaction::withVoided()->find($trx->id)?->voided_at);

        // Laporan & query default mengecualikan transaksi void
        $this->assertEquals(0, CoopTransaction::count());
    }

    public function test_void_bon_with_installments_preserves_payments_and_records_refund(): void
    {
        $trx = CoopTransaction::create([
            'transaction_code' => 'WRG-TEST-BON01',
            'cashier_id'       => $this->kasir->id,
            'user_id'          => $this->pegawai->id,
            'payment_method'   => 'bon',
            'total_amount'     => 30000,
            'bon_amount'       => 30000,
            'bon_paid_amount'  => 0,
            'bon_status'       => 'unpaid',
            'items'            => [['id' => $this->product->id, 'name' => 'Pulpen Gel', 'qty' => 2, 'price' => 15000, 'subtotal' => 30000]],
        ]);

        // Cicil 10.000 via saldo RFID
        $this->actingAs($this->kasir)->post(route('koperasi.bon.pay', $trx->id), [
            'amount'         => 10000,
            'payment_method' => 'rfid_card',
            'notes'          => 'Cicilan 1',
        ])->assertRedirect();

        $this->assertEquals(90000.0, (float) $this->pegawai->fresh()->coop_balance);

        // Void transaksi BON
        $this->actingAs($this->kasir)->post(route('koperasi.pos.cancel', $trx->id))
            ->assertRedirect();

        // Riwayat pembayaran tidak hilang (cascade) & pengembalian saldo RFID tercatat
        $this->assertEquals(100000.0, (float) $this->pegawai->fresh()->coop_balance);
        $this->assertGreaterThanOrEqual(2, CoopBonPayment::where('transaction_id', $trx->id)->count());
        $this->assertEquals(0.0, (float) CoopBonPayment::where('transaction_id', $trx->id)->sum('amount'));
    }

    public function test_partially_used_voucher_retains_full_nominal_after_void(): void
    {
        $voucher = HabitVoucher::create([
            'user_id'             => $this->pegawai->id,
            'voucher_code'        => 'SDAM-VCR-PART01',
            'period'              => '2026-11',
            'title'               => 'Voucher 50rb',
            'reward_title'        => 'Reward',
            'reward_value'        => 'Voucher Belanja Koperasi Rp 50.000',
            'discount_amount'     => 50000,
            'target_percentage'   => 80,
            'achieved_percentage' => 90,
            'status'              => 'active',
            'valid_until'         => Carbon::tomorrow()->format('Y-m-d'),
        ]);

        // Checkout barang Rp 15.000 pakai voucher 50.000
        $this->actingAs($this->kasir)->post(route('koperasi.pos.checkout'), [
            'items'          => [['id' => $this->product->id, 'qty' => 1]],
            'payment_method' => 'voucher',
            'customer_type'  => 'user',
            'customer_id'    => $this->pegawai->id,
            'voucher_code'   => $voucher->voucher_code,
        ])->assertRedirect(route('koperasi.pos'));

        $trx = CoopTransaction::first();
        $this->assertNotNull($trx);

        // Void transaksi tersebut
        $this->actingAs($this->kasir)->post(route('koperasi.pos.cancel', $trx->id))
            ->assertRedirect();

        $voucher->refresh();
        $this->assertEquals('active', $voucher->status);
        $this->assertEquals(50000.0, $voucher->getRewardNumericValue());
    }

    public function test_cancel_does_not_fallback_to_habit_voucher_id(): void
    {
        // Buat voucher dengan ID tertentu, tanpa CoopTransaction ber-ID sama
        $voucher = HabitVoucher::create([
            'user_id'             => $this->pegawai->id,
            'voucher_code'        => 'SDAM-VCR-NOFB01',
            'period'              => '2026-11',
            'title'               => 'Voucher Claimed',
            'reward_title'        => 'Reward',
            'reward_value'        => 'Rp 50.000',
            'discount_amount'     => 50000,
            'target_percentage'   => 80,
            'achieved_percentage' => 90,
            'status'              => 'claimed',
            'claimed_at'          => now(),
            'valid_until'         => Carbon::tomorrow()->format('Y-m-d'),
        ]);

        $this->actingAs($this->kasir)->post(route('koperasi.pos.cancel', $voucher->id))
            ->assertSessionHas('error');

        $this->withToken($this->kasirToken)->postJson("/api/koperasi/pos/cancel/{$voucher->id}")
            ->assertStatus(404);

        $this->assertEquals('claimed', $voucher->fresh()->status);
    }

    public function test_direct_redeem_creates_coop_transaction_on_web_and_api(): void
    {
        $voucherWeb = HabitVoucher::create([
            'user_id'             => $this->pegawai->id,
            'voucher_code'        => 'SDAM-VCR-DIR01',
            'period'              => '2026-11',
            'title'               => 'Voucher Langsung Web',
            'reward_title'        => 'Reward',
            'reward_value'        => 'Voucher Belanja Rp 50.000',
            'discount_amount'     => 50000,
            'target_percentage'   => 80,
            'achieved_percentage' => 90,
            'status'              => 'active',
            'valid_until'         => Carbon::tomorrow()->format('Y-m-d'),
        ]);

        $this->actingAs($this->kasir)->post(route('koperasi.pos.redeem'), [
            'voucher_id'         => $voucherWeb->id,
            'transaction_amount' => 50000,
        ])->assertRedirect(route('koperasi.pos'));

        $this->assertDatabaseHas('coop_transactions', [
            'voucher_id'     => $voucherWeb->id,
            'voucher_amount' => 50000,
        ]);

        $voucherApi = HabitVoucher::create([
            'user_id'             => $this->pegawai->id,
            'voucher_code'        => 'SDAM-VCR-DIR02',
            'period'              => '2026-10',
            'title'               => 'Voucher Langsung API',
            'reward_title'        => 'Reward',
            'reward_value'        => 'Voucher Belanja Rp 50.000',
            'discount_amount'     => 50000,
            'target_percentage'   => 80,
            'achieved_percentage' => 90,
            'status'              => 'active',
            'valid_until'         => Carbon::tomorrow()->format('Y-m-d'),
        ]);

        $this->withToken($this->kasirToken)->postJson('/api/koperasi/pos/redeem', [
            'voucher_id'         => $voucherApi->id,
            'transaction_amount' => 50000,
        ])->assertStatus(200);

        $this->assertDatabaseHas('coop_transactions', [
            'voucher_id'     => $voucherApi->id,
            'voucher_amount' => 50000,
        ]);
    }
}
