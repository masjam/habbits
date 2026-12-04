<?php

namespace Tests\Feature;

use App\Models\CoopMember;
use App\Models\CoopProduct;
use App\Models\HabitVoucher;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class KoperasiSecurityFase1Test extends TestCase
{
    use RefreshDatabase;

    private User $kasir;
    private string $kasirToken;
    private User $pegawaiA;
    private string $pegawaiAToken;
    private User $pegawaiB;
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

        $this->pegawaiA = User::factory()->create(['coop_balance' => 100000]);
        $this->pegawaiA->assignRole('user');
        $this->pegawaiAToken = Str::random(60);
        $this->pegawaiA->api_token = hash('sha256', $this->pegawaiAToken);
        $this->pegawaiA->save();

        $this->pegawaiB = User::factory()->create(['coop_balance' => 100000]);
        $this->pegawaiB->assignRole('user');

        $this->product = CoopProduct::create([
            'name'       => 'Buku Tulis Koperasi',
            'barcode'    => '8991001001',
            'category'   => 'ATK',
            'price'      => 15000,
            'cost_price' => 10000,
            'stock'      => 5,
            'unit'       => 'Pcs',
            'is_active'  => true,
        ]);
    }

    public function test_checkout_rejects_manual_item_without_id_on_web_and_api(): void
    {
        $payload = [
            'items' => [
                ['id' => null, 'name' => 'Barang Manual', 'price' => 1000, 'qty' => 1, 'subtotal' => 1000],
            ],
            'payment_method' => 'cash',
            'cash_paid'      => 1000,
        ];

        $this->actingAs($this->kasir)->post(route('koperasi.pos.checkout'), $payload)
            ->assertSessionHasErrors('items.0.id');

        $this->withToken($this->kasirToken)->postJson('/api/koperasi/pos/checkout', $payload)
            ->assertStatus(422);
    }

    public function test_checkout_uses_database_price_name_and_subtotal_ignoring_tampered_request(): void
    {
        $payload = [
            'items' => [
                ['id' => $this->product->id, 'name' => 'Nama Palsu', 'price' => 1, 'qty' => 2, 'subtotal' => 2],
            ],
            'payment_method' => 'cash',
            'cash_paid'      => 30000,
        ];

        $this->actingAs($this->kasir)->post(route('koperasi.pos.checkout'), $payload)
            ->assertRedirect(route('koperasi.pos'));

        $this->assertDatabaseHas('coop_transactions', [
            'total_amount' => 30000,
        ]);
        $this->assertDatabaseHas('coop_products', [
            'id'    => $this->product->id,
            'stock' => 3,
        ]);

        // API must behave identically
        $this->withToken($this->kasirToken)->postJson('/api/koperasi/pos/checkout', $payload)
            ->assertStatus(201)
            ->assertJsonPath('data.total_gross', 30000);
    }

    public function test_checkout_rejects_insufficient_stock_on_web_and_api(): void
    {
        $payload = [
            'items' => [
                ['id' => $this->product->id, 'name' => $this->product->name, 'price' => 15000, 'qty' => 10, 'subtotal' => 150000],
            ],
            'payment_method' => 'cash',
            'cash_paid'      => 150000,
        ];

        $this->actingAs($this->kasir)->post(route('koperasi.pos.checkout'), $payload)
            ->assertSessionHas('error');

        $this->assertDatabaseCount('coop_transactions', 0);

        $this->withToken($this->kasirToken)->postJson('/api/koperasi/pos/checkout', $payload)
            ->assertStatus(422)
            ->assertJsonPath('success', false);
    }

    public function test_checkout_rejects_expired_voucher_with_error_on_web_and_api(): void
    {
        $expiredVoucher = HabitVoucher::create([
            'user_id'             => $this->pegawaiA->id,
            'voucher_code'        => 'SDAM-VCR-EXP01',
            'period'              => '2026-10',
            'title'               => 'Voucher Kedaluwarsa',
            'reward_title'        => 'Reward',
            'reward_value'        => 'Rp 50.000',
            'discount_amount'     => 50000,
            'target_percentage'   => 80,
            'achieved_percentage' => 90,
            'status'              => 'active',
            'valid_until'         => Carbon::yesterday()->format('Y-m-d'),
        ]);

        $payload = [
            'items' => [
                ['id' => $this->product->id, 'name' => $this->product->name, 'price' => 15000, 'qty' => 1, 'subtotal' => 15000],
            ],
            'payment_method' => 'cash',
            'customer_type'  => 'user',
            'customer_id'    => $this->pegawaiA->id,
            'voucher_code'   => $expiredVoucher->voucher_code,
            'cash_paid'      => 15000,
        ];

        $this->actingAs($this->kasir)->post(route('koperasi.pos.checkout'), $payload)
            ->assertSessionHas('error');

        $this->assertDatabaseCount('coop_transactions', 0);

        $this->withToken($this->kasirToken)->postJson('/api/koperasi/pos/checkout', $payload)
            ->assertStatus(422)
            ->assertJsonPath('success', false);
    }

    public function test_checkout_rejects_voucher_owned_by_another_customer_on_web_and_api(): void
    {
        $voucherA = HabitVoucher::create([
            'user_id'             => $this->pegawaiA->id,
            'voucher_code'        => 'SDAM-VCR-OWN01',
            'period'              => '2026-11',
            'title'               => 'Voucher Pegawai A',
            'reward_title'        => 'Reward',
            'reward_value'        => 'Rp 50.000',
            'discount_amount'     => 50000,
            'target_percentage'   => 80,
            'achieved_percentage' => 90,
            'status'              => 'active',
            'valid_until'         => Carbon::tomorrow()->format('Y-m-d'),
        ]);

        $payload = [
            'items' => [
                ['id' => $this->product->id, 'name' => $this->product->name, 'price' => 15000, 'qty' => 1, 'subtotal' => 15000],
            ],
            'payment_method' => 'cash',
            'customer_type'  => 'user',
            'customer_id'    => $this->pegawaiB->id,
            'voucher_code'   => $voucherA->voucher_code,
            'cash_paid'      => 15000,
        ];

        $this->actingAs($this->kasir)->post(route('koperasi.pos.checkout'), $payload)
            ->assertSessionHas('error');

        $this->assertDatabaseCount('coop_transactions', 0);

        $this->withToken($this->kasirToken)->postJson('/api/koperasi/pos/checkout', $payload)
            ->assertStatus(422)
            ->assertJsonPath('success', false);
    }

    public function test_deduct_coop_balance_throws_when_insufficient_for_user_and_member(): void
    {
        $user = User::factory()->create(['coop_balance' => 10000]);
        $member = CoopMember::create([
            'member_code'  => 'MBR-TEST-1',
            'name'         => 'Member Test',
            'type'         => 'umum',
            'coop_balance' => 10000,
            'is_active'    => true,
        ]);

        try {
            $user->deductCoopBalance(25000, 'pos_purchase', 'REF-1', 'Test');
            $this->fail('Expected exception when User balance is insufficient.');
        } catch (\RuntimeException $e) {
            $this->assertEquals(10000.0, (float) $user->fresh()->coop_balance);
        }

        try {
            $member->deductCoopBalance(25000, 'pos_purchase', 'REF-2', 'Test');
            $this->fail('Expected exception when CoopMember balance is insufficient.');
        } catch (\RuntimeException $e) {
            $this->assertEquals(10000.0, (float) $member->fresh()->coop_balance);
        }
    }

    public function test_employee_cannot_claim_own_voucher_on_web_and_api(): void
    {
        $voucher = HabitVoucher::create([
            'user_id'             => $this->pegawaiA->id,
            'voucher_code'        => 'SDAM-VCR-CLM01',
            'period'              => '2026-11',
            'title'               => 'Voucher Pegawai A',
            'reward_title'        => 'Reward',
            'reward_value'        => 'Rp 50.000',
            'discount_amount'     => 50000,
            'target_percentage'   => 80,
            'achieved_percentage' => 90,
            'status'              => 'active',
            'valid_until'         => Carbon::tomorrow()->format('Y-m-d'),
        ]);

        $this->actingAs($this->pegawaiA)->post(route('habit.vouchers.claim', $voucher->id))
            ->assertStatus(403);

        $this->withToken($this->pegawaiAToken)->postJson("/api/habit/vouchers/{$voucher->id}/claim")
            ->assertStatus(403);

        $this->assertEquals('active', $voucher->fresh()->status);
    }
}
