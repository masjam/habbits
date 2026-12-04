<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CoopTransaction extends Model
{
    use HasFactory, HasUuid;

    protected $fillable = [
        'uuid',
        'transaction_code',
        'cashier_id',
        'user_id',
        'member_id',
        'voucher_id',
        'discount_id',
        'payment_method',
        'total_amount',
        'discount_amount',
        'discount_name',
        'voucher_amount',
        'rfid_paid_amount',
        'cash_paid_amount',
        'change_amount',
        'bon_amount',
        'bon_paid_amount',
        'bon_status',
        'items',
        'notes',
        'voided_at',
        'voided_by',
        'void_reason',
    ];

    protected $casts = [
        'total_amount'     => 'float',
        'discount_amount'  => 'float',
        'voucher_amount'   => 'float',
        'rfid_paid_amount' => 'float',
        'cash_paid_amount' => 'float',
        'change_amount'    => 'float',
        'bon_amount'       => 'float',
        'bon_paid_amount'  => 'float',
        'items'            => 'array',
        'voided_at'        => 'datetime',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope('not_voided', function (Builder $builder) {
            $builder->whereNull('coop_transactions.voided_at');
        });
    }

    public static function withVoided(): Builder
    {
        return static::withoutGlobalScope('not_voided');
    }

    public function isVoided(): bool
    {
        return !is_null($this->voided_at);
    }

    public function voider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    public function cashier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cashier_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(CoopMember::class, 'member_id');
    }

    public function voucher(): BelongsTo
    {
        return $this->belongsTo(HabitVoucher::class, 'voucher_id');
    }

    public function bonPayments(): HasMany
    {
        return $this->hasMany(CoopBonPayment::class, 'transaction_id');
    }
}
