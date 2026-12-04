<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CoopMember extends Model
{
    use HasFactory, HasUuid;

    protected $fillable = [
        'uuid',
        'member_code',
        'name',
        'type',
        'phone',
        'rfid_uid',
        'coop_balance',
        'bon_limit',
        'notes',
        'is_active',
    ];

    protected $casts = [
        'coop_balance' => 'float',
        'bon_limit'    => 'float',
        'is_active'    => 'boolean',
    ];

    public function transactions(): HasMany
    {
        return $this->hasMany(CoopTransaction::class, 'member_id');
    }

    public function balanceLogs(): HasMany
    {
        return $this->hasMany(CoopBalanceLog::class, 'member_id');
    }

    public function getTypeLabelAttribute(): string
    {
        return match ($this->type) {
            'wali_murid' => 'Wali Murid',
            'siswa'      => 'Siswa',
            default      => 'Umum',
        };
    }

    /**
     * Tambah saldo kartu/deposit member dan catat mutasi secara atomik.
     */
    public function addCoopBalance(
        float $amount,
        string $type,
        ?string $referenceId = null,
        ?string $description = null,
        ?User $operator = null,
        ?string $paymentMethod = null
    ): CoopBalanceLog {
        $amount = abs($amount);

        return \Illuminate\Support\Facades\DB::transaction(function () use ($amount, $type, $referenceId, $description, $operator, $paymentMethod) {
            $locked = static::where('id', $this->id)->lockForUpdate()->firstOrFail();
            $before = (float) $locked->coop_balance;
            $after = $before + $amount;

            $locked->update(['coop_balance' => $after]);
            $this->coop_balance = $after;

            return CoopBalanceLog::create([
                'member_id'      => $locked->id,
                'type'           => $type,
                'payment_method' => $paymentMethod,
                'amount'         => $amount,
                'balance_before' => $before,
                'balance_after'  => $after,
                'reference_id'   => $referenceId,
                'description'    => $description,
                'operator_id'    => $operator?->id,
            ]);
        });
    }

    /**
     * Potong saldo kartu/deposit member dan catat mutasi secara atomik.
     */
    public function deductCoopBalance(
        float $amount,
        string $type,
        ?string $referenceId = null,
        ?string $description = null,
        ?User $operator = null
    ): CoopBalanceLog {
        $amount = abs($amount);

        return \Illuminate\Support\Facades\DB::transaction(function () use ($amount, $type, $referenceId, $description, $operator) {
            $locked = static::where('id', $this->id)->lockForUpdate()->firstOrFail();
            $before = (float) $locked->coop_balance;

            if ($before < $amount) {
                throw new \RuntimeException('Saldo deposit member tidak mencukupi.');
            }

            $after = $before - $amount;
            $locked->update(['coop_balance' => $after]);
            $this->coop_balance = $after;

            return CoopBalanceLog::create([
                'member_id'      => $locked->id,
                'type'           => $type,
                'amount'         => -$amount,
                'balance_before' => $before,
                'balance_after'  => $after,
                'reference_id'   => $referenceId,
                'description'    => $description,
                'operator_id'    => $operator?->id,
            ]);
        });
    }
}
