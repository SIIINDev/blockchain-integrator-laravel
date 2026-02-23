<?php

namespace App\Models;

use App\Enums\GateAssetType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Gate extends Model
{
    protected $fillable = [
        'name',
        'rpc_url',
        'chain_id',
        'confirmations_required',
        'parent_gate_id',
        'asset_type',
        'token_contract',
        'token_decimals',
        'wallet_gate_name',
    ];

    protected $casts = [
        'asset_type' => GateAssetType::class,
        'chain_id' => 'integer',
        'confirmations_required' => 'integer',
        'token_decimals' => 'integer',
    ];

    public function parent(): BelongsTo
    {
        return $this->belongsTo(Gate::class, 'parent_gate_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(Gate::class, 'parent_gate_id');
    }

    public function addresses(): HasMany
    {
        return $this->hasMany(Address::class, 'gate_id');
    }

    public function deposits(): HasMany
    {
        return $this->hasMany(Deposit::class, 'asset_gate_id');
    }

    public function withdrawals(): HasMany
    {
        return $this->hasMany(Withdrawal::class, 'asset_gate_id');
    }

    public function indexerState(): HasOne
    {
        return $this->hasOne(IndexerState::class, 'base_gate_id');
    }

    /**
     * Get the BASE gate (self if NATIVE, parent if ERC20).
     */
    public function getBaseGate(): self
    {
        return $this->parent ?? $this;
    }
}
