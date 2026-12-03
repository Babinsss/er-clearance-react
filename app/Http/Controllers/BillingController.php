<?php

namespace App\Http\Controllers;

use App\Models\ClearanceLog;
use App\Models\ClearancePendingRemark;
use App\Models\ClearanceTransaction;
use App\Models\Department;
use App\Models\User;
use App\Services\DepartmentOperatingHours;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class BillingController extends Controller
{
    public static array $costCenters = [
        'Laboratory',
        'Radiology',
        'Pharmacy',
        'Cardio Pulmo',
        'CSR',
        'Credit and Collection',
        'HDU',
        'OR',
        'LR/DR',
        'NICU'
    ];

    /**
     * Determine required cost centers for a given originating ward and optional routing toggles.
     */
    public static function getRequiredDepartmentsForWard(?string $wardName, bool $requiresOr = false, bool $requiresNicu = false): array
    {
        $wardStr = strtolower(trim($wardName ?? ''));
        $isEr = $wardStr === 'emergency room' || $wardStr === 'er' || str_contains($wardStr, 'emergency');
        $isSurgOrtho = str_contains($wardStr, 'ortho') || str_contains($wardStr, 'surg');
        $isOB = str_contains($wardStr, 'ob');
        $isNicuWard = $wardStr === 'nicu' || str_contains($wardStr, 'neonatal');
        $isOutpatient = str_contains($wardStr, 'outpatient') || str_contains($wardStr, 'opd') || str_contains($wardStr, 'hemodialysis') || str_contains($wardStr, 'dialysis') || str_contains($wardStr, 'hdu');

        if ($isOutpatient) {
            return ['Pharmacy', 'Laboratory', 'Radiology', 'Cardio Pulmo', 'CSR', 'HDU'];
        }

        $required = ['Pharmacy', 'Laboratory', 'Radiology', 'Cardio Pulmo', 'CSR'];
        if (!$isEr) {
            $required[] = 'Credit and Collection';
        }
        if ($isSurgOrtho) {
            $required[] = 'OR';
        } elseif ($isOB) {
            $required[] = 'LR/DR';
        }

        // Additional optional clearances apply to admitted wards only (not ER or Outpatient)
        if (!$isEr) {
            if ($requiresOr && !in_array('OR', $required, true)) {
                $required[] = 'OR';
            }

            if ($requiresNicu && !$isNicuWard && !in_array('NICU', $required, true)) {
                $required[] = 'NICU';
            }
        }

        return $required;
    }

    /**
     * Check whether a logged/stored department string matches a canonical cost center name.
     */
    public static function departmentsMatch(string $requiredDept, string $candidateDept): bool
    {
        $reqUpper = strtoupper(trim($requiredDept));
        $candidate = strtoupper(trim($candidateDept));

        if ($candidate === $reqUpper) {
            return true;
        }
        if ($reqUpper === 'CREDIT AND COLLECTION' && (str_contains($candidate, 'CREDIT') || str_contains($candidate, 'COLLECT'))) {
            return true;
        }
        if ($reqUpper === 'OR' && ($candidate === 'OR/LR/DR' || $candidate === 'OPERATING ROOM')) {
            return true;
        }
        if ($reqUpper === 'LR/DR' && ($candidate === 'OR/LR/DR' || $candidate === 'LR / DR' || $candidate === 'LR' || $candidate === 'DR' || $candidate === 'DELIVERY ROOM')) {
            return true;
        }
        if ($reqUpper === 'HDU' && ($candidate === 'HDU' || $candidate === 'CKD' || $candidate === 'DIALYSIS' || $candidate === 'DIALYSIS UNIT' || $candidate === 'HEMODIALYSIS')) {
            return true;
        }
        if ($reqUpper === 'CARDIO PULMO' && (str_contains($candidate, 'CARDIO') || str_contains($candidate, 'ECG'))) {
            return true;
        }
        if ($reqUpper === 'NICU' && ($candidate === 'NICU' || $candidate === 'NICU WARD' || str_contains($candidate, 'NEONATAL'))) {
            return true;
        }

        return false;
    }

    /**
     * Match a canonical cost center name to a patient's clearance log.
     */
    public static function matchDepartmentLog(string $requiredDept, $patientLogs): ?ClearanceLog
    {
        foreach ($patientLogs as $log) {
            if (self::departmentsMatch($requiredDept, (string) $log->department)) {
                return $log;
            }
        }
        return null;
    }

    /**
     * Match a canonical cost center name to a patient's pending remark.
     */
    public static function matchDepartmentRemark(string $requiredDept, $patientRemarks): ?ClearancePendingRemark
    {
        foreach ($patientRemarks as $remark) {
            if (self::departmentsMatch($requiredDept, (string) $remark->department)) {
                return $remark;
            }
        }
        return null;
    }

    /**
     * Map any logged department alias back to canonical cost center name.
     */
    public static function resolveCanonicalCostCenter(string $deptName): ?string
    {
        foreach (self::$costCenters as $cc) {
            if (self::departmentsMatch($cc, $deptName)) {
                return $cc;
            }
        }
        return null;
    }

    /**
     * Format a duration in seconds into a human-friendly string.
     */
    public static function formatDuration(int $seconds): string
    {
        if ($seconds < 60) {
            return $seconds . 's';
        }
        $minutes = (int) round($seconds / 60);
        if ($minutes < 60) {
            return $minutes . 'm';
        }
        $hours = intdiv($minutes, 60);
        $remMinutes = $minutes % 60;
        return $hours . 'h' . ($remMinutes > 0 ? ' ' . $remMinutes . 'm' : '');
    }

    /**
     * Render the Billing Dashboard with live routing monitor, turnaround analytics,
     * cleared queue, and archives.
     */
    public function index(Request $request)
    {
        // 1. Recalculate status for any pending routing transactions
        $pendingTx = ClearanceTransaction::where('overall_status', 'Routing in Progress')->get();
        foreach ($pendingTx as $ptx) {
            ClearanceController::recalculateStatus($ptx->enccode);
        }

        // 2. Fetch all actively routed patients (or recently updated)
        $routedTransactions = ClearanceTransaction::where('overall_status', 'Routing in Progress')
            ->orderBy('created_at', 'desc')
            ->get();

        $routedEnccodes = $routedTransactions->pluck('enccode')->toArray();

        $routedLogs = ClearanceLog::whereIn('enccode', $routedEnccodes)
            ->with('user:id,name')
            ->orderBy('created_at', 'asc')
            ->get()
            ->groupBy('enccode');

        $routedRemarks = ClearancePendingRemark::whereIn('enccode', $routedEnccodes)
            ->with('user:id,name')
            ->orderBy('updated_at', 'desc')
            ->get()
            ->groupBy('enccode');

        $now = now();
        $operatingHours = new DepartmentOperatingHours();
        $deptSchedules = [];
        foreach (self::$costCenters as $cc) {
            $deptSchedules[$cc] = $operatingHours->getStatusAt($cc, $now);
        }

        $formattedRouted = $routedTransactions->map(function ($tx) use ($routedLogs, $routedRemarks, $now, $operatingHours, $deptSchedules) {
            $reqDepts = self::getRequiredDepartmentsForWard(
                $tx->room_ward,
                (bool) $tx->requires_or,
                (bool) $tx->requires_nicu
            );
            $pLogs = $routedLogs->get($tx->enccode, collect());
            $pRemarks = $routedRemarks->get($tx->enccode, collect());

            $stationDetails = [];
            $clearedCount = 0;

            foreach ($reqDepts as $deptName) {
                $matchedLog = self::matchDepartmentLog($deptName, $pLogs);
                $schedule = $deptSchedules[$deptName] ?? $operatingHours->getStatusAt($deptName, $now);

                if ($matchedLog) {
                    $clearedCount++;
                    $metrics = $operatingHours->calculateMetrics($deptName, $tx->created_at, $matchedLog->created_at);
                    $diffSec = $metrics['effective_seconds'];
                    $diffMin = max(0, (int) round($diffSec / 60));
                    $wallSec = $metrics['wall_seconds'];

                    $stationDetails[] = [
                        'department' => $deptName,
                        'status' => 'Cleared',
                        'cleared_at' => $matchedLog->created_at->toIso8601String(),
                        'cleared_by' => $matchedLog->user->name ?? 'Staff',
                        'duration_seconds' => $diffSec,
                        'duration_minutes' => $diffMin,
                        'duration_formatted' => self::formatDuration($diffSec),
                        'wall_duration_seconds' => $wallSec,
                        'wall_duration_formatted' => self::formatDuration($wallSec),
                        'off_hours_cleared' => $metrics['off_hours_cleared'],
                        'is_24_7' => $schedule['is_24_7'],
                        'is_department_open' => $schedule['is_open_now'],
                        'hours_label' => $schedule['hours_label'],
                        'next_open_label' => $schedule['next_open_label'],
                        'waiting_seconds' => null,
                        'waiting_minutes' => null,
                        'waiting_formatted' => null,
                        'wall_waiting_seconds' => null,
                        'wall_waiting_formatted' => null,
                        'pending_remark' => null,
                    ];
                } else {
                    $waitingSec = $operatingHours->calculateEffectiveSeconds($deptName, $tx->created_at, $now);
                    $waitingMin = max(0, (int) round($waitingSec / 60));
                    $wallWaitingSec = max(0, $now->getTimestamp() - $tx->created_at->getTimestamp());
                    $matchedRemark = self::matchDepartmentRemark($deptName, $pRemarks);

                    $stationDetails[] = [
                        'department' => $deptName,
                        'status' => 'Pending',
                        'cleared_at' => null,
                        'cleared_by' => null,
                        'duration_seconds' => null,
                        'duration_minutes' => null,
                        'duration_formatted' => null,
                        'wall_duration_seconds' => null,
                        'wall_duration_formatted' => null,
                        'off_hours_cleared' => false,
                        'is_24_7' => $schedule['is_24_7'],
                        'is_department_open' => $schedule['is_open_now'],
                        'hours_label' => $schedule['hours_label'],
                        'next_open_label' => $schedule['next_open_label'],
                        'waiting_seconds' => $waitingSec,
                        'waiting_minutes' => $waitingMin,
                        'waiting_formatted' => self::formatDuration($waitingSec),
                        'wall_waiting_seconds' => $wallWaitingSec,
                        'wall_waiting_formatted' => self::formatDuration($wallWaitingSec),
                        'pending_remark' => $matchedRemark ? [
                            'remarks' => $matchedRemark->remarks,
                            'updated_by' => $matchedRemark->user->name ?? 'Staff',
                            'updated_at' => $matchedRemark->updated_at?->toIso8601String(),
                        ] : null,
                    ];
                }
            }

            $elapsedSec = max(0, $now->getTimestamp() - $tx->created_at->getTimestamp());
            $elapsedMin = max(0, (int) round($elapsedSec / 60));

            return [
                'id' => $tx->id,
                'enccode' => $tx->enccode,
                'hospital_number' => $tx->hospital_number,
                'patient_name' => $tx->patient_name,
                'room_ward' => $tx->room_ward,
                'arrival_datetime' => $tx->arrival_datetime,
                'disposition' => $tx->disposition,
                'diagnosis' => $tx->diagnosis,
                'overall_status' => $tx->overall_status,
                'reroute_count' => (int) ($tx->reroute_count ?? 0),
                'reroute_reason' => $tx->reroute_reason,
                'rerouted_by' => $tx->rerouted_by,
                'rerouted_at' => $tx->rerouted_at ? $tx->rerouted_at->toIso8601String() : null,
                'is_oecb' => (bool) $tx->is_oecb,
                'is_for_procedure' => (bool) $tx->is_for_procedure,
                'procedure_type' => $tx->procedure_type,
                'has_oxygen' => (bool) $tx->has_oxygen,
                'oxygen_remarks' => $tx->oxygen_remarks,
                'requires_or' => (bool) $tx->requires_or,
                'requires_nicu' => (bool) $tx->requires_nicu,
                'encoded_by' => $tx->encoded_by,
                'routed_at' => $tx->created_at->toIso8601String(),
                'created_at' => $tx->created_at->toIso8601String(),
                'elapsed_seconds' => $elapsedSec,
                'elapsed_minutes' => $elapsedMin,
                'elapsed_formatted' => self::formatDuration($elapsedSec),
                'stations' => $stationDetails,
                'total_stations' => count($reqDepts),
                'cleared_stations' => $clearedCount,
                'pending_stations' => count($reqDepts) - $clearedCount,
                'progress_percent' => count($reqDepts) > 0 ? round(($clearedCount / count($reqDepts)) * 100) : 0,
            ];
        });

        // 3. Compute cost center turnaround stats over last 30 days
        $thirtyDaysAgo = now()->subDays(30);
        $recentLogs = ClearanceLog::where('created_at', '>=', $thirtyDaysAgo)
            ->with(['transaction', 'user:id,name'])
            ->orderBy('created_at', 'desc')
            ->get();

        $rawStats = [];
        foreach (self::$costCenters as $cc) {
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

        foreach ($recentLogs as $log) {
            if (!$log->transaction) continue;

            $canonical = self::resolveCanonicalCostCenter($log->department);
            if (!$canonical || !isset($rawStats[$canonical])) continue;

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
                    'duration_formatted' => self::formatDuration($sec),
                    'duration_minutes' => (int) round($sec / 60),
                    'wall_duration_formatted' => self::formatDuration($wallSec),
                    'off_hours_cleared' => $metrics['off_hours_cleared'],
                ];
            }
        }

        $costCenterStats = [];
        $totalMinutesAll = 0;
        $totalClearedAll = 0;
        $totalMeasuredAll = 0;
        $fastestDept = null;
        $slowestDept = null;
        $minAvg = 999999;
        $maxAvg = -1;

        foreach ($rawStats as $name => $d) {
            $avgSec = $d['measured_cleared'] > 0 ? (int) round($d['total_seconds'] / $d['measured_cleared']) : 0;
            $avgMin = (int) round($avgSec / 60);

            $todayAvgSec = $d['today_measured_cleared'] > 0 ? (int) round($d['today_seconds'] / $d['today_measured_cleared']) : 0;
            $todayAvgMin = (int) round($todayAvgSec / 60);

            $totalMinutesAll += ($d['total_seconds'] / 60);
            $totalClearedAll += $d['total_cleared'];
            $totalMeasuredAll += $d['measured_cleared'];

            if ($d['measured_cleared'] > 0) {
                if ($avgMin < $minAvg) {
                    $minAvg = $avgMin;
                    $fastestDept = ['name' => $name, 'avg_minutes' => $avgMin, 'avg_formatted' => self::formatDuration($avgSec)];
                }
                if ($avgMin > $maxAvg) {
                    $maxAvg = $avgMin;
                    $slowestDept = ['name' => $name, 'avg_minutes' => $avgMin, 'avg_formatted' => self::formatDuration($avgSec)];
                }
            }

            // Find pending patients currently in routed queue waiting for this specific cost center
            $pendingPatientsForThisDept = [];
            foreach ($formattedRouted as $p) {
                foreach ($p['stations'] as $st) {
                    if ($st['department'] === $name && $st['status'] === 'Pending') {
                        $pendingPatientsForThisDept[] = [
                            'id' => $p['id'],
                            'patient_name' => $p['patient_name'],
                            'hospital_number' => $p['hospital_number'],
                            'room_ward' => $p['room_ward'],
                            'waiting_formatted' => $st['waiting_formatted'],
                            'waiting_minutes' => $st['waiting_minutes'],
                            'wall_waiting_formatted' => $st['wall_waiting_formatted'],
                            'is_department_open' => $st['is_department_open'],
                            'next_open_label' => $st['next_open_label'],
                            'routed_at' => $p['routed_at'],
                        ];
                    }
                }
            }

            $speed = 'Fast';
            if ($avgMin > 30) {
                $speed = 'Delayed';
            } elseif ($avgMin > 15) {
                $speed = 'Moderate';
            }

            $schedule = $deptSchedules[$name] ?? $operatingHours->getStatusAt($name, $now);

            $costCenterStats[$name] = [
                'name' => $name,
                'is_24_7' => $schedule['is_24_7'],
                'is_open_now' => $schedule['is_open_now'],
                'hours_label' => $schedule['hours_label'],
                'next_open_label' => $schedule['next_open_label'],
                'total_cleared' => $d['total_cleared'],
                'measured_cleared' => $d['measured_cleared'],
                'off_hours_cleared_count' => $d['off_hours_cleared_count'],
                'avg_minutes' => $avgMin,
                'avg_seconds' => $avgSec,
                'avg_formatted' => self::formatDuration($avgSec),
                'min_formatted' => $d['min_seconds'] !== null ? self::formatDuration($d['min_seconds']) : '0m',
                'max_formatted' => self::formatDuration($d['max_seconds']),
                'today_cleared' => $d['today_cleared'],
                'today_avg_minutes' => $todayAvgMin,
                'today_avg_formatted' => self::formatDuration($todayAvgSec),
                'pending_count' => count($pendingPatientsForThisDept),
                'pending_patients' => $pendingPatientsForThisDept,
                'recent_clearances' => $d['recent_logs'],
                'speed_rating' => $speed,
            ];
        }

        $overallHospitalAvg = $totalMeasuredAll > 0 ? (int) round($totalMinutesAll / $totalMeasuredAll) : 0;

        $hospitalStats = [
            'total_routing' => count($formattedRouted),
            'overall_avg_minutes' => $overallHospitalAvg,
            'overall_avg_formatted' => self::formatDuration($overallHospitalAvg * 60),
            'fastest_dept' => $fastestDept,
            'slowest_dept' => $slowestDept,
            'total_cleared_30d' => $totalClearedAll,
        ];

        // 4. Originating wards list for filtering
        $wards = Department::where('category', 'Ward')
            ->orderBy('name')
            ->pluck('name')
            ->toArray();

        if (empty($wards)) {
            $wards = ['Emergency Room', 'Surgical Ward', 'Ortho Ward', 'OB Ward', 'Outpatient', 'Male Medical Ward', 'Female Medical Ward', 'Pedia Ward', 'Pay Ward', 'ICU', 'NICU'];
        }

        // 5. Printed Archives pagination
        $archiveSearch = trim($request->input('archive_search', ''));
        $archivePage = max(1, (int) $request->input('archive_page', 1));
        $perPage = (int) $request->input('archive_per_page', 50);
        if (!in_array($perPage, [25, 50, 100, 200])) {
            $perPage = 50;
        }

        $getArchivePaginator = function() use ($archiveSearch, $archivePage, $perPage) {
            static $paginator = null;
            if ($paginator === null) {
                $query = ClearanceTransaction::where('overall_status', 'Archived')
                    ->orderBy('updated_at', 'desc');

                if ($archiveSearch !== '') {
                    $query->where(function($q) use ($archiveSearch) {
                        $q->where('patient_name', 'like', "%{$archiveSearch}%")
                          ->orWhere('hospital_number', 'like', "%{$archiveSearch}%")
                          ->orWhere('enccode', 'like', "%{$archiveSearch}%");
                    });
                }

                $paginator = $query->paginate($perPage, ['*'], 'archive_page', $archivePage);
            }
            return $paginator;
        };

        $isQmoUser = self::isQualityManagement($request->user());

        return Inertia::render('Dashboard/Billing', [
            'routedPatients' => $formattedRouted->values(),
            'costCenterStats' => $costCenterStats,
            'hospitalStats' => $hospitalStats,
            'wards' => $wards,
            'costCentersList' => self::$costCenters,

            'clearedPatients' => fn() => $isQmoUser
                ? []
                : ClearanceTransaction::where('overall_status', 'Cleared')
                    ->orderBy('updated_at', 'desc')
                    ->get(),

            'archivedPatients' => fn() => $isQmoUser ? [] : $getArchivePaginator()->items(),

            'archivePagination' => fn() => $isQmoUser
                ? [
                    'current_page' => 1,
                    'last_page' => 1,
                    'per_page' => $perPage,
                    'total' => 0,
                    'from' => 0,
                    'to' => 0,
                ]
                : [
                    'current_page' => $getArchivePaginator()->currentPage(),
                    'last_page' => $getArchivePaginator()->lastPage(),
                    'per_page' => $getArchivePaginator()->perPage(),
                    'total' => $getArchivePaginator()->total(),
                    'from' => $getArchivePaginator()->firstItem() ?? 0,
                    'to' => $getArchivePaginator()->lastItem() ?? 0,
                ],

            'totalArchivedCount' => fn() => $isQmoUser
                ? 0
                : ClearanceTransaction::where('overall_status', 'Archived')->count(),
            'archiveSearch' => $archiveSearch,
            'archivePage' => $archivePage,
            'archivePerPage' => $perPage,
            'canGenerateReports' => $this->canAccessRoutedReports($request->user()),
            'canViewMayGoHome' => $this->canAccessMayGoHome($request->user()),
            'isBillingHead' => $this->isStrictBillingHead($request->user()),
            'isQmoUser' => $isQmoUser,
            'canClearCacOffHours' => $this->isBillingStaff($request->user())
                && !$operatingHours->isOpenAt('Credit and Collection', $now),
            'cacSchedule' => $deptSchedules['Credit and Collection'] ?? $operatingHours->getStatusAt('Credit and Collection', $now),
            'mghActiveCount' => fn() => $this->canAccessMayGoHome($request->user())
                ? $this->getActiveMghCountSafe()
                : 0,
        ]);
    }

    /**
     * Allow Billing & Claims staff to clear Credit and Collection while CAC is closed (weekends or weeknights 5:00 PM – 8:00 AM).
     */
    public function clearCreditOffHours(Request $request)
    {
        $user = $request->user();
        if (!$this->isBillingStaff($user)) {
            abort(403, 'Only Billing & Claims staff can clear Credit and Collection during off-hours.');
        }

        $operatingHours = new DepartmentOperatingHours();
        if ($operatingHours->isOpenAt('Credit and Collection')) {
            return back()->withErrors([
                'credit_clearance' => 'Credit and Collection is currently open (Mon–Fri 8:00 AM – 5:00 PM). Only Credit and Collection staff can clear during office hours.',
            ]);
        }

        $validated = $request->validate([
            'enccode' => 'required|string|exists:clearance_transactions,enccode',
        ]);

        $tx = ClearanceTransaction::where('enccode', $validated['enccode'])->firstOrFail();

        if (in_array($tx->overall_status, ['Cancelled', 'Archived'], true)) {
            return back()->withErrors([
                'credit_clearance' => 'Cannot clear Credit and Collection for a cancelled or archived clearance.',
            ]);
        }

        $required = self::getRequiredDepartmentsForWard(
            $tx->room_ward,
            (bool) $tx->requires_or,
            (bool) $tx->requires_nicu
        );

        if (!in_array('Credit and Collection', $required, true)) {
            return back()->withErrors([
                'credit_clearance' => 'This patient encounter does not require Credit and Collection clearance.',
            ]);
        }

        ClearanceLog::firstOrCreate([
            'enccode' => $tx->enccode,
            'department' => 'Credit and Collection',
        ], [
            'user_id' => $user->id,
        ]);

        ClearancePendingRemark::where('enccode', $tx->enccode)
            ->get()
            ->filter(fn ($remark) => self::departmentsMatch('Credit and Collection', (string) $remark->department))
            ->each->delete();

        ClearanceController::recalculateStatus($tx->enccode);

        return back()->with('success', "Credit and Collection cleared for {$tx->patient_name} by Billing & Claims.");
    }

    /**
     * Check if the user is strictly Billing & Claims staff (excludes Head of Billing and ICT / Admin).
     */
    private function isBillingStaff(?User $user): bool
    {
        $dept = strtolower(trim($user->department ?? ''));
        return in_array($dept, [
            'billing & claims',
            'billing',
            'claims',
            'billing and claims',
        ], true);
    }

    /**
     * Check if the user is Head of Billing & Claims (strictly).
     */
    private function isStrictBillingHead(?User $user): bool
    {
        $dept = strtolower(trim($user->department ?? ''));
        return in_array($dept, [
            'head of billing & claims',
            'head of billing and claims',
            'billing head',
        ], true);
    }

    /**
     * Check if the user can generate Head of Billing & Claims routed patient reports.
     */
    private function isBillingHead(?User $user): bool
    {
        $dept = strtolower(trim($user->department ?? ''));
        return $this->isStrictBillingHead($user) || $dept === 'ict / admin';
    }

    /**
     * Check if the user has Billing & Claims portal access (staff, head, or ICT / Admin).
     */
    private function isBillingAccess(?User $user): bool
    {
        $dept = strtolower(trim($user->department ?? ''));
        return in_array($dept, [
            'billing & claims',
            'billing',
            'claims',
            'billing and claims',
            'head of billing & claims',
            'head of billing and claims',
            'billing head',
            'ict / admin',
        ], true);
    }

    /**
     * Check if the user can view read-only May Go Home (PhilHealth / Non-PhilHealth) records.
     */
    private function canAccessMayGoHome(?User $user): bool
    {
        return $this->isBillingAccess($user) || self::isQualityManagement($user);
    }

    /**
     * Abort unless authenticated user has Billing & Claims or Quality Management Office access to May Go Home records.
     */
    private function authorizeMayGoHomeAccess(Request $request): void
    {
        if (!$this->canAccessMayGoHome($request->user())) {
            abort(403, 'Unauthorized access to May Go Home records.');
        }
    }

    /**
     * Check if the user belongs to Quality Management Office (QMO).
     */
    public static function isQualityManagement(?User $user): bool
    {
        $dept = strtolower(trim($user->department ?? ''));
        if ($dept === '') {
            return false;
        }
        return in_array($dept, ['quality management office', 'quality management', 'qmo'], true)
            || str_contains($dept, 'quality management');
    }

    /**
     * Check if the user can access Routed Patients & Turnaround Reports.
     */
    private function canAccessRoutedReports(?User $user): bool
    {
        return $this->isBillingHead($user) || self::isQualityManagement($user);
    }

    /**
     * Abort unless authenticated user is Head of Billing & Claims, QMO, or ICT / Admin.
     */
    private function authorizeBillingHead(Request $request): void
    {
        if (!$this->canAccessRoutedReports($request->user())) {
            abort(403, 'Unauthorized access to Routed Patients & Turnaround reports.');
        }
    }

    /**
     * Query, filter, sort, and summarize routed patients for reports, print view, and CSV export.
     */
    private function buildRoutedReportData(Request $request): array
    {
        $dateFrom = trim((string) $request->query('date_from', ''));
        $dateTo = trim((string) $request->query('date_to', ''));
        $disposition = trim((string) $request->query('disposition', 'all'));
        $ward = trim((string) $request->query('ward', 'all'));
        $status = trim((string) $request->query('status', 'all_routed'));
        $category = strtolower(trim((string) $request->query('category', 'all')));
        if (!in_array($category, ['all', 'oecb', 'non_oecb', 'for_procedure'], true)) {
            $category = 'all';
        }
        $search = trim((string) $request->query('search', ''));
        $startsWith = strtoupper(trim((string) $request->query('starts_with', '')));
        if (!preg_match('/^[A-Z]$/', $startsWith)) {
            $startsWith = '';
        }
        $layout = trim((string) $request->query('layout', 'alphabetical'));
        if (!in_array($layout, ['alphabetical', 'by_disposition', 'by_category'], true)) {
            $layout = 'alphabetical';
        }
        $sortDir = strtolower(trim((string) $request->query('sort_dir', 'asc'))) === 'desc' ? 'desc' : 'asc';

        $query = ClearanceTransaction::query();

        if ($dateFrom !== '') {
            $query->whereDate('created_at', '>=', $dateFrom);
        }
        if ($dateTo !== '') {
            $query->whereDate('created_at', '<=', $dateTo);
        }

        if ($status === 'all_routed') {
            $query->where('overall_status', '!=', 'Cancelled');
        } elseif ($status !== 'all' && $status !== '') {
            $query->where('overall_status', $status);
        }

        if ($disposition !== '' && strtolower($disposition) !== 'all') {
            if (strtolower($disposition) === 'unspecified') {
                $query->where(function ($q) {
                    $q->whereNull('disposition')->orWhereRaw("TRIM(disposition) = ''");
                });
            } else {
                $query->whereRaw('LOWER(TRIM(disposition)) = ?', [strtolower($disposition)]);
            }
        }

        if ($ward !== '' && strtolower($ward) !== 'all') {
            $query->whereRaw('LOWER(TRIM(room_ward)) = ?', [strtolower($ward)]);
        }

        if ($category === 'oecb') {
            $query->where('is_oecb', true);
        } elseif ($category === 'for_procedure') {
            $query->where('is_oecb', false)->where('is_for_procedure', true);
        } elseif ($category === 'non_oecb') {
            $query->where('is_oecb', false)->where(function ($q) {
                $q->where('is_for_procedure', false)->orWhereNull('is_for_procedure');
            });
        }

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('patient_name', 'like', "%{$search}%")
                  ->orWhere('hospital_number', 'like', "%{$search}%")
                  ->orWhere('enccode', 'like', "%{$search}%")
                  ->orWhere('encoded_by', 'like', "%{$search}%")
                  ->orWhere('procedure_type', 'like', "%{$search}%");
            });
        }

        if ($startsWith !== '') {
            $query->whereRaw('UPPER(TRIM(patient_name)) LIKE ?', [$startsWith . '%']);
        }

        if ($layout === 'by_disposition') {
            $query->orderByRaw("COALESCE(NULLIF(TRIM(disposition), ''), 'Unspecified') ASC");
        } elseif ($layout === 'by_category') {
            $query->orderByRaw("CASE WHEN is_oecb = 1 THEN 1 WHEN is_for_procedure = 1 THEN 3 ELSE 2 END ASC");
        }
        $query->orderByRaw('LOWER(TRIM(patient_name)) ' . ($sortDir === 'desc' ? 'DESC' : 'ASC'));
        $query->orderBy('created_at', 'desc');

        $rows = $query->get();

        $enccodes = $rows->pluck('enccode')->filter()->values()->all();
        $logsByEnccode = !empty($enccodes)
            ? ClearanceLog::whereIn('enccode', $enccodes)
                ->with('user:id,name')
                ->orderBy('created_at', 'asc')
                ->get()
                ->groupBy('enccode')
            : collect();
        $operatingHours = new DepartmentOperatingHours();

        $dispositionCounts = [];
        $categoryCounts = [
            'oecb' => 0,
            'non_oecb' => 0,
            'for_procedure' => 0,
        ];
        $records = $rows->map(function ($tx) use (&$dispositionCounts, &$categoryCounts, $logsByEnccode, $operatingHours) {
            $disp = trim((string) ($tx->disposition ?? ''));
            $dispLabel = $disp !== '' ? $disp : 'Unspecified';
            $dispositionCounts[$dispLabel] = ($dispositionCounts[$dispLabel] ?? 0) + 1;

            $isOecb = (bool) $tx->is_oecb;
            $isForProcedure = !$isOecb && (bool) $tx->is_for_procedure;
            if ($isOecb) {
                $categoryKey = 'oecb';
                $categoryLabel = 'OECB';
            } elseif ($isForProcedure) {
                $categoryKey = 'for_procedure';
                $categoryLabel = 'For Procedure';
            } else {
                $categoryKey = 'non_oecb';
                $categoryLabel = 'Non-OECB';
            }
            $categoryCounts[$categoryKey]++;

            $reqDepts = self::getRequiredDepartmentsForWard(
                $tx->room_ward,
                (bool) $tx->requires_or,
                (bool) $tx->requires_nicu
            );
            $txLogs = $logsByEnccode->get($tx->enccode, collect());
            $stationTurnarounds = [];
            $latestLogAt = null;

            foreach ($reqDepts as $deptName) {
                $matchedLog = self::matchDepartmentLog($deptName, $txLogs);
                if ($matchedLog && $matchedLog->created_at) {
                    if ($latestLogAt === null || $matchedLog->created_at->gt($latestLogAt)) {
                        $latestLogAt = $matchedLog->created_at;
                    }
                    $metrics = ($tx->created_at)
                        ? $operatingHours->calculateMetrics($deptName, $tx->created_at, $matchedLog->created_at)
                        : null;
                    $effSec = $metrics ? $metrics['effective_seconds'] : null;
                    $offHoursZero = $metrics && $metrics['off_hours_cleared'] && $effSec === 0;

                    $stationTurnarounds[] = [
                        'department' => $deptName,
                        'status' => 'Cleared',
                        'duration_formatted' => $effSec !== null
                            ? ($offHoursZero ? 'Off-hours' : self::formatDuration($effSec))
                            : '—',
                        'cleared_at_formatted' => $matchedLog->created_at->timezone('Asia/Manila')->format('M d, h:i A'),
                        'cleared_by' => $matchedLog->user->name ?? 'Staff',
                    ];
                } else {
                    $stationTurnarounds[] = [
                        'department' => $deptName,
                        'status' => 'Pending',
                        'duration_formatted' => 'Pending',
                        'cleared_at_formatted' => null,
                        'cleared_by' => null,
                    ];
                }
            }

            $clearedAt = $tx->cleared_at
                ?? (in_array($tx->overall_status, ['Cleared', 'Archived'], true) ? $latestLogAt : null);

            $billingPrintedAt = $tx->billing_received_at
                ?? ($tx->overall_status === 'Archived' ? $tx->updated_at : null);

            $routingTurnaroundSec = ($tx->created_at && $clearedAt)
                ? max(0, $clearedAt->getTimestamp() - $tx->created_at->getTimestamp())
                : null;
            $billingPrintTurnaroundSec = ($clearedAt && $billingPrintedAt)
                ? max(0, $billingPrintedAt->getTimestamp() - $clearedAt->getTimestamp())
                : null;
            $totalTurnaroundSec = ($tx->created_at && $billingPrintedAt)
                ? max(0, $billingPrintedAt->getTimestamp() - $tx->created_at->getTimestamp())
                : null;

            return [
                'id' => $tx->id,
                'enccode' => $tx->enccode,
                'hospital_number' => $tx->hospital_number,
                'patient_name' => $tx->patient_name,
                'room_ward' => $tx->room_ward ?: 'Unspecified',
                'disposition' => $dispLabel,
                'overall_status' => $tx->overall_status,
                'is_oecb' => $isOecb,
                'is_for_procedure' => $isForProcedure,
                'procedure_type' => $tx->procedure_type ? trim((string) $tx->procedure_type) : null,
                'classification_key' => $categoryKey,
                'classification' => $categoryLabel,
                'has_oxygen' => (bool) $tx->has_oxygen,
                'encoded_by' => $tx->encoded_by ?: '—',
                'arrival_datetime' => $tx->arrival_datetime
                    ? \Carbon\Carbon::parse($tx->arrival_datetime)->toIso8601String()
                    : null,
                'created_at' => $tx->created_at ? $tx->created_at->toIso8601String() : null,
                'created_at_formatted' => $tx->created_at
                    ? $tx->created_at->timezone('Asia/Manila')->format('M d, Y h:i A')
                    : '—',
                'cleared_at' => $clearedAt ? $clearedAt->toIso8601String() : null,
                'cleared_at_formatted' => $clearedAt
                    ? $clearedAt->timezone('Asia/Manila')->format('M d, Y h:i A')
                    : '—',
                'routing_turnaround_formatted' => $routingTurnaroundSec !== null
                    ? self::formatDuration($routingTurnaroundSec)
                    : '—',
                'billing_printed_at' => $billingPrintedAt ? $billingPrintedAt->toIso8601String() : null,
                'billing_printed_at_formatted' => $billingPrintedAt
                    ? $billingPrintedAt->timezone('Asia/Manila')->format('M d, Y h:i A')
                    : '—',
                'billing_printed_by' => $tx->billing_received_by ?: '—',
                'billing_print_turnaround_formatted' => $billingPrintTurnaroundSec !== null
                    ? self::formatDuration($billingPrintTurnaroundSec)
                    : '—',
                'total_turnaround_formatted' => $totalTurnaroundSec !== null
                    ? self::formatDuration($totalTurnaroundSec)
                    : '—',
                'station_turnarounds' => $stationTurnarounds,
            ];
        })->values()->all();

        $total = count($records);
        $dispositionSummary = [];
        arsort($dispositionCounts);
        foreach ($dispositionCounts as $label => $cnt) {
            $dispositionSummary[] = [
                'disposition' => $label,
                'count' => $cnt,
                'percentage' => $total > 0 ? round(($cnt / $total) * 100, 1) : 0,
            ];
        }

        $categoryLabels = [
            'oecb' => 'OECB',
            'non_oecb' => 'Non-OECB',
            'for_procedure' => 'For Procedure',
        ];
        $categorySummary = [];
        foreach ($categoryLabels as $key => $label) {
            $cnt = $categoryCounts[$key];
            $categorySummary[] = [
                'key' => $key,
                'label' => $label,
                'count' => $cnt,
                'percentage' => $total > 0 ? round(($cnt / $total) * 100, 1) : 0,
            ];
        }

        $availableDispositions = ClearanceTransaction::query()
            ->selectRaw("DISTINCT COALESCE(NULLIF(TRIM(disposition), ''), 'Unspecified') as disp")
            ->orderBy('disp')
            ->pluck('disp')
            ->toArray();

        $availableWards = ClearanceTransaction::query()
            ->whereNotNull('room_ward')
            ->whereRaw("TRIM(room_ward) != ''")
            ->selectRaw('DISTINCT TRIM(room_ward) as ward')
            ->orderBy('ward')
            ->pluck('ward')
            ->toArray();

        return [
            'records' => $records,
            'total' => $total,
            'dispositionSummary' => $dispositionSummary,
            'categorySummary' => $categorySummary,
            'availableDispositions' => $availableDispositions,
            'availableWards' => $availableWards,
            'filters' => [
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'disposition' => $disposition !== '' ? $disposition : 'all',
                'ward' => $ward !== '' ? $ward : 'all',
                'status' => $status !== '' ? $status : 'all_routed',
                'category' => $category,
                'search' => $search,
                'starts_with' => $startsWith,
                'layout' => $layout,
                'sort_dir' => $sortDir,
            ],
        ];
    }

    /**
     * JSON endpoint for Head of Billing & Claims routed patients report preview.
     */
    public function routedReports(Request $request)
    {
        $this->authorizeBillingHead($request);
        return response()->json($this->buildRoutedReportData($request));
    }

    /**
     * Dedicated printable report view for Head of Billing & Claims.
     */
    public function printRoutedReports(Request $request)
    {
        $this->authorizeBillingHead($request);
        $data = $this->buildRoutedReportData($request);
        $data['generatedAt'] = now('Asia/Manila')->format('F d, Y h:i A');
        $data['isQmoUser'] = self::isQualityManagement($request->user());

        return Inertia::render('Billing/PrintRoutedReport', $data);
    }

    /**
     * Stream CSV export of filtered routed patients report.
     */
    public function exportRoutedReportsCsv(Request $request)
    {
        $this->authorizeBillingHead($request);
        $data = $this->buildRoutedReportData($request);

        $filename = 'routed-patients-report-' . now('Asia/Manila')->format('Y-m-d_Hi') . '.csv';

        return response()->streamDownload(function () use ($data) {
            $out = fopen('php://output', 'w');
            // UTF-8 BOM for Excel compatibility
            fwrite($out, "\xEF\xBB\xBF");

            fputcsv($out, [
                '#',
                'Patient Name',
                'Hospital Number',
                'Encounter Code',
                'Originating Ward',
                'Classification',
                'OECB',
                'For Procedure',
                'Procedure Type',
                'Type of Disposition',
                'Routing Status',
                'Oxygen',
                'Routed Date & Time',
                'Encoded By',
                'All Cost Centers Cleared At',
                'Routing Turnaround (Routed to Cleared)',
                'Billing Printed Date & Time',
                'Billing Printed By',
                'Billing Print Turnaround (Cleared to Printed)',
                'End-to-End Turnaround (Routed to Printed)',
                'Cost Center Turnaround Breakdown',
            ]);

            foreach ($data['records'] as $idx => $row) {
                $breakdown = collect($row['station_turnarounds'] ?? [])
                    ->map(fn ($st) => $st['status'] === 'Cleared'
                        ? "{$st['department']}: {$st['duration_formatted']} ({$st['cleared_at_formatted']})"
                        : "{$st['department']}: Pending")
                    ->implode(' | ');

                fputcsv($out, [
                    $idx + 1,
                    $row['patient_name'],
                    $row['hospital_number'],
                    $row['enccode'],
                    $row['room_ward'],
                    $row['classification'],
                    $row['is_oecb'] ? 'Yes' : 'No',
                    $row['is_for_procedure'] ? 'Yes' : 'No',
                    $row['procedure_type'] ?: '',
                    $row['disposition'],
                    $row['overall_status'],
                    $row['has_oxygen'] ? 'Yes' : 'No',
                    $row['created_at_formatted'],
                    $row['encoded_by'],
                    $row['cleared_at_formatted'],
                    $row['routing_turnaround_formatted'],
                    $row['billing_printed_at_formatted'],
                    $row['billing_printed_by'],
                    $row['billing_print_turnaround_formatted'],
                    $row['total_turnaround_formatted'],
                    $breakdown,
                ]);
            }

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * Dedicated JSON endpoint for live cost center turnaround analytics.
     */
    public function getCostCenterAnalytics(Request $request)
    {
        $days = (int) $request->query('days', 30);
        if ($days <= 0 || $days > 365) $days = 30;

        $startDate = now()->subDays($days);
        $logs = ClearanceLog::where('created_at', '>=', $startDate)
            ->with(['transaction', 'user:id,name'])
            ->get();

        $operatingHours = new DepartmentOperatingHours();
        $now = now();

        $stats = [];
        foreach (self::$costCenters as $cc) {
            $stats[$cc] = [
                'name' => $cc,
                'count' => 0,
                'measured_count' => 0,
                'off_hours_cleared_count' => 0,
                'total_seconds' => 0,
                'min_seconds' => null,
                'max_seconds' => 0,
            ];
        }

        foreach ($logs as $log) {
            if (!$log->transaction) continue;
            $canonical = self::resolveCanonicalCostCenter($log->department);
            if (!$canonical || !isset($stats[$canonical])) continue;

            $metrics = $operatingHours->calculateMetrics($canonical, $log->transaction->created_at, $log->created_at);
            $sec = $metrics['effective_seconds'];
            $isOffHoursZero = $metrics['off_hours_cleared'] && $sec === 0;

            $stats[$canonical]['count']++;
            if ($isOffHoursZero) {
                $stats[$canonical]['off_hours_cleared_count']++;
            } else {
                $stats[$canonical]['measured_count']++;
                $stats[$canonical]['total_seconds'] += $sec;

                if ($stats[$canonical]['min_seconds'] === null || $sec < $stats[$canonical]['min_seconds']) {
                    $stats[$canonical]['min_seconds'] = $sec;
                }
                if ($sec > $stats[$canonical]['max_seconds']) {
                    $stats[$canonical]['max_seconds'] = $sec;
                }
            }
        }

        $response = [];
        foreach ($stats as $name => $d) {
            $avgSec = $d['measured_count'] > 0 ? (int) round($d['total_seconds'] / $d['measured_count']) : 0;
            $avgMin = (int) round($avgSec / 60);
            $schedule = $operatingHours->getStatusAt($name, $now);

            $response[$name] = [
                'name' => $name,
                'is_24_7' => $schedule['is_24_7'],
                'is_open_now' => $schedule['is_open_now'],
                'hours_label' => $schedule['hours_label'],
                'total_cleared' => $d['count'],
                'measured_cleared' => $d['measured_count'],
                'off_hours_cleared_count' => $d['off_hours_cleared_count'],
                'avg_minutes' => $avgMin,
                'avg_formatted' => self::formatDuration($avgSec),
                'min_formatted' => $d['min_seconds'] !== null ? self::formatDuration($d['min_seconds']) : '0m',
                'max_formatted' => self::formatDuration($d['max_seconds']),
            ];
        }

        return response()->json($response);
    }

    /**
     * Safely count active May Go Home (MGH) admissions in iHOMIS (read-only).
     */
    private function getActiveMghCountSafe(): int
    {
        try {
            return (int) DB::connection('ihomis')
                ->table('hadmlog')
                ->where('admstat', 'A')
                ->where('disnotice', 'Y')
                ->count();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * Map iHOMIS dispcode / local clearance disposition to a normalized label and source.
     */
    private function resolveMghDisposition(?string $ihomisDispCode, ?string $clearanceDisp, bool $isDischarged): array
    {
        $code = strtoupper(trim((string) $ihomisDispCode));
        $ihomisMap = [
            'DISCH' => 'Discharged / Improved',
            'DAMA' => 'HAMA / DAMA',
            'TRANS' => 'Transferred',
            'DIEDD' => 'Died',
            'EXPIR' => 'Died',
            'XPIRE' => 'Died',
            'ABSC' => 'Absconded',
        ];

        if ($code !== '' && isset($ihomisMap[$code])) {
            return [
                'label' => $ihomisMap[$code],
                'code' => $code,
                'source' => 'ihomis',
            ];
        }

        if ($code !== '') {
            return [
                'label' => $code,
                'code' => $code,
                'source' => 'ihomis',
            ];
        }

        $localDisp = trim((string) $clearanceDisp);
        if ($localDisp !== '') {
            return [
                'label' => $localDisp,
                'code' => null,
                'source' => 'clearance',
            ];
        }

        return [
            'label' => $isDischarged ? 'Discharged (Unspecified)' : 'Pending Final Discharge',
            'code' => null,
            'source' => 'pending',
        ];
    }

    /**
     * Hydrate raw iHOMIS MGH admission rows with ward/room, MGH order timestamp,
     * local clearance routing state, normalized disposition, and PhilHealth flags.
     */
    private function hydrateMghRows($db, $rows): \Illuminate\Support\Collection
    {
        $enccodes = $rows->pluck('enccode')->unique()->values()->all();

        $wardByEnccode = [];
        if (!empty($enccodes)) {
            $roomRows = $db->table('hpatroom as pr')
                ->leftJoin('hward as w', 'pr.wardcode', '=', 'w.wardcode')
                ->leftJoin('hroom as r', 'pr.rmintkey', '=', 'r.rmintkey')
                ->leftJoin('hbed as b', 'pr.bdintkey', '=', 'b.bdintkey')
                ->whereIn('pr.enccode', $enccodes)
                ->orderByRaw("CASE WHEN pr.patrmstat = 'A' THEN 0 ELSE 1 END ASC")
                ->orderByDesc('pr.hprdate')
                ->orderByDesc('pr.hprtime')
                ->select([
                    'pr.enccode',
                    'w.wardname',
                    'r.rmname',
                    'b.bdname',
                ])
                ->get();

            foreach ($roomRows as $rr) {
                if (!isset($wardByEnccode[$rr->enccode])) {
                    $wardByEnccode[$rr->enccode] = $rr;
                }
            }
        }

        $mghOrderByEnccode = [];
        if (!empty($enccodes)) {
            $mghRows = $db->table('hdocord')
                ->whereIn('enccode', $enccodes)
                ->where('orcode', 'DISCH')
                ->where(function ($q) {
                    $q->whereNull('ordcon')->orWhere('ordcon', '!=', 'CANOR');
                })
                ->groupBy('enccode')
                ->select([
                    'enccode',
                    DB::raw('MAX(dodate) as mgh_ordered_at'),
                ])
                ->get();

            foreach ($mghRows as $mr) {
                $mghOrderByEnccode[$mr->enccode] = $mr->mgh_ordered_at;
            }
        }

        $clearanceByEnccode = [];
        if (!empty($enccodes)) {
            $clearanceByEnccode = ClearanceTransaction::whereIn('enccode', $enccodes)
                ->get(['enccode', 'disposition', 'overall_status', 'room_ward'])
                ->keyBy('enccode')
                ->all();
        }

        return $rows->map(function ($row) use ($wardByEnccode, $mghOrderByEnccode, $clearanceByEnccode) {
            $lastName = trim((string) ($row->patlast ?? ''));
            $firstName = trim((string) ($row->patfirst ?? ''));
            $middleName = trim((string) ($row->patmiddle ?? ''));
            $suffix = trim((string) ($row->patsuffix ?? ''));

            $fullName = $lastName . ', ' . $firstName
                . ($middleName !== '' ? ' ' . mb_substr($middleName, 0, 1) . '.' : '')
                . ($suffix !== '' ? ' ' . $suffix : '');

            $roomInfo = $wardByEnccode[$row->enccode] ?? null;
            $wardName = trim((string) ($roomInfo->wardname ?? ''));
            $roomName = trim((string) ($roomInfo->rmname ?? ''));
            $bedName = trim((string) ($roomInfo->bdname ?? ''));

            $clearanceTx = $clearanceByEnccode[$row->enccode] ?? null;
            $isDischarged = strtoupper(trim((string) $row->admstat)) === 'I';

            $disp = $this->resolveMghDisposition(
                $row->dispcode,
                $clearanceTx->disposition ?? null,
                $isDischarged
            );

            $isPhilHealth = strtoupper(trim((string) ($row->phicclaim ?? ''))) === 'Y'
                || !empty($row->hpatcon_enccode);
            $isNbb = $isPhilHealth && strtoupper(trim((string) ($row->nbb ?? ''))) === 'Y';
            $isOecb = $isPhilHealth && strtoupper(trim((string) ($row->oecbclaim ?? ''))) === 'Y';

            $mghOrderedAt = $mghOrderByEnccode[$row->enccode] ?? null;
            $sortDate = $mghOrderedAt ?: ($row->disdate ?: $row->admdate);

            return [
                'enccode' => $row->enccode,
                'hpercode' => $row->hpercode,
                'patient_name' => trim($fullName),
                'ward' => $wardName !== '' ? $wardName : ($clearanceTx->room_ward ?? 'Unspecified Ward'),
                'room_bed' => trim(implode(' / ', array_filter([$roomName, $bedName]))),
                'service_type' => trim((string) ($row->service_type ?? '')),
                'admission_status' => $isDischarged ? 'Discharged' : 'Admitted (MGH)',
                'is_discharged' => $isDischarged,
                'admdate' => $row->admdate,
                'admdate_formatted' => $row->admdate ? date('M d, Y h:i A', strtotime($row->admdate)) : '—',
                'mgh_ordered_at' => $mghOrderedAt,
                'mgh_ordered_formatted' => $mghOrderedAt ? date('M d, Y h:i A', strtotime($mghOrderedAt)) : '—',
                'disdate' => $row->disdate,
                'disdate_formatted' => $row->disdate ? date('M d, Y h:i A', strtotime($row->disdate)) : null,
                'disposition' => $disp['label'],
                'disposition_code' => $disp['code'],
                'disposition_source' => $disp['source'],
                'is_philhealth' => $isPhilHealth,
                'philhealth_label' => $isPhilHealth ? 'PhilHealth' : 'Non-PhilHealth',
                'is_nbb' => $isNbb,
                'is_oecb' => $isOecb,
                'clearance_status' => $clearanceTx->overall_status ?? null,
                '_sort_ts' => $sortDate ? strtotime($sortDate) : 0,
            ];
        });
    }

    /**
     * Read-only JSON endpoint for Billing & Claims (Staff, Head, ICT/Admin):
     * Lists iHOMIS patients with a May Go Home (disnotice = 'Y') order,
     * their disposition, and PhilHealth vs. Non-PhilHealth status across
     * Active MGH, Today, Last 7 Days, or All Time.
     */
    public function mayGoHomePatients(Request $request)
    {
        $this->authorizeMayGoHomeAccess($request);

        $period = strtolower(trim((string) $request->query('period', '')));
        if ($period === '') {
            // Backward compatibility with previous scope param
            $legacyScope = strtolower(trim((string) $request->query('scope', 'active')));
            $period = $legacyScope === 'recent_7d' ? '7d' : 'active';
        }
        if (!in_array($period, ['active', 'today', '7d', 'all'], true)) {
            $period = 'active';
        }

        $philhealthFilter = strtolower(trim((string) $request->query('philhealth', 'all')));
        if (!in_array($philhealthFilter, ['all', 'philhealth', 'non_philhealth'], true)) {
            $philhealthFilter = 'all';
        }

        $wardFilter = trim((string) $request->query('ward', 'all'));
        $dispositionFilter = trim((string) $request->query('disposition', 'all'));
        $search = trim((string) $request->query('search', ''));
        $page = max(1, (int) $request->query('page', 1));
        $perPage = 50;

        try {
            $db = DB::connection('ihomis');

            $baseSelect = [
                'a.enccode',
                'a.hpercode',
                'a.admstat',
                'a.admdate',
                'a.disdate',
                'a.dispcode',
                'a.disnotice',
                'p.patlast',
                'p.patfirst',
                'p.patmiddle',
                'p.patsuffix',
                'e.phicclaim',
                'ts.tsdesc as service_type',
                'pc.enccode as hpatcon_enccode',
                'pc.nbb',
                'pc.oecbclaim',
            ];

            // ALL TIME: Server-side SQL filtering & LIMIT+1 pagination (fast across 60k+ historical rows)
            if ($period === 'all') {
                $query = $db->table('hadmlog as a')
                    ->join('henctr as e', 'a.enccode', '=', 'e.enccode')
                    ->join('hperson as p', 'a.hpercode', '=', 'p.hpercode')
                    ->leftJoin('hpatcon as pc', 'a.enccode', '=', 'pc.enccode')
                    ->leftJoin('htypser as ts', 'a.tscode', '=', 'ts.tscode')
                    ->where('a.disnotice', 'Y');

                if ($philhealthFilter === 'philhealth') {
                    $query->where(function ($q) {
                        $q->where('e.phicclaim', 'Y')->orWhereNotNull('pc.enccode');
                    });
                } elseif ($philhealthFilter === 'non_philhealth') {
                    $query->where(function ($q) {
                        $q->whereNull('e.phicclaim')->orWhere('e.phicclaim', '!=', 'Y');
                    })->whereNull('pc.enccode');
                }

                if ($wardFilter !== '' && $wardFilter !== 'all') {
                    $wardCodes = $db->table('hward')
                        ->where('wardname', $wardFilter)
                        ->pluck('wardcode')
                        ->all();
                    if (empty($wardCodes)) {
                        $query->whereRaw('1 = 0');
                    } else {
                        $query->whereExists(function ($sub) use ($wardCodes) {
                            $sub->select(DB::raw(1))
                                ->from('hpatroom as pr')
                                ->whereColumn('pr.enccode', 'a.enccode')
                                ->whereIn('pr.wardcode', $wardCodes);
                        });
                    }
                }

                if ($dispositionFilter !== '' && $dispositionFilter !== 'all') {
                    match ($dispositionFilter) {
                        'Pending Final Discharge' => $query->where('a.admstat', 'A')
                            ->where(fn($q) => $q->whereNull('a.dispcode')->orWhereRaw("TRIM(a.dispcode) = ''")),
                        'Discharged / Improved' => $query->where('a.dispcode', 'DISCH'),
                        'HAMA / DAMA' => $query->where('a.dispcode', 'DAMA'),
                        'Transferred' => $query->where('a.dispcode', 'TRANS'),
                        'Died' => $query->whereIn('a.dispcode', ['DIEDD', 'EXPIR', 'XPIRE']),
                        'Absconded' => $query->where('a.dispcode', 'ABSC'),
                        default => $query->where('a.dispcode', $dispositionFilter),
                    };
                }

                $noSearchMatches = false;
                if ($search !== '') {
                    if (str_contains($search, '/')) {
                        $query->where('a.enccode', 'LIKE', $search . '%');
                    } elseif (preg_match('/^\d+$/', $search)) {
                        $query->where('a.hpercode', 'LIKE', '%' . $search . '%');
                    } else {
                        $parts = array_values(array_filter(array_map('trim', explode(',', $search))));
                        $personQ = $db->table('hperson');
                        if (count($parts) >= 2) {
                            $personQ->where('patlast', 'LIKE', $parts[0] . '%')
                                ->where('patfirst', 'LIKE', $parts[1] . '%');
                        } else {
                            $personQ->where(function ($q) use ($search) {
                                $q->where('patlast', 'LIKE', $search . '%')
                                  ->orWhere('patfirst', 'LIKE', $search . '%');
                            });
                        }
                        $matchedHpercodes = $personQ->limit(500)->pluck('hpercode')->all();
                        if (empty($matchedHpercodes)) {
                            $noSearchMatches = true;
                        } else {
                            $query->whereIn('a.hpercode', $matchedHpercodes);
                        }
                    }
                }

                $rows = $noSearchMatches
                    ? collect()
                    : $query->orderByDesc('a.admdate')
                        ->limit($perPage + 1)
                        ->offset(($page - 1) * $perPage)
                        ->select($baseSelect)
                        ->get();

                $hasMore = $rows->count() > $perPage;
                $pageRows = $rows->take($perPage);

                $records = $this->hydrateMghRows($db, $pageRows)
                    ->map(function ($item) {
                        unset($item['_sort_ts']);
                        return $item;
                    })
                    ->values();

                $availableWards = $db->table('hward')
                    ->where('wardstat', 'A')
                    ->orderBy('wardname')
                    ->pluck('wardname')
                    ->map(fn($w) => trim((string) $w))
                    ->filter()
                    ->unique()
                    ->values();

                $availableDispositions = collect([
                    'Pending Final Discharge',
                    'Discharged / Improved',
                    'HAMA / DAMA',
                    'Transferred',
                    'Died',
                    'Absconded',
                ]);

                return response()->json([
                    'records' => $records,
                    'summary' => [
                        'total' => null,
                        'active_mgh' => null,
                        'discharged' => null,
                        'philhealth' => null,
                        'non_philhealth' => null,
                        'nbb' => null,
                        'is_paginated_all_time' => true,
                    ],
                    'pagination' => [
                        'current_page' => $page,
                        'per_page' => $perPage,
                        'has_prev' => $page > 1,
                        'has_next' => $hasMore,
                        'total' => null,
                        'last_page' => null,
                        'from' => $records->isEmpty() ? 0 : (($page - 1) * $perPage + 1),
                        'to' => $records->isEmpty() ? 0 : (($page - 1) * $perPage + $records->count()),
                    ],
                    'availableWards' => $availableWards,
                    'availableDispositions' => $availableDispositions,
                    'period' => $period,
                    'syncedAt' => now('Asia/Manila')->format('M d, Y h:i:s A'),
                ]);
            }

            // BOUNDED PERIODS ('active', 'today', '7d'): fast full hydration + exact summary counts
            $query = $db->table('hadmlog as a')
                ->join('henctr as e', 'a.enccode', '=', 'e.enccode')
                ->join('hperson as p', 'a.hpercode', '=', 'p.hpercode')
                ->leftJoin('hpatcon as pc', 'a.enccode', '=', 'pc.enccode')
                ->leftJoin('htypser as ts', 'a.tscode', '=', 'ts.tscode')
                ->where('a.disnotice', 'Y');

            if ($period === 'active') {
                $query->where('a.admstat', 'A');
            } else {
                $cutoff = $period === 'today'
                    ? now('Asia/Manila')->format('Y-m-d 00:00:00')
                    : now('Asia/Manila')->subDays(6)->format('Y-m-d 00:00:00');

                $dischOrderEnccodes = $db->table('hdocord')
                    ->where('orcode', 'DISCH')
                    ->where('dodate', '>=', $cutoff)
                    ->where(function ($q) {
                        $q->whereNull('ordcon')->orWhere('ordcon', '!=', 'CANOR');
                    })
                    ->distinct()
                    ->pluck('enccode')
                    ->all();

                $query->where(function ($q) use ($cutoff, $dischOrderEnccodes) {
                    $q->where('a.disdate', '>=', $cutoff);
                    if (!empty($dischOrderEnccodes)) {
                        $q->orWhereIn('a.enccode', $dischOrderEnccodes);
                    }
                });
            }

            $rows = $query->select($baseSelect)->get();

            $allHydrated = $this->hydrateMghRows($db, $rows)
                ->sortByDesc('_sort_ts')
                ->values()
                ->map(function ($item) {
                    unset($item['_sort_ts']);
                    return $item;
                });

            $availableWards = $allHydrated->pluck('ward')
                ->filter()
                ->unique()
                ->sort()
                ->values();

            $availableDispositions = $allHydrated->pluck('disposition')
                ->filter()
                ->unique()
                ->sort()
                ->values();

            // Summary counts across the selected period (before PhilHealth/ward/search sub-filters)
            $summary = [
                'total' => $allHydrated->count(),
                'active_mgh' => $allHydrated->where('is_discharged', false)->count(),
                'discharged' => $allHydrated->where('is_discharged', true)->count(),
                'philhealth' => $allHydrated->where('is_philhealth', true)->count(),
                'non_philhealth' => $allHydrated->where('is_philhealth', false)->count(),
                'nbb' => $allHydrated->where('is_nbb', true)->count(),
                'is_paginated_all_time' => false,
            ];

            // Apply optional sub-filters uniformly
            $filtered = $allHydrated->filter(function ($item) use ($philhealthFilter, $wardFilter, $dispositionFilter, $search) {
                if ($philhealthFilter === 'philhealth' && !$item['is_philhealth']) {
                    return false;
                }
                if ($philhealthFilter === 'non_philhealth' && $item['is_philhealth']) {
                    return false;
                }
                if ($wardFilter !== '' && $wardFilter !== 'all' && $item['ward'] !== $wardFilter) {
                    return false;
                }
                if ($dispositionFilter !== '' && $dispositionFilter !== 'all' && $item['disposition'] !== $dispositionFilter) {
                    return false;
                }
                if ($search !== '') {
                    $term = mb_strtolower($search);
                    $haystack = mb_strtolower(implode(' ', [
                        $item['patient_name'],
                        $item['hpercode'],
                        $item['enccode'],
                        $item['ward'],
                        $item['service_type'],
                        $item['disposition'],
                    ]));
                    if (!str_contains($haystack, $term)) {
                        return false;
                    }
                }
                return true;
            })->values();

            $totalFiltered = $filtered->count();
            $lastPage = max(1, (int) ceil($totalFiltered / $perPage));
            $safePage = min($page, $lastPage);
            $pageRecords = $filtered->slice(($safePage - 1) * $perPage, $perPage)->values();

            return response()->json([
                'records' => $pageRecords,
                'summary' => $summary,
                'pagination' => [
                    'current_page' => $safePage,
                    'per_page' => $perPage,
                    'has_prev' => $safePage > 1,
                    'has_next' => $safePage < $lastPage,
                    'total' => $totalFiltered,
                    'last_page' => $lastPage,
                    'from' => $totalFiltered === 0 ? 0 : (($safePage - 1) * $perPage + 1),
                    'to' => $totalFiltered === 0 ? 0 : (($safePage - 1) * $perPage + $pageRecords->count()),
                ],
                'availableWards' => $availableWards,
                'availableDispositions' => $availableDispositions,
                'period' => $period,
                'syncedAt' => now('Asia/Manila')->format('M d, Y h:i:s A'),
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'Unable to query iHOMIS May Go Home records right now.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }
}
