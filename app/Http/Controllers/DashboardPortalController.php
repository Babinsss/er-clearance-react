<?php

namespace App\Http\Controllers;

use App\Models\ClearanceLog;
use App\Models\ClearancePendingRemark;
use App\Models\ClearanceTransaction;
use App\Services\DepartmentOperatingHours;
use App\Services\DepartmentRoleResolver;
use Illuminate\Http\Request;
use Inertia\Inertia;

class DashboardPortalController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();

        if (DepartmentRoleResolver::isAdmin($user->department)) {
            return redirect()->route('admin.index');
        }

        if (DepartmentRoleResolver::isSupervisor($user->department)) {
            return redirect()->route('supervisor.index');
        }

        if (BillingController::isQualityManagement($user)) {
            return app(QualityManagementController::class)->index($request);
        }

        if (DepartmentRoleResolver::isChiefOfHospital($user->department)) {
            return redirect()->route('coh.index');
        }

        if (DepartmentRoleResolver::isBillingDepartment($user->department)) {
            return app(BillingController::class)->index($request);
        }

        if (
            DepartmentRoleResolver::isCostCenter((string) $user->department)
            && !DepartmentRoleResolver::isHdu((string) $user->department)
        ) {
            return $this->buildCostCenterResponse($request, $user);
        }

        return $this->buildWardResponse($request, $user);
    }

    private function buildCostCenterResponse(Request $request, $user)
    {
        $myClearedLogs = ClearanceLog::where('department', $user->department)
            ->with('user:id,name')
            ->orderBy('created_at', 'desc')
            ->get()
            ->keyBy('enccode');

        $myClearedLogs = ClearanceController::syncStaleClearanceLogsForDepartment(
            $user->department,
            $myClearedLogs
        );

        $clearedEnccodes = $myClearedLogs->keys()->toArray();

        $activeQuery = ClearanceTransaction::whereNotIn('overall_status', ['Cleared', 'Cancelled', 'Archived'])
            ->whereNotIn('enccode', $clearedEnccodes);

        $completedQuery = ClearanceTransaction::where('overall_status', '!=', 'Cancelled')
            ->whereIn('enccode', $clearedEnccodes);

        $canonicalUserDept = BillingController::resolveCanonicalCostCenter($user->department) ?? $user->department;
        $deptUpper = strtoupper(trim((string) $user->department));
        $this->applyCostCenterWardScope($activeQuery, $completedQuery, $deptUpper);

        $activeTransactions = $activeQuery->orderBy('created_at', 'desc')
            ->get()
            ->filter(fn (ClearanceTransaction $txn) => $this->transactionRequiresCostCenter($txn, $canonicalUserDept))
            ->values();
        $activeEnccodes = $activeTransactions->pluck('enccode')->toArray();
        $pendingRemarksByEnccode = ClearancePendingRemark::whereIn('enccode', $activeEnccodes)
            ->with('user:id,name')
            ->get()
            ->groupBy('enccode');

        $operatingHours = new DepartmentOperatingHours();
        $now = now();
        $departmentSchedule = $operatingHours->getStatusAt($canonicalUserDept, $now);

        $pendingPatients = $activeTransactions->map(function ($txn) use ($pendingRemarksByEnccode, $canonicalUserDept, $operatingHours, $now) {
            $matchedRemark = BillingController::matchDepartmentRemark(
                $canonicalUserDept,
                $pendingRemarksByEnccode->get($txn->enccode, collect())
            );
            $effectiveWaitingSec = $operatingHours->calculateEffectiveSeconds($canonicalUserDept, $txn->created_at, $now);

            return [
                'enccode' => $txn->enccode,
                'hospital_number' => $txn->hospital_number,
                'name' => $txn->patient_name,
                'ward' => $txn->room_ward,
                'diagnosis' => $txn->diagnosis,
                'status' => $txn->overall_status,
                'reroute_count' => (int) ($txn->reroute_count ?? 0),
                'reroute_reason' => $txn->reroute_reason,
                'rerouted_by' => $txn->rerouted_by,
                'date' => $txn->created_at->toIso8601String(),
                'effective_waiting_seconds' => $effectiveWaitingSec,
                'effective_waiting_minutes' => (int) floor($effectiveWaitingSec / 60),
                'pending_remark' => $matchedRemark ? [
                    'remarks' => $matchedRemark->remarks,
                    'updated_by' => $matchedRemark->user->name ?? 'Staff',
                    'updated_at' => $matchedRemark->updated_at?->toIso8601String(),
                ] : null,
            ];
        });

        $completedTransactions = $completedQuery
            ->orderBy('updated_at', 'desc')
            ->get();

        $historyPatients = $completedTransactions->map(function ($txn) use ($myClearedLogs) {
            $log = $myClearedLogs[$txn->enccode];

            return [
                'enccode' => $txn->enccode,
                'hospital_number' => $txn->hospital_number,
                'name' => $txn->patient_name,
                'ward' => $txn->room_ward,
                'diagnosis' => $txn->diagnosis,
                'overall_status' => $txn->overall_status,
                'cleared_by' => $log->user->name ?? 'Staff',
                'clearance_remark' => $log->remarks,
                'cleared_day' => $log->created_at->timezone('Asia/Manila')->toDateString(),
                'cleared_date' => $log->created_at->toIso8601String(),
            ];
        });

        $routedWardTarget = null;
        if ($deptUpper === 'OR' || $deptUpper === 'OPERATING ROOM') {
            $routedWardTarget = 'Emergency Room';
        } elseif ($deptUpper === 'HDU' || $deptUpper === 'CKD' || str_contains($deptUpper, 'DIALYSIS')) {
            $routedWardTarget = 'Outpatient';
        }

        $wardRoutingPayload = [];
        if ($routedWardTarget !== null) {
            $wardSearch = $request->input('search');
            [$wardActiveQueue, $wardClearedQueue] = ClearanceController::getWardTrackerQueues($routedWardTarget);
            $wardLookup = ClearanceController::lookupPatientForRouting($wardSearch, $routedWardTarget);
            $wardRoutingPayload = [
                'routingTargetWard' => $routedWardTarget,
                'searchQuery' => $wardSearch ?? '',
                'routedPatient' => $wardLookup['patient'],
                'routedActiveQueue' => $wardActiveQueue,
                'routedClearedQueue' => $wardClearedQueue,
            ];
        }

        return Inertia::render('Dashboard/CostCenter', array_merge([
            'department' => $user->department,
            'departmentSchedule' => $departmentSchedule,
            'todayDate' => now('Asia/Manila')->toDateString(),
            'pendingPatients' => $pendingPatients,
            'historyPatients' => $historyPatients,
        ], $wardRoutingPayload));
    }

    private function applyCostCenterWardScope($activeQuery, $completedQuery, string $deptUpper): void
    {
        if ($deptUpper === 'OR' || $deptUpper === 'OPERATING ROOM') {
            $orWards = ['Surgical Ward', 'Surgical', 'Surgery', 'Ortho Ward', 'Ortho', 'Orthopedic'];
            foreach ([$activeQuery, $completedQuery] as $q) {
                $q->where(function ($sub) use ($orWards) {
                    $sub->where('requires_or', true);
                    foreach ($orWards as $w) {
                        $sub->orWhere('room_ward', 'like', "%{$w}%");
                    }
                });
            }
        } elseif ($deptUpper === 'NICU' || str_contains($deptUpper, 'NEONATAL')) {
            $activeQuery->where('requires_nicu', true);
            $completedQuery->where('requires_nicu', true);
        } elseif ($deptUpper === 'LR/DR' || $deptUpper === 'LR / DR' || $deptUpper === 'LR' || $deptUpper === 'DR' || $deptUpper === 'DELIVERY ROOM') {
            $lrWards = ['OB Ward', 'OB', 'Obstetrics', 'OB-GYN'];
            foreach ([$activeQuery, $completedQuery] as $q) {
                $q->where(function ($sub) use ($lrWards) {
                    foreach ($lrWards as $w) {
                        $sub->orWhere('room_ward', 'like', "%{$w}%");
                    }
                });
            }
        } elseif ($deptUpper === 'HDU' || $deptUpper === 'CKD' || str_contains($deptUpper, 'DIALYSIS')) {
            $hduWards = ['Outpatient', 'Outpatient Department', 'OPD', 'Hemodialysis Ward', 'Hemodialysis', 'Dialysis Unit', 'Dialysis'];
            foreach ([$activeQuery, $completedQuery] as $q) {
                $q->where(function ($sub) use ($hduWards) {
                    $sub->where('requires_hdu', true);
                    foreach ($hduWards as $w) {
                        $sub->orWhere('room_ward', 'like', "%{$w}%");
                    }
                });
            }
        } elseif (str_contains($deptUpper, 'CREDIT') || str_contains($deptUpper, 'COLLECT')) {
            // Match DepartmentRoleResolver::isErWard() / isOutpatientWard() without short '%ER%' substring wildcards
            // that falsely exclude admitted wards such as Veterans Ward.
            $excludedSubstrings = ['Emergency', 'Outpatient', 'OPD', 'Hemodialysis', 'Dialysis', 'HDU'];
            foreach ([$activeQuery, $completedQuery] as $q) {
                $q->where(function ($sub) use ($excludedSubstrings) {
                    $sub->whereNotNull('room_ward')
                        ->whereRaw("LOWER(TRIM(room_ward)) NOT IN ('emergency room', 'er')");
                    foreach ($excludedSubstrings as $w) {
                        $sub->where('room_ward', 'not like', "%{$w}%");
                    }
                });
            }
        }
    }

    /**
     * Confirm a transaction actually requires the station using the canonical routing rules.
     */
    private function transactionRequiresCostCenter(ClearanceTransaction $txn, string $canonicalDept): bool
    {
        $required = BillingController::getRequiredDepartmentsForWard(
            $txn->room_ward,
            (bool) $txn->requires_or,
            (bool) $txn->requires_nicu,
            (bool) $txn->requires_hdu
        );

        foreach ($required as $reqDept) {
            if (BillingController::departmentsMatch($reqDept, $canonicalDept)) {
                return true;
            }
        }

        return false;
    }

    private function buildWardResponse(Request $request, $user)
    {
        $search = $request->input('search');
        $stationDepartment = (string) ($user->department ?? '');
        $routingTargetWard = DepartmentRoleResolver::isHdu($stationDepartment)
            ? 'Outpatient'
            : $stationDepartment;

        [$activeQueue, $clearedQueue] = ClearanceController::getWardTrackerQueues($routingTargetWard);
        [$incomingClearancePending, $incomingClearanceHistory] = self::buildIncomingStationClearanceQueues($stationDepartment);
        $admittedPatients = ClearanceController::getAdmittedPatientsForWard($routingTargetWard);
        $isNicuStation = DepartmentRoleResolver::isNicu($stationDepartment);

        $lookup = ClearanceController::lookupPatientForRouting($search, $routingTargetWard);

        return Inertia::render('Dashboard/Ward', [
            'searchQuery' => $search ?? '',
            'routingTargetWard' => $routingTargetWard,
            'patient' => $lookup['patient'],
            'clearances' => $lookup['clearances'],
            'activeQueue' => $activeQueue,
            'clearedQueue' => $clearedQueue,
            'admittedPatients' => $admittedPatients,
            'incomingClearancePending' => $incomingClearancePending,
            'incomingClearanceHistory' => $incomingClearanceHistory,
            'incomingNicuPending' => $isNicuStation ? $incomingClearancePending : [],
            'incomingNicuHistory' => $isNicuStation ? $incomingClearanceHistory : [],
        ]);
    }

    public static function buildIncomingNicuQueues(string $department): array
    {
        return self::buildIncomingStationClearanceQueues($department);
    }

    public static function buildIncomingStationClearanceQueues(string $department): array
    {
        $canonicalDept = DepartmentRoleResolver::isNicu($department)
            ? 'NICU'
            : (DepartmentRoleResolver::isHdu($department) ? 'HDU' : null);

        if ($canonicalDept === null) {
            return [[], []];
        }

        $clearedLogs = ClearanceLog::orderBy('created_at', 'desc')
            ->get()
            ->filter(fn ($log) => BillingController::departmentsMatch($canonicalDept, (string) $log->department))
            ->unique('enccode')
            ->keyBy('enccode');

        $clearedLogs = ClearanceController::syncStaleClearanceLogsForDepartment(
            $canonicalDept,
            $clearedLogs
        );
        $clearedEnccodes = $clearedLogs->keys()->toArray();

        $applyScope = function ($query) use ($canonicalDept) {
            if ($canonicalDept === 'NICU') {
                $query->where(function ($sub) {
                    $sub->where('requires_nicu', true)
                        ->orWhere('room_ward', 'like', '%NICU%')
                        ->orWhere('room_ward', 'like', '%Neonatal%');
                });

                return;
            }

            $hduWards = ['Outpatient', 'Outpatient Department', 'OPD', 'Hemodialysis Ward', 'Hemodialysis', 'Dialysis Unit', 'Dialysis'];
            $query->where(function ($sub) use ($hduWards) {
                $sub->where('requires_hdu', true);
                foreach ($hduWards as $ward) {
                    $sub->orWhere('room_ward', 'like', "%{$ward}%");
                }
            });
        };

        $pendingTxnsQuery = ClearanceTransaction::whereNotIn('overall_status', ['Cleared', 'Cancelled', 'Archived'])
            ->whereNotIn('enccode', $clearedEnccodes)
            ->orderBy('created_at', 'desc');
        $applyScope($pendingTxnsQuery);
        $pendingTxns = $pendingTxnsQuery->get();

        $remarksByEnccode = ClearancePendingRemark::whereIn('enccode', $pendingTxns->pluck('enccode'))
            ->with('user:id,name')
            ->get()
            ->groupBy('enccode');

        $incomingPending = $pendingTxns
            ->map(function ($txn) use ($canonicalDept, $remarksByEnccode) {
                $matchedRemark = BillingController::matchDepartmentRemark(
                    $canonicalDept,
                    $remarksByEnccode->get($txn->enccode, collect())
                );

                return [
                    'enccode' => $txn->enccode,
                    'hospital_number' => $txn->hospital_number,
                    'name' => $txn->patient_name,
                    'ward' => $txn->room_ward,
                    'disposition' => $txn->disposition,
                    'diagnosis' => $txn->diagnosis,
                    'status' => $txn->overall_status,
                    'date' => $txn->created_at->toIso8601String(),
                    'pending_remark' => $matchedRemark ? [
                        'remarks' => $matchedRemark->remarks,
                        'updated_by' => $matchedRemark->user->name ?? 'Staff',
                        'updated_at' => $matchedRemark->updated_at?->toIso8601String(),
                    ] : null,
                ];
            })
            ->values();

        $historyQuery = ClearanceTransaction::where('overall_status', '!=', 'Cancelled')
            ->whereIn('enccode', $clearedEnccodes)
            ->orderBy('updated_at', 'desc')
            ->take(100);
        $applyScope($historyQuery);

        $incomingHistory = $historyQuery->get()
            ->map(fn ($txn) => [
                'enccode' => $txn->enccode,
                'hospital_number' => $txn->hospital_number,
                'name' => $txn->patient_name,
                'ward' => $txn->room_ward,
                'disposition' => $txn->disposition,
                'overall_status' => $txn->overall_status,
                'cleared_date' => $clearedLogs[$txn->enccode]->created_at->toIso8601String(),
            ])
            ->values();

        return [$incomingPending, $incomingHistory];
    }
}
