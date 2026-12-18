<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SystemAnnouncement extends Model
{
    public const TONES = ['info', 'warning', 'alert'];

    protected $fillable = [
        'title',
        'message',
        'tone',
        'is_active',
        'updated_by',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'expires_at' => 'datetime',
        ];
    }
}
