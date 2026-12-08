<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DischargeSlipLog extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'discharge_slip_id',
        'user_id',
        'action',
        'payload',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function slip(): BelongsTo
    {
        return $this->belongsTo(DischargeSlip::class, 'discharge_slip_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
