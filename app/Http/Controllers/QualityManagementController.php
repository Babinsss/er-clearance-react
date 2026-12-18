<?php

namespace App\Http\Controllers;

use App\Models\ClearanceLog;
use App\Models\ClearanceTransaction;
use App\Models\Department;
use App\Models\QualityVariance;
use App\Models\User;
use App\Services\DepartmentOperatingHours;
use App\Services\DepartmentRoleResolver;
use App\Services\QualityAnalyticsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class QualityManagementController extends Controller
{
    public function __construct(
        private readonly QualityAnalyticsService $analyticsService,
    ) {
    }

    public static function canAccess(?User $user): bool
    {
        if (!$user) {
            return false;
        }

        return BillingController::isQualityManagement($user)
            || DepartmentRoleResolver::isAdmin($user->department);
    }

    private function authorizeAccess(Request $request): User
    {
        $user = $request->user();
        if (!self::canAccess($user)) {
            abort(403, 'Unauthorized access to Quality Management Office portal.');
        }

        return $user;
    }

    public function index(Request $request): InertiaResponse
    {
        $user = $this->authorizeAccess($request);
        $operatingHours = new DepartmentOperatingHours();

        $days = $this->sanitizeDays((int) $request->query('days', 30));
        $slaTarget = $this->sanitizeSla((int) $request->query('sla_target', 30), 30);
        $e2eSla = $this->sanitizeSla((int) $request->query('e2e_sla', 60), 60);
        $wardFilter = trim((string) $request->query('ward', 'all'));

        $overview = $this->analyticsService->buildOverviewAndScorecards(
            $days,
            $slaTarget,
            $e2eSla,
            $wardFilter,
            $operatingHours
        );

        $liveQueue = BillingController::buildLiveRoutedQueue();

        $wards = Department::where('category', 'Ward')
            ->orderBy('name')
            ->pluck('name')
            ->toArray();

        if (empty($wards)) {
            $wards = [
                'Emergency Room', 'Surgical Ward', 'Ortho Ward', 'OB Ward',
                'Outpatient', 'Male Medical Ward', 'Female Medical Ward',
                'Pedia Ward', 'Pay Ward', 'ICU', 'NICU',
            ];
        }

        return Inertia::render('Dashboard/QualityManagement', [
            'overview' => $overview,
            'routedPatients' => $liveQueue['routed']->values(),
            'wards' => $wards,
            'costCentersList' => BillingController::$costCenters,
            'varianceOptions' => [
                'categories' => QualityVariance::CATEGORIES,
                'severities' => QualityVariance::SEVERITIES,
                'statuses' => QualityVariance::STATUSES,
            ],
            'isQmoUser' => BillingController::isQualityManagement($user),
            'isAdminUser' => DepartmentRoleResolver::isAdmin($user->department),
        ]);
    }

    public function analytics(Request $request): JsonResponse
    {
        $this->authorizeAccess($request);

        $days = $this->sanitizeDays((int) $request->query('days', 30));
        $slaTarget = $this->sanitizeSla((int) $request->query('sla_target', 30), 30);
        $e2eSla = $this->sanitizeSla((int) $request->query('e2e_sla', 60), 60);
        $wardFilter = trim((string) $request->query('ward', 'all'));

        return response()->json(
            $this->analyticsService->buildOverviewAndScorecards(
                $days,
                $slaTarget,
                $e2eSla,
                $wardFilter
            )
        );
    }

    public function scorecardsCsv(Request $request): StreamedResponse
    {
        $this->authorizeAccess($request);

        $days = $this->sanitizeDays((int) $request->query('days', 30));
        $slaTarget = $this->sanitizeSla((int) $request->query('sla_target', 30), 30);
        $e2eSla = $this->sanitizeSla((int) $request->query('e2e_sla', 60), 60);
        $wardFilter = trim((string) $request->query('ward', 'all'));

        $data = $this->analyticsService->buildOverviewAndScorecards($days, $slaTarget, $e2eSla, $wardFilter);
        $filename = 'qmo-scorecards-' . now('Asia/Manila')->format('Y-m-d_Hi') . '.csv';

        return response()->streamDownload(function () use ($data, $days, $slaTarget) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ["RMPH Quality Management Scorecard ({$days}-Day Window, SLA Target: {$slaTarget}m)"]);
            fputcsv($out, []);
            fputcsv($out, [
                'Cost Center',
                'Total Cleared',
                'Measured Cleared',
                'Off-Hours Cleared',
                'Within SLA Count',
                'SLA Compliance %',
                'Median Turnaround',
                'Average Turnaround',
                'P90 Turnaround',
                'Max Turnaround',
                'Active Pending Now',
                'Trend vs Prior Period',
            ]);

            foreach ($data['costCenterScorecards'] as $row) {
                fputcsv($out, [
                    $row['department'],
                    $row['total_cleared'],
                    $row['measured_cleared'],
                    $row['off_hours_cleared'],
                    $row['sla_within_count'],
                    $row['sla_compliance_pct'] !== null ? $row['sla_compliance_pct'] . '%' : 'N/A',
                    $row['median_formatted'],
                    $row['avg_formatted'],
                    $row['p90_formatted'],
                    $row['max_formatted'],
                    $row['pending_now'],
                    ucfirst(str_replace('_', ' ', $row['trend'])),
                ]);
            }

            fputcsv($out, []);
            fputcsv($out, [
                'Originating Ward',
                'Total Routed',
                'Completed',
                'Cancelled',
                'Rerouted',
                'Completion Rate %',
                'Reroute Rate %',
                'Median Routing TAT',
                'P90 Routing TAT',
                'Median End-to-End TAT',
                'Median MGH-to-Routed Lag',
            ]);

            foreach ($data['wardScorecards'] as $w) {
                fputcsv($out, [
                    $w['ward'],
                    $w['total_routed'],
                    $w['completed_count'],
                    $w['cancelled_count'],
                    $w['rerouted_count'],
                    $w['completion_rate'] !== null ? $w['completion_rate'] . '%' : 'N/A',
                    $w['reroute_rate'] . '%',
                    $w['median_routing_formatted'],
                    $w['p90_routing_formatted'],
                    $w['median_e2e_formatted'],
                    $w['mgh_lag_median_formatted'],
                ]);
            }

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function auditFeed(Request $request): JsonResponse
    {
        $this->authorizeAccess($request);

        $eventType = trim((string) $request->query('event_type', 'all'));
        $allowedTypes = ['all', 'rerouted', 'cancelled', 'stalled', 'admin_override', 'off_hours_cac', 'discharge_slip_exception'];
        if (!in_array($eventType, $allowedTypes, true)) {
            $eventType = 'all';
        }

        $dateFrom = trim((string) $request->query('date_from', ''));
        $dateTo = trim((string) $request->query('date_to', ''));
        $search = trim((string) $request->query('search', ''));
        $stalledHours = max(1, min(168, (int) $request->query('stalled_hours', 2)));

        return response()->json(
            $this->analyticsService->buildAuditFeed($eventType, $dateFrom, $dateTo, $search, $stalledHours)
        );
    }

    public function archives(Request $request): JsonResponse
    {
        $this->authorizeAccess($request);

        $search = trim((string) $request->query('search', ''));
        $ward = trim((string) $request->query('ward', 'all'));
        $status = trim((string) $request->query('status', 'Archived'));
        $dateFrom = trim((string) $request->query('date_from', ''));
        $dateTo = trim((string) $request->query('date_to', ''));
        $randomSample = filter_var($request->query('random_sample', false), FILTER_VALIDATE_BOOLEAN);
        $sampleSize = max(5, min(50, (int) $request->query('sample_size', 10)));
        $perPage = (int) $request->query('per_page', 25);
        if (!in_array($perPage, [25, 50, 100], true)) {
            $perPage = 25;
        }

        $query = ClearanceTransaction::query();

        if ($status === 'completed') {
            $query->whereIn('overall_status', ['Cleared', 'Archived']);
        } elseif (in_array($status, ['Cleared', 'Archived'], true)) {
            $query->where('overall_status', $status);
        } else {
            $query->whereIn('overall_status', ['Cleared', 'Archived']);
        }

        if ($ward !== '' && strtolower($ward) !== 'all') {
            $query->whereRaw('LOWER(TRIM(room_ward)) = ?', [strtolower($ward)]);
        }
        if ($dateFrom !== '') {
            $query->whereDate('created_at', '>=', $dateFrom);
        }
        if ($dateTo !== '') {
            $query->whereDate('created_at', '<=', $dateTo);
        }
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('patient_name', 'like', "%{$search}%")
                    ->orWhere('hospital_number', 'like', "%{$search}%")
                    ->orWhere('enccode', 'like', "%{$search}%")
                    ->orWhere('encoded_by', 'like', "%{$search}%");
            });
        }

        if ($randomSample) {
            $rows = $query->inRandomOrder()->limit($sampleSize)->get();
            $pagination = [
                'current_page' => 1,
                'last_page' => 1,
                'per_page' => $sampleSize,
                'total' => $rows->count(),
                'from' => $rows->count() > 0 ? 1 : 0,
                'to' => $rows->count(),
            ];
        } else {
            $paginator = $query->orderByDesc('updated_at')->paginate($perPage);
            $rows = collect($paginator->items());
            $pagination = [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem() ?? 0,
                'to' => $paginator->lastItem() ?? 0,
            ];
        }

        $enccodes = $rows->pluck('enccode')->filter()->values()->all();
        $logsByEnccode = !empty($enccodes)
            ? ClearanceLog::whereIn('enccode', $enccodes)
                ->with('user:id,name')
                ->orderBy('created_at', 'asc')
                ->get()
                ->groupBy('enccode')
            : collect();

        $operatingHours = new DepartmentOperatingHours();

        $records = $rows->map(function ($tx) use ($logsByEnccode, $operatingHours) {
            $txLogs = $logsByEnccode->get($tx->enccode, collect());
            $reqDepts = BillingController::getRequiredDepartmentsForWard(
                $tx->room_ward,
                (bool) $tx->requires_or,
                (bool) $tx->requires_nicu,
                (bool) $tx->requires_hdu
            );

            $stations = [];
            $latestLogAt = null;
            foreach ($reqDepts as $deptName) {
                $matched = BillingController::matchDepartmentLog($deptName, $txLogs);
                if ($matched && $matched->created_at) {
                    if ($latestLogAt === null || $matched->created_at->gt($latestLogAt)) {
                        $latestLogAt = $matched->created_at;
                    }
                    $metrics = $tx->created_at
                        ? $operatingHours->calculateMetrics($deptName, $tx->created_at, $matched->created_at)
                        : null;
                    $stations[] = [
                        'department' => $deptName,
                        'status' => 'Cleared',
                        'cleared_by' => $matched->user->name ?? 'Staff',
                        'cleared_at_formatted' => $matched->created_at->timezone('Asia/Manila')->format('M d, h:i A'),
                        'duration_formatted' => $metrics ? BillingController::formatDuration($metrics['effective_seconds']) : '—',
                        'remarks' => $matched->remarks,
                    ];
                } else {
                    $stations[] = [
                        'department' => $deptName,
                        'status' => 'Pending',
                        'cleared_by' => null,
                        'cleared_at_formatted' => null,
                        'duration_formatted' => '—',
                        'remarks' => null,
                    ];
                }
            }

            $clearedAt = $tx->cleared_at ?? $latestLogAt;
            $printedAt = $tx->billing_received_at ?? ($tx->overall_status === 'Archived' ? $tx->updated_at : null);
            $routingSec = ($tx->created_at && $clearedAt) ? max(0, $clearedAt->getTimestamp() - $tx->created_at->getTimestamp()) : null;
            $e2eSec = ($tx->created_at && $printedAt) ? max(0, $printedAt->getTimestamp() - $tx->created_at->getTimestamp()) : null;

            return [
                'id' => $tx->id,
                'enccode' => $tx->enccode,
                'hospital_number' => $tx->hospital_number,
                'patient_name' => $tx->patient_name,
                'room_ward' => $tx->room_ward,
                'disposition' => $tx->disposition ?: 'Unspecified',
                'overall_status' => $tx->overall_status,
                'is_oecb' => (bool) $tx->is_oecb,
                'reroute_count' => (int) ($tx->reroute_count ?? 0),
                'encoded_by' => $tx->encoded_by ?: '—',
                'routed_at_formatted' => $tx->created_at?->timezone('Asia/Manila')->format('M d, Y h:i A') ?? '—',
                'cleared_at_formatted' => $clearedAt?->timezone('Asia/Manila')->format('M d, Y h:i A') ?? '—',
                'billing_printed_at_formatted' => $printedAt?->timezone('Asia/Manila')->format('M d, Y h:i A') ?? '—',
                'billing_printed_by' => $tx->billing_received_by ?: '—',
                'routing_turnaround_formatted' => $routingSec !== null ? BillingController::formatDuration($routingSec) : '—',
                'total_turnaround_formatted' => $e2eSec !== null ? BillingController::formatDuration($e2eSec) : '—',
                'stations' => $stations,
            ];
        })->values();

        return response()->json([
            'records' => $records,
            'pagination' => $pagination,
            'is_random_sample' => $randomSample,
        ]);
    }

    public function variancesIndex(Request $request): JsonResponse
    {
        $this->authorizeAccess($request);

        $status = trim((string) $request->query('status', 'all'));
        $severity = trim((string) $request->query('severity', 'all'));
        $category = trim((string) $request->query('category', 'all'));
        $search = trim((string) $request->query('search', ''));

        $query = QualityVariance::query()
            ->with(['creator:id,name', 'resolver:id,name'])
            ->orderByDesc('id');

        if ($status !== '' && $status !== 'all') {
            $query->where('status', $status);
        }
        if ($severity !== '' && $severity !== 'all') {
            $query->where('severity', $severity);
        }
        if ($category !== '' && $category !== 'all') {
            $query->where('category', $category);
        }
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('reference_code', 'like', "%{$search}%")
                    ->orWhere('patient_name', 'like', "%{$search}%")
                    ->orWhere('hospital_number', 'like', "%{$search}%")
                    ->orWhere('enccode', 'like', "%{$search}%")
                    ->orWhere('department', 'like', "%{$search}%")
                    ->orWhere('summary', 'like', "%{$search}%")
                    ->orWhere('assigned_to', 'like', "%{$search}%");
            });
        }

        $variances = $query->limit(250)->get()->map(fn (QualityVariance $v) => $this->formatVariance($v));

        $nowDate = now('Asia/Manila')->toDateString();
        $summary = [
            'total' => QualityVariance::count(),
            'open' => QualityVariance::where('status', 'Open')->count(),
            'under_review' => QualityVariance::where('status', 'Under Review')->count(),
            'resolved' => QualityVariance::whereIn('status', ['Resolved', 'Closed'])->count(),
            'overdue' => QualityVariance::whereIn('status', ['Open', 'Under Review'])
                ->whereNotNull('due_date')
                ->whereDate('due_date', '<', $nowDate)
                ->count(),
        ];

        return response()->json([
            'variances' => $variances,
            'summary' => $summary,
        ]);
    }

    public function storeVariance(Request $request): JsonResponse
    {
        $user = $this->authorizeAccess($request);

        $validated = $request->validate([
            'enccode' => 'nullable|string|max:120',
            'hospital_number' => 'nullable|string|max:64',
            'patient_name' => 'nullable|string|max:255',
            'room_ward' => 'nullable|string|max:120',
            'department' => 'nullable|string|max:120',
            'category' => ['required', 'string', Rule::in(QualityVariance::CATEGORIES)],
            'severity' => ['required', 'string', Rule::in(QualityVariance::SEVERITIES)],
            'status' => ['nullable', 'string', Rule::in(QualityVariance::STATUSES)],
            'summary' => 'required|string|max:255',
            'root_cause' => 'nullable|string|max:2000',
            'corrective_action' => 'nullable|string|max:2000',
            'assigned_to' => 'nullable|string|max:150',
            'due_date' => 'nullable|date',
            'resolution_notes' => 'nullable|string|max:2000',
        ]);

        $status = $validated['status'] ?? 'Open';
        $isResolved = in_array($status, ['Resolved', 'Closed'], true);

        $variance = QualityVariance::create([
            'reference_code' => QualityVariance::nextReferenceCode(),
            'enccode' => $validated['enccode'] ?? null,
            'hospital_number' => $validated['hospital_number'] ?? null,
            'patient_name' => $validated['patient_name'] ?? null,
            'room_ward' => $validated['room_ward'] ?? null,
            'department' => $validated['department'] ?? null,
            'category' => $validated['category'],
            'severity' => $validated['severity'],
            'status' => $status,
            'summary' => trim($validated['summary']),
            'root_cause' => $validated['root_cause'] ?? null,
            'corrective_action' => $validated['corrective_action'] ?? null,
            'assigned_to' => $validated['assigned_to'] ?? null,
            'due_date' => $validated['due_date'] ?? null,
            'resolution_notes' => $validated['resolution_notes'] ?? null,
            'created_by' => $user->id,
            'updated_by' => $user->id,
            'resolved_by' => $isResolved ? $user->id : null,
            'resolved_at' => $isResolved ? now() : null,
        ]);

        $variance->load(['creator:id,name', 'resolver:id,name']);

        return response()->json([
            'variance' => $this->formatVariance($variance),
        ], 201);
    }

    public function updateVariance(Request $request, QualityVariance $variance): JsonResponse
    {
        $user = $this->authorizeAccess($request);

        $validated = $request->validate([
            'department' => 'nullable|string|max:120',
            'category' => ['sometimes', 'required', 'string', Rule::in(QualityVariance::CATEGORIES)],
            'severity' => ['sometimes', 'required', 'string', Rule::in(QualityVariance::SEVERITIES)],
            'status' => ['sometimes', 'required', 'string', Rule::in(QualityVariance::STATUSES)],
            'summary' => 'sometimes|required|string|max:255',
            'root_cause' => 'nullable|string|max:2000',
            'corrective_action' => 'nullable|string|max:2000',
            'assigned_to' => 'nullable|string|max:150',
            'due_date' => 'nullable|date',
            'resolution_notes' => 'nullable|string|max:2000',
        ]);

        $newStatus = $validated['status'] ?? $variance->status;
        $wasResolved = in_array($variance->status, ['Resolved', 'Closed'], true);
        $isResolved = in_array($newStatus, ['Resolved', 'Closed'], true);

        $payload = array_merge($validated, [
            'updated_by' => $user->id,
        ]);

        if ($isResolved && !$wasResolved) {
            $payload['resolved_by'] = $user->id;
            $payload['resolved_at'] = now();
        } elseif (!$isResolved && $wasResolved) {
            $payload['resolved_by'] = null;
            $payload['resolved_at'] = null;
        }

        $variance->update($payload);
        $variance->load(['creator:id,name', 'resolver:id,name']);

        return response()->json([
            'variance' => $this->formatVariance($variance),
        ]);
    }

    public function destroyVariance(Request $request, QualityVariance $variance): JsonResponse
    {
        $this->authorizeAccess($request);
        $variance->delete();

        return response()->json(['deleted' => true]);
    }

    public function variancesCsv(Request $request): StreamedResponse
    {
        $this->authorizeAccess($request);

        $rows = QualityVariance::with(['creator:id,name', 'resolver:id,name'])
            ->orderByDesc('id')
            ->get();

        $filename = 'qmo-variances-capa-' . now('Asia/Manila')->format('Y-m-d_Hi') . '.csv';

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, [
                'Reference Code',
                'Status',
                'Severity',
                'Category',
                'Unit / Department',
                'Patient Name',
                'Hospital Number',
                'Encounter Code',
                'Summary',
                'Root Cause',
                'Corrective Action (CAPA)',
                'Assigned To',
                'Due Date',
                'Resolution Notes',
                'Logged By',
                'Created At',
                'Resolved By',
                'Resolved At',
            ]);

            foreach ($rows as $v) {
                fputcsv($out, [
                    $v->reference_code,
                    $v->status,
                    $v->severity,
                    $v->category,
                    $v->department ?? '',
                    $v->patient_name ?? '',
                    $v->hospital_number ?? '',
                    $v->enccode ?? '',
                    $v->summary,
                    $v->root_cause ?? '',
                    $v->corrective_action ?? '',
                    $v->assigned_to ?? '',
                    $v->due_date?->format('Y-m-d') ?? '',
                    $v->resolution_notes ?? '',
                    $v->creator?->name ?? '',
                    $v->created_at?->timezone('Asia/Manila')->format('Y-m-d H:i') ?? '',
                    $v->resolver?->name ?? '',
                    $v->resolved_at?->timezone('Asia/Manila')->format('Y-m-d H:i') ?? '',
                ]);
            }

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function formatVariance(QualityVariance $v): array
    {
        $nowDate = now('Asia/Manila')->toDateString();
        $isOpen = in_array($v->status, ['Open', 'Under Review'], true);
        $isOverdue = $isOpen && $v->due_date !== null && $v->due_date->format('Y-m-d') < $nowDate;

        return [
            'id' => $v->id,
            'reference_code' => $v->reference_code,
            'enccode' => $v->enccode,
            'hospital_number' => $v->hospital_number,
            'patient_name' => $v->patient_name,
            'room_ward' => $v->room_ward,
            'department' => $v->department,
            'category' => $v->category,
            'severity' => $v->severity,
            'status' => $v->status,
            'summary' => $v->summary,
            'root_cause' => $v->root_cause,
            'corrective_action' => $v->corrective_action,
            'assigned_to' => $v->assigned_to,
            'due_date' => $v->due_date?->format('Y-m-d'),
            'is_overdue' => $isOverdue,
            'resolution_notes' => $v->resolution_notes,
            'created_by_name' => $v->creator?->name ?? 'QMO Staff',
            'created_at_formatted' => $v->created_at?->timezone('Asia/Manila')->format('M d, Y h:i A') ?? '—',
            'resolved_by_name' => $v->resolver?->name,
            'resolved_at_formatted' => $v->resolved_at?->timezone('Asia/Manila')->format('M d, Y h:i A'),
        ];
    }

    private function sanitizeDays(int $days): int
    {
        return in_array($days, [7, 14, 30, 90], true) ? $days : 30;
    }

    private function sanitizeSla(int $minutes, int $fallback): int
    {
        return ($minutes >= 10 && $minutes <= 480) ? $minutes : $fallback;
    }
}
