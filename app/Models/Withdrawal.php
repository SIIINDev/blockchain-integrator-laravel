<?php

namespace App\Models;

use App\Enums\WithdrawalStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Withdrawal extends Model
{
    protected $fillable = [
        'asset_gate_id',
        'to_address',
        'amount',
        'amount_base_units',
        'status',
        'tx_hash',
        'signed_tx',
        'block_number',     // C4
        'block_hash',       // C4
        'error_message',    // C3
    ];

    protected $casts = [
        'status' => WithdrawalStatus::class,
        'block_number' => 'integer',
    ];

    // L12: Hide sensitive/internal fields from serialization
    protected $hidden = [
        'signed_tx',
        'error_message',
    ];

    public function assetGate(): BelongsTo
    {
        return $this->belongsTo(Gate::class, 'asset_gate_id');
    }
}
