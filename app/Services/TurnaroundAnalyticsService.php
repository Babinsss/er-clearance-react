<?php

namespace App\Services;

use App\Http\Controllers\BillingController;
use App\Models\ClearanceLog;

class TurnaroundAnalyticsService
{
    public function aggregateCostCenters(
        int $days,
        array $costCenters,
        DepartmentOperatingHours $operatingHours,
        bool $includeDetails = false,
        bool $excludeCancelled = false
    ): array {
        $startDate = now()->subDays($days);
        $logs = ClearanceLog::where('created_at', '>=', $startDate)
            ->with(['transaction', 'user:id,name'])
            ->orderBy('created_at', 'desc')
            ->get();

        $rawStats = [];
        foreach ($costCenters as $cc) {
            $rawStats[$cc] = [
                'name' => $cc,
                'total_cleared' => 0,
                'measured_cleared' => 0,
                'off_hours_cleared_count' => 0,
                'total_seconds' => 0,
                'min_seconds' => null,
                'max_seconds' => 0,
                'today_cleared' => 0,
                'today_measured_cleared' => 0,
                'today_seconds' => 0,
                'recent_logs' => [],
            ];
        }

        $todayStart = now('Asia/Manila')->startOfDay();

        foreach ($logs as $log) {
            if (!$log->transaction) {
                continue;
            }
            if ($excludeCancelled && $log->transaction->overall_status === 'Cancelled') {
                continue;
            }

            $canonical = BillingController::resolveCanonicalCostCenter((string) $log->department);
            if (!$canonical || !isset($rawStats[$canonical])) {
                continue;
            }

            $metrics = $operatingHours->calculateMetrics($canonical, $log->transaction->created_at, $log->created_at);
            $sec = $metrics['effective_seconds'];
            $wallSec = $metrics['wall_seconds'];
            $isOffHoursZero = $metrics['off_hours_cleared'] && $sec === 0;

            $rawStats[$canonical]['total_cleared']++;
            if ($isOffHoursZero) {
                $rawStats[$canonical]['off_hours_cleared_count']++;
            } else {
                $rawStats[$canonical]['measured_cleared']++;
                $rawStats[$canonical]['total_seconds'] += $sec;

                if ($rawStats[$canonical]['min_seconds'] === null || $sec < $rawStats[$canonical]['min_seconds']) {
                    $rawStats[$canonical]['min_seconds'] = $sec;
                }
                if ($sec > $rawStats[$canonical]['max_seconds']) {
                    $rawStats[$canonical]['max_seconds'] = $sec;
                }
            }

            if ($includeDetails) {
                if ($log->created_at >= $todayStart) {
                    $rawStats[$canonical]['today_cleared']++;
                    if (!$isOffHoursZero) {
                        $rawStats[$canonical]['today_measured_cleared']++;
                        $rawStats[$canonical]['today_seconds'] += $sec;
                    }
                }

                if (count($rawStats[$canonical]['recent_logs']) < 8) {
                    $rawStats[$canonical]['recent_logs'][] = [
                        'patient_name' => $log->transaction->patient_name,
                        'hospital_number' => $log->transaction->hospital_number,
                        'enccode' => $log->transaction->enccode,
                        'room_ward' => $log->transaction->room_ward,
                        'cleared_at' => $log->created_at->toIso8601String(),
                        'cleared_by' => $log->user->name ?? 'Staff',
                        'remarks' => $log->remarks,
                        'duration_formatted' => BillingController::formatDuration($sec),
                        'duration_minutes' => (int) round($sec / 60),
                        'wall_duration_formatted' => BillingController::formatDuration($wallSec),
                        'off_hours_cleared' => $metrics['off_hours_cleared'],
                    ];
                }
            }
        }

        return $rawStats;
    }

    public function computeAdminAverages(int $days = 30): array
    {
        $operatingHours = new DepartmentOperatingHours();
        $logs = ClearanceLog::where('created_at', '>=', now()->subDays($days))
            ->with('transaction')
            ->get();

        $departmentStats = [];

        foreach ($logs as $log) {
            if (!$log->transaction || $log->transaction->overall_status === 'Cancelled') {
                continue;
            }

            $dept = BillingController::resolveCanonicalCostCenter((string) $log->department) ?? $log->department;
            $metrics = $operatingHours->calculateMetrics($dept, $log->transaction->created_at, $log->created_at);
            if ($metrics['off_hours_cleared'] && $metrics['effective_seconds'] === 0) {
                continue;
            }

            $minutes = (int) round($metrics['effective_seconds'] / 60);

            if (!isset($departmentStats[$dept])) {
                $departmentStats[$dept] = ['total_minutes' => 0, 'count' => 0];
            }

            $departmentStats[$dept]['total_minutes'] += $minutes;
            $departmentStats[$dept]['count']++;
        }

        $averages = [];
        foreach ($departmentStats as $dept => $data) {
            $averages[$dept] = round($data['total_minutes'] / $data['count']);
        }

        return $averages;
    }
}
