<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CoopCashierClosing extends Model
{
    use HasFactory;

    protected $fillable = [
        'closing_date',
        'opening_balance',
        'expected_cash',
        'actual_cash',
        'difference',
        'notes',
        'closed_by',
        'closed_at',
    ];

    protected $casts = [
        'closing_date'    => 'date',
        'opening_balance' => 'float',
        'expected_cash'   => 'float',
        'actual_cash'     => 'float',
        'difference'      => 'float',
        'closed_at'       => 'datetime',
    ];

    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }
}
