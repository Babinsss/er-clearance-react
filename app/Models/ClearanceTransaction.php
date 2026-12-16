<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ClearanceTransaction extends Model
{
    use HasFactory;

    protected $fillable = [
        'enccode',
        'hospital_number',
        'patient_name',
        'room_ward',
        'arrival_datetime',
        'disposition',
        'diagnosis',
        'overall_status',
        'cleared_at',
        'reroute_count',
        'reroute_reason',
        'rerouted_by',
        'rerouted_at',
        'is_oecb',
        'is_for_procedure',
        'procedure_type',
        'has_oxygen',
        'oxygen_remarks',
        'requires_or',
        'requires_nicu',
        'requires_hdu',
        'encoded_by',
        'billing_received_at',
        'billing_received_by',
    ];

    protected $casts = [
        'cleared_at' => 'datetime',
        'billing_received_at' => 'datetime',
        'reroute_count' => 'integer',
        'rerouted_at' => 'datetime',
        'is_oecb' => 'boolean',
        'is_for_procedure' => 'boolean',
        'has_oxygen' => 'boolean',
        'requires_or' => 'boolean',
        'requires_nicu' => 'boolean',
        'requires_hdu' => 'boolean',
    ];
}