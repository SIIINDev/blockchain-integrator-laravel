<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class IndexerState extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'base_gate_id',
        'last_scanned_block',
        'last_block_hash',
        'updated_at',
    ];

    protected $casts = [
        'last_scanned_block' => 'integer',
        'updated_at' => 'datetime',
    ];

    public function baseGate(): BelongsTo
    {
        return $this->belongsTo(Gate::class, 'base_gate_id');
    }
}
