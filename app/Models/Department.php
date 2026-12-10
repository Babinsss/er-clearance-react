<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Department extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'category',
        'ihomis_ward_codes',
        'is_24_7',
        'open_time',
        'close_time',
    ];

    protected $casts = [
        'ihomis_ward_codes' => 'array',
        'is_24_7' => 'boolean',
    ];
}