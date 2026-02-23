<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Address extends Model
{
    protected $fillable = [
        'gate_id',
        'account',
        'change',
        'address_index',
        'address',
    ];

    protected $casts = [
        'account' => 'integer',
        'change' => 'integer',
        'address_index' => 'integer',
    ];

    public function gate(): BelongsTo
    {
        return $this->belongsTo(Gate::class);
    }
}
