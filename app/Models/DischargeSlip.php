<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DischargeSlip extends Model
{
    public const STATUS_DRAFT = 'draft';
    public const STATUS_PENDING_WARD = 'pending_ward';
    public const STATUS_DISCHARGED = 'discharged';
    public const STATUS_CANCELLED = 'cancelled';

    public const FORM_DISCHARGE = 'F01';
    public const FORM_CADAVER = 'F02';
    public const FORM_TYPES = [self::FORM_DISCHARGE, self::FORM_CADAVER];

    public const DISPOSITIONS = [
        'IMPROVED',
        'HAMA',
        'TRANSFERRED',
        'DIED',
        'ABSCONDED',
    ];

    protected $fillable = [
        'slip_number',
        'form_type',
        'hospital_number',
        'enccode',
        'patient_name',
        'ward_room',
        'slip_date',
        'is_philhealth',
        'is_non_philhealth',
        'is_member_dependent',
        'is_indigent',
        'billing_user_id',
        'billing_staff_name',
        'billing_discharge_staff_name',
        'billing_discharge_date',
        'billing_discharge_time',
        'billing_cleared_at',
        'disposition',
        'nurse_user_id',
        'nurse_staff_name',
        'ward_discharge_date',
        'ward_discharge_time',
        'ward_released_at',
        'status',
        'ihomis_source',
        'remarks',
        'cancelled_reason',
        'cancelled_by',
        'cancelled_at',
    ];

    protected function casts(): array
    {
        return [
            'slip_date' => 'date:Y-m-d',
            'billing_discharge_date' => 'date:Y-m-d',
            'ward_discharge_date' => 'date:Y-m-d',
            'billing_cleared_at' => 'datetime',
            'ward_released_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'is_philhealth' => 'boolean',
            'is_non_philhealth' => 'boolean',
            'is_member_dependent' => 'boolean',
            'is_indigent' => 'boolean',
        ];
    }

    public function billingUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'billing_user_id');
    }

    public function nurseUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'nurse_user_id');
    }

    public function cancelledByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function logs(): HasMany
    {
        return $this->hasMany(DischargeSlipLog::class)->orderByDesc('id');
    }

    /**
     * Generate the next sequential slip number for the current year (e.g. BCS-2026-00001 or BCS-F02-2026-00001).
     */
    public static function nextSlipNumber(string $formType = self::FORM_DISCHARGE): string
    {
        $year = now('Asia/Manila')->format('Y');
        $prefix = $formType === self::FORM_CADAVER
            ? "BCS-F02-{$year}-"
            : "BCS-{$year}-";

        $latestQuery = self::query()
            ->where('slip_number', 'like', "{$prefix}%")
            ->orderByDesc('slip_number')
            ->lockForUpdate();

        $latest = $latestQuery->value('slip_number');

        $seq = 1;
        if (is_string($latest) && preg_match('/-(\d+)$/', $latest, $matches) === 1) {
            $seq = ((int) $matches[1]) + 1;
        }

        return sprintf('%s%05d', $prefix, $seq);
    }
}
