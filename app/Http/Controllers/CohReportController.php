<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\CohDischargedReportService;
use App\Services\DepartmentRoleResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CohReportController extends Controller
{
    public function __construct(
        private readonly CohDischargedReportService $reportService,
    ) {
    }

    public static function canAccess(?User $user): bool
    {
        if (!$user) {
            return false;
        }

        return DepartmentRoleResolver::isChiefOfHospital($user->department)
            || DepartmentRoleResolver::isAdmin($user->department);
    }

    private function authorizeAccess(Request $request): User
    {
        $user = $request->user();
        if (!self::canAccess($user)) {
            abort(403, 'Unauthorized access to Chief of Hospital II reports.');
        }

        return $user;
    }

    public function index(Request $request): InertiaResponse
    {
        $user = $this->authorizeAccess($request);
        $filters = $this->reportService->resolveFilters($request->query());

        try {
            $report = $this->reportService->buildReport($filters, true);
            $queryError = null;
        } catch (\Throwable $e) {
            $report = [
                'filters' => $filters,
                'range_label' => '',
                'records' => [],
                'summary' => [
                    'total' => 0,
                    'philhealth' => 0,
                    'non_philhealth' => 0,
                    'philhealth_pct' => 0.0,
                    'non_philhealth_pct' => 0.0,
                    'nbb' => 0,
                    'oecb' => 0,
                    'dispositions' => [],
                ],
                'filtered_summary' => [
                    'total' => 0,
                    'philhealth' => 0,
                    'non_philhealth' => 0,
                    'philhealth_pct' => 0.0,
                    'non_philhealth_pct' => 0.0,
                    'nbb' => 0,
                    'oecb' => 0,
                    'dispositions' => [],
                ],
                'ward_breakdown' => [],
                'available_wards' => [],
                'available_dispositions' => [],
                'pagination' => [
                    'current_page' => 1,
                    'per_page' => CohDischargedReportService::PER_PAGE,
                    'has_prev' => false,
                    'has_next' => false,
                    'total' => 0,
                    'last_page' => 1,
                    'from' => 0,
                    'to' => 0,
                ],
                'truncated_export' => false,
                'is_demo_active' => false,
                'synced_at' => now('Asia/Manila')->format('M d, Y h:i:s A'),
            ];
            $queryError = 'Unable to query iHOMIS discharged patient records right now.';
        }

        return Inertia::render('Dashboard/CohDischargedReport', [
            'initialReport' => $report,
            'initialError' => $queryError,
            'isAdminUser' => DepartmentRoleResolver::isAdmin($user->department),
        ]);
    }

    public function data(Request $request): JsonResponse
    {
        $this->authorizeAccess($request);
        $filters = $this->reportService->resolveFilters($request->query());
        $paginate = !$request->boolean('all');

        try {
            return response()->json($this->reportService->buildReport($filters, $paginate));
        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'Unable to query iHOMIS discharged patient records right now.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function printReport(Request $request): InertiaResponse
    {
        $user = $this->authorizeAccess($request);
        $filters = $this->reportService->resolveFilters($request->query());
        $report = $this->reportService->buildReport($filters, false);

        return Inertia::render('Coh/PrintDischargedReport', [
            'report' => $report,
            'generatedBy' => $user->name,
            'generatedDepartment' => $user->department,
        ]);
    }

    public function csv(Request $request): StreamedResponse
    {
        $this->authorizeAccess($request);
        $filters = $this->reportService->resolveFilters($request->query());
        $report = $this->reportService->buildReport($filters, false);

        $filename = 'coh-discharged-patients-' . $filters['date_from'] . '_to_' . $filters['date_to'] . '.csv';

        return response()->streamDownload(function () use ($report, $filters) {
            $out = fopen('php://output', 'w');
            // UTF-8 BOM for Excel compatibility
            fwrite($out, "\xEF\xBB\xBF");

            $summary = $report['filtered_summary'];
            fputcsv($out, ['ROXAS MEMORIAL PROVINCIAL HOSPITAL - CHIEF OF HOSPITAL II (COH II)']);
            fputcsv($out, ["Discharged Patients Report ({$report['range_label']})"]);
            fputcsv($out, [
                'PhilHealth Filter: ' . match ($filters['philhealth']) {
                    'philhealth' => 'PhilHealth Only',
                    'non_philhealth' => 'Non-PhilHealth Only',
                    default => 'All (PhilHealth & Non-PhilHealth)',
                },
                'Ward: ' . ($filters['ward'] === 'all' ? 'All Wards' : $filters['ward']),
                'Disposition: ' . ($filters['disposition'] === 'all' ? 'All Dispositions' : $filters['disposition']),
            ]);
            fputcsv($out, [
                "Total Discharged: {$summary['total']}",
                "PhilHealth: {$summary['philhealth']} ({$summary['philhealth_pct']}%)",
                "Non-PhilHealth: {$summary['non_philhealth']} ({$summary['non_philhealth_pct']}%)",
                "NBB: {$summary['nbb']}",
                "OECB: {$summary['oecb']}",
            ]);
            fputcsv($out, []);
            fputcsv($out, [
                '#',
                'Hospital No.',
                'Encounter Code',
                'Patient Name',
                'Ward',
                'Room / Bed',
                'Service Type',
                'Date Admitted',
                'Date Discharged',
                'LOS (Days)',
                'Disposition',
                'PhilHealth Status',
                'NBB',
                'OECB',
                'Clearance Status',
            ]);

            foreach ($report['records'] as $idx => $row) {
                fputcsv($out, [
                    $idx + 1,
                    $row['hpercode'],
                    $row['enccode'],
                    $row['patient_name'],
                    $row['ward'],
                    $row['room_bed'] !== '' ? $row['room_bed'] : '-',
                    $row['service_type'] !== '' ? $row['service_type'] : '-',
                    $row['admdate_formatted'],
                    $row['disdate_formatted'],
                    $row['length_of_stay_days'] ?? '-',
                    $row['disposition'],
                    $row['philhealth_label'],
                    $row['is_nbb'] ? 'Yes' : 'No',
                    $row['is_oecb'] ? 'Yes' : 'No',
                    $row['clearance_status'] ?? 'Not Routed',
                ]);
            }

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
