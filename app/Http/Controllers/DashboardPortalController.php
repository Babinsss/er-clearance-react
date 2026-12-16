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

        if (
            DepartmentRoleResolver::isBillingDepartment($user->department)
            || BillingController::isQualityManagement($user)
        ) {
            return app(BillingController::class)->index($request);
        }

        if (DepartmentRoleResolver::isCostCenter((string) $user->department)) {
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

        $deptUpper = strtoupper(trim((string) $user->department));
        $this->applyCostCenterWardScope($activeQuery, $completedQuery, $deptUpper);

        $activeTransactions = $activeQuery->orderBy('created_at', 'desc')->get();
        $activeEnccodes = $activeTransactions->pluck('enccode')->toArray();
        $pendingRemarksByEnccode = ClearancePendingRemark::whereIn('enccode', $activeEnccodes)
            ->with('user:id,name')
            ->get()
            ->groupBy('enccode');

        $canonicalUserDept = BillingController::resolveCanonicalCostCenter($user->department) ?? $user->department;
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
            $nonAdmittedWards = ['Emergency Room', 'ER', 'Emergency', 'Outpatient', 'OPD'];
            foreach ([$activeQuery, $completedQuery] as $q) {
                $q->where(function ($sub) use ($nonAdmittedWards) {
                    $sub->whereNotNull('room_ward');
                    foreach ($nonAdmittedWards as $w) {
                        $sub->where('room_ward', 'not like', "%{$w}%");
                    }
                });
            }
        }
    }

    private function buildWardResponse(Request $request, $user)
    {
        $search = $request->input('search');
        [$activeQueue, $clearedQueue] = ClearanceController::getWardTrackerQueues($user->department);
        [$incomingNicuPending, $incomingNicuHistory] = $this->buildIncomingNicuQueues((string) ($user->department ?? ''));

        $lookup = ClearanceController::lookupPatientForRouting($search, $user->department);

        return Inertia::render('Dashboard/Ward', [
            'searchQuery' => $search ?? '',
            'patient' => $lookup['patient'],
            'clearances' => $lookup['clearances'],
            'activeQueue' => $activeQueue,
            'clearedQueue' => $clearedQueue,
            'incomingNicuPending' => $incomingNicuPending,
            'incomingNicuHistory' => $incomingNicuHistory,
        ]);
    }

    private function buildIncomingNicuQueues(string $department): array
    {
        if (!DepartmentRoleResolver::isNicu($department)) {
            return [[], []];
        }

        $nicuClearedLogs = ClearanceLog::orderBy('created_at', 'desc')
            ->get()
            ->filter(fn ($log) => BillingController::departmentsMatch('NICU', (string) $log->department))
            ->unique('enccode')
            ->keyBy('enccode');

        $nicuClearedLogs = ClearanceController::syncStaleClearanceLogsForDepartment(
            'NICU',
            $nicuClearedLogs
        );
        $nicuClearedEnccodes = $nicuClearedLogs->keys()->toArray();

        $nicuPendingTxns = ClearanceTransaction::where('requires_nicu', true)
            ->where('room_ward', '!=', $department)
            ->whereNotIn('overall_status', ['Cleared', 'Cancelled', 'Archived'])
            ->whereNotIn('enccode', $nicuClearedEnccodes)
            ->orderBy('created_at', 'desc')
            ->get();

        $nicuRemarksByEnccode = ClearancePendingRemark::whereIn('enccode', $nicuPendingTxns->pluck('enccode'))
            ->with('user:id,name')
            ->get()
            ->groupBy('enccode');

        $incomingNicuPending = $nicuPendingTxns
            ->map(function ($txn) use ($nicuRemarksByEnccode) {
                $matchedRemark = BillingController::matchDepartmentRemark(
                    'NICU',
                    $nicuRemarksByEnccode->get($txn->enccode, collect())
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

        $incomingNicuHistory = ClearanceTransaction::where('requires_nicu', true)
            ->where('room_ward', '!=', $department)
            ->where('overall_status', '!=', 'Cancelled')
            ->whereIn('enccode', $nicuClearedEnccodes)
            ->orderBy('updated_at', 'desc')
            ->take(100)
            ->get()
            ->map(fn ($txn) => [
                'enccode' => $txn->enccode,
                'hospital_number' => $txn->hospital_number,
                'name' => $txn->patient_name,
                'ward' => $txn->room_ward,
                'disposition' => $txn->disposition,
                'overall_status' => $txn->overall_status,
                'cleared_date' => $nicuClearedLogs[$txn->enccode]->created_at->toIso8601String(),
            ])
            ->values();

        return [$incomingNicuPending, $incomingNicuHistory];
    }
}
