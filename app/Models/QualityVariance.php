<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class QualityVariance extends Model
{
    use HasFactory;

    public const CATEGORIES = [
        'SLA Breach',
        'Pending Hold',
        'Documentation Gap',
        'Reroute / Late Flag',
        'Off-Hours Bottleneck',
        'Cancelled / Reactivated',
        'Override / Bypass',
        'Other',
    ];

    public const SEVERITIES = ['Low', 'Medium', 'High', 'Critical'];

    public const STATUSES = ['Open', 'Under Review', 'Resolved', 'Closed'];

    protected $fillable = [
        'reference_code',
        'enccode',
        'hospital_number',
        'patient_name',
        'room_ward',
        'department',
        'category',
        'severity',
        'status',
        'summary',
        'root_cause',
        'corrective_action',
        'assigned_to',
        'due_date',
        'resolution_notes',
        'created_by',
        'updated_by',
        'resolved_by',
        'resolved_at',
    ];

    protected function casts(): array
    {
        return [
            'due_date' => 'date:Y-m-d',
            'resolved_at' => 'datetime',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    public static function nextReferenceCode(): string
    {
        $year = now('Asia/Manila')->format('Y');
        $prefix = "QMO-VAR-{$year}-";

        $latest = self::query()
            ->where('reference_code', 'like', "{$prefix}%")
            ->orderByDesc('reference_code')
            ->value('reference_code');

        $seq = 1;
        if (is_string($latest) && preg_match('/-(\d+)$/', $latest, $matches) === 1) {
            $seq = ((int) $matches[1]) + 1;
        }

        return sprintf('%s%04d', $prefix, $seq);
    }
}
