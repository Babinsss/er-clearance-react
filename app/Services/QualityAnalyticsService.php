<?php

namespace App\Services;

use App\Http\Controllers\BillingController;
use App\Models\ClearanceLog;
use App\Models\ClearancePendingRemark;
use App\Models\ClearanceRerouteHistory;
use App\Models\ClearanceTransaction;
use App\Models\DischargeSlipLog;
use App\Models\QualityVariance;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class QualityAnalyticsService
{
    private const TZ = 'Asia/Manila';

    public function buildOverviewAndScorecards(
        int $days = 30,
        int $slaTargetMinutes = 30,
        int $e2eSlaMinutes = 60,
        string $wardFilter = 'all',
        ?DepartmentOperatingHours $operatingHours = null
    ): array {
        $operatingHours ??= new DepartmentOperatingHours();
        $now = now(self::TZ);
        $currentStart = $now->copy()->subDays($days)->startOfDay();
        $prevStart = $currentStart->copy()->subDays($days);

        $txQuery = ClearanceTransaction::query()
            ->where('created_at', '>=', $prevStart);

        if ($wardFilter !== '' && strtolower($wardFilter) !== 'all') {
            $txQuery->whereRaw('LOWER(TRIM(room_ward)) = ?', [strtolower(trim($wardFilter))]);
        }

        $allPeriodTx = $txQuery->orderBy('created_at', 'asc')->get();

        $currentTx = $allPeriodTx->filter(fn ($tx) => $tx->created_at && $tx->created_at->gte($currentStart))->values();
        $previousTx = $allPeriodTx->filter(fn ($tx) => $tx->created_at && $tx->created_at->lt($currentStart))->values();

        $allEnccodes = $allPeriodTx->pluck('enccode')->filter()->unique()->values()->all();
        $logsByEnccode = !empty($allEnccodes)
            ? ClearanceLog::whereIn('enccode', $allEnccodes)
                ->with('user:id,name,department')
                ->orderBy('created_at', 'asc')
                ->get()
                ->groupBy('enccode')
            : collect();

        $currentEnccodes = $currentTx->pluck('enccode')->filter()->unique()->values()->all();
        $mghOrderedMap = $this->fetchMghOrderedAtSafe($currentEnccodes);

        $currentStats = $this->computePeriodMetrics(
            $currentTx,
            $logsByEnccode,
            $operatingHours,
            $slaTargetMinutes,
            $e2eSlaMinutes,
            $mghOrderedMap
        );
        $prevStats = $this->computePeriodMetrics(
            $previousTx,
            $logsByEnccode,
            $operatingHours,
            $slaTargetMinutes,
            $e2eSlaMinutes,
            []
        );

        // Current active queue & stalled cases (hospital-wide, filtered by ward if chosen)
        $activeQuery = ClearanceTransaction::where('overall_status', 'Routing in Progress');
        if ($wardFilter !== '' && strtolower($wardFilter) !== 'all') {
            $activeQuery->whereRaw('LOWER(TRIM(room_ward)) = ?', [strtolower(trim($wardFilter))]);
        }
        $activeTx = $activeQuery->orderBy('created_at', 'asc')->get();
        $activeEnccodes = $activeTx->pluck('enccode')->all();

        $activeLogs = !empty($activeEnccodes)
            ? ClearanceLog::whereIn('enccode', $activeEnccodes)->get()->groupBy('enccode')
            : collect();
        $activeRemarks = !empty($activeEnccodes)
            ? ClearancePendingRemark::whereIn('enccode', $activeEnccodes)
                ->with('user:id,name')
                ->get()
                ->groupBy('enccode')
            : collect();

        $pendingCountByDept = array_fill_keys(BillingController::$costCenters, 0);
        $remarkCountByDept = array_fill_keys(BillingController::$costCenters, 0);
        $stalledOver2h = 0;
        $stalledOver24h = 0;
        $stalledCases = [];

        foreach ($activeTx as $tx) {
            $elapsedSec = $tx->created_at ? max(0, $now->getTimestamp() - $tx->created_at->getTimestamp()) : 0;
            $elapsedMin = (int) floor($elapsedSec / 60);
            if ($elapsedMin >= 120) {
                $stalledOver2h++;
            }
            if ($elapsedMin >= 1440) {
                $stalledOver24h++;
            }

            $reqDepts = BillingController::getRequiredDepartmentsForWard(
                $tx->room_ward,
                (bool) $tx->requires_or,
                (bool) $tx->requires_nicu,
                (bool) $tx->requires_hdu
            );
            $txLogs = $activeLogs->get($tx->enccode, collect());
            $txRemarks = $activeRemarks->get($tx->enccode, collect());
            $pendingDepts = [];
            $remarkLabels = [];

            foreach ($reqDepts as $deptName) {
                $matchedLog = BillingController::matchDepartmentLog($deptName, $txLogs);
                if (!$matchedLog) {
                    $pendingCountByDept[$deptName] = ($pendingCountByDept[$deptName] ?? 0) + 1;
                    $pendingDepts[] = $deptName;
                    $matchedRemark = BillingController::matchDepartmentRemark($deptName, $txRemarks);
                    if ($matchedRemark && filled($matchedRemark->remarks)) {
                        $remarkCountByDept[$deptName] = ($remarkCountByDept[$deptName] ?? 0) + 1;
                        $remarkLabels[] = [
                            'department' => $deptName,
                            'remarks' => $matchedRemark->remarks,
                        ];
                    }
                }
            }

            if ($elapsedMin >= 60) {
                $stalledCases[] = [
                    'enccode' => $tx->enccode,
                    'hospital_number' => $tx->hospital_number,
                    'patient_name' => $tx->patient_name,
                    'room_ward' => $tx->room_ward,
                    'elapsed_minutes' => $elapsedMin,
                    'elapsed_formatted' => BillingController::formatDuration($elapsedSec),
                    'routed_at' => $tx->created_at?->timezone(self::TZ)->format('M d, Y h:i A'),
                    'pending_departments' => $pendingDepts,
                    'pending_remarks' => $remarkLabels,
                    'is_critical_stall' => $elapsedMin >= 1440,
                ];
            }
        }

        usort($stalledCases, fn ($a, $b) => $b['elapsed_minutes'] <=> $a['elapsed_minutes']);
        $stalledCases = array_slice($stalledCases, 0, 25);

        // Cost center scorecards with period-over-period delta
        $costCenterScorecards = [];
        foreach (BillingController::$costCenters as $cc) {
            $cur = $currentStats['cost_centers'][$cc];
            $prv = $prevStats['cost_centers'][$cc];

            $curMedianMin = $cur['median_seconds'] !== null ? (int) round($cur['median_seconds'] / 60) : null;
            $prvMedianMin = $prv['median_seconds'] !== null ? (int) round($prv['median_seconds'] / 60) : null;

            $trend = 'no_data';
            $deltaMinutes = null;
            if ($curMedianMin !== null && $prvMedianMin !== null) {
                $deltaMinutes = $curMedianMin - $prvMedianMin;
                if ($deltaMinutes <= -2) {
                    $trend = 'improved';
                } elseif ($deltaMinutes >= 2) {
                    $trend = 'regressed';
                } else {
                    $trend = 'stable';
                }
            }

            $costCenterScorecards[] = [
                'department' => $cc,
                'total_cleared' => $cur['total_cleared'],
                'measured_cleared' => $cur['measured_cleared'],
                'off_hours_cleared' => $cur['off_hours_cleared'],
                'sla_within_count' => $cur['sla_within_count'],
                'sla_compliance_pct' => $cur['sla_compliance_pct'],
                'avg_minutes' => $cur['avg_minutes'],
                'avg_formatted' => $cur['avg_formatted'],
                'median_minutes' => $curMedianMin,
                'median_formatted' => $cur['median_seconds'] !== null ? BillingController::formatDuration($cur['median_seconds']) : '—',
                'p90_minutes' => $cur['p90_seconds'] !== null ? (int) round($cur['p90_seconds'] / 60) : null,
                'p90_formatted' => $cur['p90_seconds'] !== null ? BillingController::formatDuration($cur['p90_seconds']) : '—',
                'max_formatted' => $cur['max_seconds'] > 0 ? BillingController::formatDuration($cur['max_seconds']) : '—',
                'pending_now' => $pendingCountByDept[$cc] ?? 0,
                'active_remarks_now' => $remarkCountByDept[$cc] ?? 0,
                'prev_median_minutes' => $prvMedianMin,
                'prev_sla_compliance_pct' => $prv['sla_compliance_pct'],
                'delta_minutes' => $deltaMinutes,
                'trend' => $trend,
            ];
        }

        // Root-cause analysis combining active pending remarks & preserved ClearanceLog remarks in period
        $rootCauseAnalysis = $this->buildRootCauseAnalysis($currentTx, $logsByEnccode, $activeRemarks);

        // Daily trend series
        $dailyTrend = $this->buildDailyTrend($currentTx, $days, $slaTargetMinutes, $e2eSlaMinutes);

        // Open CAPA variance count
        $varianceCounts = Schema::hasTable('quality_variances')
            ? [
                'open' => QualityVariance::where('status', 'Open')->count(),
                'under_review' => QualityVariance::where('status', 'Under Review')->count(),
                'overdue' => QualityVariance::whereIn('status', ['Open', 'Under Review'])
                    ->whereNotNull('due_date')
                    ->whereDate('due_date', '<', $now->toDateString())
                    ->count(),
                'resolved_30d' => QualityVariance::whereIn('status', ['Resolved', 'Closed'])
                    ->where('resolved_at', '>=', $now->copy()->subDays(30))
                    ->count(),
            ]
            : ['open' => 0, 'under_review' => 0, 'overdue' => 0, 'resolved_30d' => 0];

        return [
            'filters' => [
                'days' => $days,
                'sla_target_minutes' => $slaTargetMinutes,
                'e2e_sla_minutes' => $e2eSlaMinutes,
                'ward' => $wardFilter !== '' ? $wardFilter : 'all',
            ],
            'kpis' => array_merge($currentStats['kpis'], [
                'active_routing_count' => $activeTx->count(),
                'stalled_over_2h' => $stalledOver2h,
                'stalled_over_24h' => $stalledOver24h,
                'prev_cost_center_sla_rate' => $prevStats['kpis']['cost_center_sla_rate'],
                'prev_e2e_sla_rate' => $prevStats['kpis']['end_to_end_sla_rate'],
                'prev_routing_median_seconds' => $prevStats['kpis']['routing_tat']['median_seconds'],
                'variances' => $varianceCounts,
            ]),
            'stageTiming' => $currentStats['stage_timing'],
            'breakdowns' => $currentStats['breakdowns'],
            'costCenterScorecards' => $costCenterScorecards,
            'wardScorecards' => $currentStats['ward_scorecards'],
            'rootCauseAnalysis' => $rootCauseAnalysis,
            'stalledCases' => $stalledCases,
            'dailyTrend' => $dailyTrend,
        ];
    }

    private function computePeriodMetrics(
        Collection $transactions,
        Collection $logsByEnccode,
        DepartmentOperatingHours $operatingHours,
        int $slaTargetMinutes,
        int $e2eSlaMinutes,
        array $mghOrderedMap
    ): array {
        $slaTargetSec = $slaTargetMinutes * 60;
        $e2eSlaSec = $e2eSlaMinutes * 60;

        $totalRouted = $transactions->count();
        $completedCount = 0;
        $archivedCount = 0;
        $cancelledCount = 0;
        $reroutedCount = 0;

        $routingSecondsList = [];
        $billingHandoffSecondsList = [];
        $e2eSecondsList = [];
        $mghLagSecondsList = [];

        $e2eWithinSla = 0;
        $e2eMeasured = 0;

        $ccData = [];
        foreach (BillingController::$costCenters as $cc) {
            $ccData[$cc] = [
                'total_cleared' => 0,
                'measured_cleared' => 0,
                'off_hours_cleared' => 0,
                'sla_within_count' => 0,
                'seconds' => [],
            ];
        }

        $shiftBuckets = [
            'morning' => ['label' => 'Morning (06:00–13:59)', 'count' => 0, 'routing_seconds' => []],
            'afternoon' => ['label' => 'Afternoon (14:00–21:59)', 'count' => 0, 'routing_seconds' => []],
            'night' => ['label' => 'Night / Off-Hours (22:00–05:59)', 'count' => 0, 'routing_seconds' => []],
        ];
        $dayTypeBuckets = [
            'weekday' => ['label' => 'Regular Weekday', 'count' => 0, 'routing_seconds' => []],
            'weekend_holiday' => ['label' => 'Weekend / Holiday', 'count' => 0, 'routing_seconds' => []],
        ];
        $streamBuckets = [
            'er' => ['label' => 'Emergency Room', 'count' => 0, 'routing_seconds' => [], 'e2e_seconds' => []],
            'admitted' => ['label' => 'Admitted Wards', 'count' => 0, 'routing_seconds' => [], 'e2e_seconds' => []],
            'outpatient' => ['label' => 'Outpatient / HDU', 'count' => 0, 'routing_seconds' => [], 'e2e_seconds' => []],
        ];

        $wardMap = [];

        foreach ($transactions as $tx) {
            $wardName = trim((string) ($tx->room_ward ?: 'Unspecified'));
            if (!isset($wardMap[$wardName])) {
                $wardMap[$wardName] = [
                    'ward' => $wardName,
                    'total_routed' => 0,
                    'completed_count' => 0,
                    'cancelled_count' => 0,
                    'rerouted_count' => 0,
                    'routing_seconds' => [],
                    'e2e_seconds' => [],
                    'mgh_lag_seconds' => [],
                ];
            }
            $wardMap[$wardName]['total_routed']++;

            if ($tx->overall_status === 'Cancelled') {
                $cancelledCount++;
                $wardMap[$wardName]['cancelled_count']++;
            }
            if (in_array($tx->overall_status, ['Cleared', 'Archived'], true)) {
                $completedCount++;
                $wardMap[$wardName]['completed_count']++;
            }
            if ($tx->overall_status === 'Archived') {
                $archivedCount++;
            }
            if ((int) ($tx->reroute_count ?? 0) > 0) {
                $reroutedCount++;
                $wardMap[$wardName]['rerouted_count']++;
            }

            $txLogs = $logsByEnccode->get($tx->enccode, collect());
            $latestLogAt = null;
            foreach ($txLogs as $log) {
                if ($log->created_at && ($latestLogAt === null || $log->created_at->gt($latestLogAt))) {
                    $latestLogAt = $log->created_at;
                }
                if ($tx->overall_status === 'Cancelled' || !$tx->created_at || !$log->created_at) {
                    continue;
                }
                $canonical = BillingController::resolveCanonicalCostCenter((string) $log->department);
                if (!$canonical || !isset($ccData[$canonical])) {
                    continue;
                }

                $metrics = $operatingHours->calculateMetrics($canonical, $tx->created_at, $log->created_at);
                $sec = $metrics['effective_seconds'];
                $isOffHoursZero = $metrics['off_hours_cleared'] && $sec === 0;

                $ccData[$canonical]['total_cleared']++;
                if ($isOffHoursZero) {
                    $ccData[$canonical]['off_hours_cleared']++;
                } else {
                    $ccData[$canonical]['measured_cleared']++;
                    $ccData[$canonical]['seconds'][] = $sec;
                    if ($sec <= $slaTargetSec) {
                        $ccData[$canonical]['sla_within_count']++;
                    }
                }
            }

            if ($tx->overall_status === 'Cancelled' || !$tx->created_at) {
                continue;
            }

            $localCreated = $tx->created_at->copy()->timezone(self::TZ);
            $hour = (int) $localCreated->format('G');
            $shiftKey = ($hour >= 6 && $hour < 14) ? 'morning' : (($hour >= 14 && $hour < 22) ? 'afternoon' : 'night');
            $shiftBuckets[$shiftKey]['count']++;

            $isWeekendOrHoliday = $localCreated->isWeekend() || $operatingHours->isHolidayAt($localCreated);
            $dayKey = $isWeekendOrHoliday ? 'weekend_holiday' : 'weekday';
            $dayTypeBuckets[$dayKey]['count']++;

            $streamKey = DepartmentRoleResolver::isErWard($wardName)
                ? 'er'
                : (DepartmentRoleResolver::isOutpatientWard($wardName) ? 'outpatient' : 'admitted');
            $streamBuckets[$streamKey]['count']++;

            // MGH Order -> Clearance Routed lag
            if (isset($mghOrderedMap[$tx->enccode])) {
                try {
                    $mghAt = Carbon::parse($mghOrderedMap[$tx->enccode], self::TZ);
                    $lagSec = $tx->created_at->getTimestamp() - $mghAt->getTimestamp();
                    if ($lagSec >= 0 && $lagSec <= 604800) {
                        $mghLagSecondsList[] = $lagSec;
                        $wardMap[$wardName]['mgh_lag_seconds'][] = $lagSec;
                    }
                } catch (\Throwable) {
                }
            }

            $clearedAt = $tx->cleared_at
                ?? (in_array($tx->overall_status, ['Cleared', 'Archived'], true) ? $latestLogAt : null);

            if ($clearedAt) {
                $routingSec = max(0, $clearedAt->getTimestamp() - $tx->created_at->getTimestamp());
                $routingSecondsList[] = $routingSec;
                $wardMap[$wardName]['routing_seconds'][] = $routingSec;
                $shiftBuckets[$shiftKey]['routing_seconds'][] = $routingSec;
                $dayTypeBuckets[$dayKey]['routing_seconds'][] = $routingSec;
                $streamBuckets[$streamKey]['routing_seconds'][] = $routingSec;
            }

            $billingPrintedAt = $tx->billing_received_at
                ?? ($tx->overall_status === 'Archived' ? $tx->updated_at : null);

            if ($clearedAt && $billingPrintedAt) {
                $handoffSec = max(0, $billingPrintedAt->getTimestamp() - $clearedAt->getTimestamp());
                $billingHandoffSecondsList[] = $handoffSec;
            }

            if ($billingPrintedAt) {
                $e2eSec = max(0, $billingPrintedAt->getTimestamp() - $tx->created_at->getTimestamp());
                $e2eSecondsList[] = $e2eSec;
                $wardMap[$wardName]['e2e_seconds'][] = $e2eSec;
                $streamBuckets[$streamKey]['e2e_seconds'][] = $e2eSec;
                $e2eMeasured++;
                if ($e2eSec <= $e2eSlaSec) {
                    $e2eWithinSla++;
                }
            }
        }

        // Summarize cost centers
        $ccMeasuredTotal = 0;
        $ccSlaWithinTotal = 0;
        $ccSummary = [];

        foreach ($ccData as $cc => $row) {
            $secs = $row['seconds'];
            sort($secs);
            $count = count($secs);
            $avgSec = $count > 0 ? (int) round(array_sum($secs) / $count) : 0;
            $medianSec = self::percentile($secs, 0.50);
            $p90Sec = self::percentile($secs, 0.90);
            $maxSec = $count > 0 ? max($secs) : 0;

            $ccMeasuredTotal += $row['measured_cleared'];
            $ccSlaWithinTotal += $row['sla_within_count'];

            $ccSummary[$cc] = [
                'total_cleared' => $row['total_cleared'],
                'measured_cleared' => $row['measured_cleared'],
                'off_hours_cleared' => $row['off_hours_cleared'],
                'sla_within_count' => $row['sla_within_count'],
                'sla_compliance_pct' => $row['measured_cleared'] > 0
                    ? round(($row['sla_within_count'] / $row['measured_cleared']) * 100, 1)
                    : null,
                'avg_minutes' => (int) round($avgSec / 60),
                'avg_formatted' => $count > 0 ? BillingController::formatDuration($avgSec) : '—',
                'median_seconds' => $medianSec,
                'p90_seconds' => $p90Sec,
                'max_seconds' => $maxSec,
            ];
        }

        $nonCancelled = max(0, $totalRouted - $cancelledCount);
        $completionRate = $nonCancelled > 0 ? round(($completedCount / $nonCancelled) * 100, 1) : null;
        $ccSlaRate = $ccMeasuredTotal > 0 ? round(($ccSlaWithinTotal / $ccMeasuredTotal) * 100, 1) : null;
        $e2eSlaRate = $e2eMeasured > 0 ? round(($e2eWithinSla / $e2eMeasured) * 100, 1) : null;

        $routingSummary = self::summarizeDurations($routingSecondsList);
        $handoffSummary = self::summarizeDurations($billingHandoffSecondsList);
        $e2eSummary = self::summarizeDurations($e2eSecondsList);
        $mghSummary = self::summarizeDurations($mghLagSecondsList);

        // Ward scorecards
        $wardScorecards = [];
        foreach ($wardMap as $ward => $w) {
            $wNonCancelled = max(0, $w['total_routed'] - $w['cancelled_count']);
            $rStat = self::summarizeDurations($w['routing_seconds']);
            $eStat = self::summarizeDurations($w['e2e_seconds']);
            $mStat = self::summarizeDurations($w['mgh_lag_seconds']);

            $wardScorecards[] = [
                'ward' => $ward,
                'total_routed' => $w['total_routed'],
                'completed_count' => $w['completed_count'],
                'cancelled_count' => $w['cancelled_count'],
                'rerouted_count' => $w['rerouted_count'],
                'completion_rate' => $wNonCancelled > 0 ? round(($w['completed_count'] / $wNonCancelled) * 100, 1) : null,
                'reroute_rate' => $w['total_routed'] > 0 ? round(($w['rerouted_count'] / $w['total_routed']) * 100, 1) : 0,
                'median_routing_minutes' => $rStat['median_seconds'] !== null ? (int) round($rStat['median_seconds'] / 60) : null,
                'median_routing_formatted' => $rStat['median_formatted'],
                'p90_routing_formatted' => $rStat['p90_formatted'],
                'median_e2e_formatted' => $eStat['median_formatted'],
                'mgh_lag_median_formatted' => $mStat['median_formatted'],
            ];
        }
        usort($wardScorecards, fn ($a, $b) => $b['total_routed'] <=> $a['total_routed']);

        $formatBuckets = function (array $buckets, bool $includeE2e = false) {
            $out = [];
            foreach ($buckets as $key => $b) {
                $rStat = self::summarizeDurations($b['routing_seconds']);
                $item = [
                    'key' => $key,
                    'label' => $b['label'],
                    'count' => $b['count'],
                    'median_routing_formatted' => $rStat['median_formatted'],
                    'p90_routing_formatted' => $rStat['p90_formatted'],
                    'avg_routing_formatted' => $rStat['avg_formatted'],
                ];
                if ($includeE2e) {
                    $eStat = self::summarizeDurations($b['e2e_seconds'] ?? []);
                    $item['median_e2e_formatted'] = $eStat['median_formatted'];
                }
                $out[] = $item;
            }
            return $out;
        };

        return [
            'kpis' => [
                'total_routed' => $totalRouted,
                'completed_count' => $completedCount,
                'archived_count' => $archivedCount,
                'cancelled_count' => $cancelledCount,
                'rerouted_count' => $reroutedCount,
                'completion_rate' => $completionRate,
                'cost_center_sla_rate' => $ccSlaRate,
                'cost_center_sla_measured' => $ccMeasuredTotal,
                'end_to_end_sla_rate' => $e2eSlaRate,
                'end_to_end_sla_measured' => $e2eMeasured,
                'routing_tat' => $routingSummary,
                'billing_handoff_tat' => $handoffSummary,
                'end_to_end_tat' => $e2eSummary,
                'mgh_to_routed_tat' => $mghSummary,
            ],
            'stage_timing' => [
                [
                    'stage' => 'MGH Order to Ward Routing',
                    'subtitle' => 'iHOMIS DISCH order to clearance initiation',
                    'count' => $mghSummary['count'],
                    'median_seconds' => $mghSummary['median_seconds'],
                    'median_formatted' => $mghSummary['median_formatted'],
                    'p90_formatted' => $mghSummary['p90_formatted'],
                    'avg_formatted' => $mghSummary['avg_formatted'],
                ],
                [
                    'stage' => 'Ward Routing to All Clear',
                    'subtitle' => 'Cost center sign-off cycle',
                    'count' => $routingSummary['count'],
                    'median_seconds' => $routingSummary['median_seconds'],
                    'median_formatted' => $routingSummary['median_formatted'],
                    'p90_formatted' => $routingSummary['p90_formatted'],
                    'avg_formatted' => $routingSummary['avg_formatted'],
                ],
                [
                    'stage' => 'Cleared to Billing F07 Print',
                    'subtitle' => 'Billing & Claims handoff & archive',
                    'count' => $handoffSummary['count'],
                    'median_seconds' => $handoffSummary['median_seconds'],
                    'median_formatted' => $handoffSummary['median_formatted'],
                    'p90_formatted' => $handoffSummary['p90_formatted'],
                    'avg_formatted' => $handoffSummary['avg_formatted'],
                ],
            ],
            'breakdowns' => [
                'by_shift' => $formatBuckets($shiftBuckets),
                'by_day_type' => $formatBuckets($dayTypeBuckets),
                'by_stream' => $formatBuckets($streamBuckets, true),
            ],
            'cost_centers' => $ccSummary,
            'ward_scorecards' => $wardScorecards,
        ];
    }

    private function buildRootCauseAnalysis(
        Collection $transactions,
        Collection $logsByEnccode,
        Collection $activeRemarks
    ): array {
        $categories = [
            'Pending Lab / Imaging' => ['keywords' => ['lab', 'x-ray', 'xray', 'ct', 'ultrasound', 'rad', 'result', 'specimen', 'ecg', 'abg', 'cbc'], 'count' => 0, 'departments' => [], 'samples' => []],
            'Promissory / Credit / NBB' => ['keywords' => ['promissory', 'pn', 'grantor', 'nbb', 'credit', 'guarantee', 'gl', 'balance', 'malasakit', 'social'], 'count' => 0, 'departments' => [], 'samples' => []],
            'Billing / Charges / Account' => ['keywords' => ['charge', 'bill', 'soa', 'philhealth', 'claim', 'cf', 'case rate', 'unposted', 'encode'], 'count' => 0, 'departments' => [], 'samples' => []],
            'Pharmacy / Medication' => ['keywords' => ['pharm', 'med', 'return', 'rx', 'drug', 'supply', 'csr', 'oxygen', 'gauze'], 'count' => 0, 'departments' => [], 'samples' => []],
            'OR / Procedure / Supplies' => ['keywords' => ['or', 'lr', 'dr', 'hdu', 'dialysis', 'procedure', 'implant', 'kit'], 'count' => 0, 'departments' => [], 'samples' => []],
            'Chart / Physician Order' => ['keywords' => ['chart', 'doctor', 'md', 'order', 'sign', 'mgh', 'abstract', 'cf4', 'record'], 'count' => 0, 'departments' => [], 'samples' => []],
            'Other / Uncategorized' => ['keywords' => [], 'count' => 0, 'departments' => [], 'samples' => []],
        ];

        $classify = function (string $text, string $dept) use (&$categories) {
            $lower = strtolower(trim($text));
            $matchedCat = 'Other / Uncategorized';
            foreach ($categories as $catName => $meta) {
                if ($catName === 'Other / Uncategorized') {
                    continue;
                }
                foreach ($meta['keywords'] as $kw) {
                    if (str_contains($lower, $kw)) {
                        $matchedCat = $catName;
                        break 2;
                    }
                }
            }

            $categories[$matchedCat]['count']++;
            $categories[$matchedCat]['departments'][$dept] = ($categories[$matchedCat]['departments'][$dept] ?? 0) + 1;
            if (count($categories[$matchedCat]['samples']) < 3 && !in_array($text, $categories[$matchedCat]['samples'], true)) {
                $categories[$matchedCat]['samples'][] = $text;
            }
        };

        $totalRemarks = 0;

        foreach ($activeRemarks as $remarksGroup) {
            foreach ($remarksGroup as $r) {
                $txt = trim((string) $r->remarks);
                if ($txt === '') {
                    continue;
                }
                $totalRemarks++;
                $dept = BillingController::resolveCanonicalCostCenter((string) $r->department) ?? (string) $r->department;
                $classify($txt, $dept);
            }
        }

        foreach ($transactions as $tx) {
            $txLogs = $logsByEnccode->get($tx->enccode, collect());
            foreach ($txLogs as $log) {
                $txt = trim((string) ($log->remarks ?? ''));
                if ($txt === '') {
                    continue;
                }
                $totalRemarks++;
                $dept = BillingController::resolveCanonicalCostCenter((string) $log->department) ?? (string) $log->department;
                $classify($txt, $dept);
            }
        }

        $items = [];
        foreach ($categories as $catName => $meta) {
            if ($meta['count'] === 0) {
                continue;
            }
            arsort($meta['departments']);
            $topDepts = array_slice(array_keys($meta['departments']), 0, 3);
            $items[] = [
                'category' => $catName,
                'count' => $meta['count'],
                'percentage' => $totalRemarks > 0 ? round(($meta['count'] / $totalRemarks) * 100, 1) : 0,
                'top_departments' => $topDepts,
                'samples' => $meta['samples'],
            ];
        }
        usort($items, fn ($a, $b) => $b['count'] <=> $a['count']);

        return [
            'total_remarks' => $totalRemarks,
            'categories' => $items,
        ];
    }

    private function buildDailyTrend(
        Collection $transactions,
        int $days,
        int $slaTargetMinutes,
        int $e2eSlaMinutes
    ): array {
        $now = now(self::TZ);
        $bucketCount = min($days, 30);
        $startDate = $now->copy()->subDays($bucketCount - 1)->startOfDay();
        $slaTargetSec = $slaTargetMinutes * 60;
        $e2eTargetSec = $e2eSlaMinutes * 60;

        $buckets = [];
        for ($i = 0; $i < $bucketCount; $i++) {
            $d = $startDate->copy()->addDays($i);
            $key = $d->format('Y-m-d');
            $buckets[$key] = [
                'date' => $key,
                'label' => $d->format('M d'),
                'routed' => 0,
                'completed' => 0,
                'cancelled' => 0,
                'routing_seconds' => [],
                'routing_within_sla' => 0,
                'e2e_measured' => 0,
                'e2e_within_sla' => 0,
            ];
        }

        foreach ($transactions as $tx) {
            if (!$tx->created_at) {
                continue;
            }
            $key = $tx->created_at->copy()->timezone(self::TZ)->format('Y-m-d');
            if (!isset($buckets[$key])) {
                continue;
            }

            $buckets[$key]['routed']++;
            if ($tx->overall_status === 'Cancelled') {
                $buckets[$key]['cancelled']++;
                continue;
            }
            if (in_array($tx->overall_status, ['Cleared', 'Archived'], true)) {
                $buckets[$key]['completed']++;
            }
            if ($tx->cleared_at) {
                $sec = max(0, $tx->cleared_at->getTimestamp() - $tx->created_at->getTimestamp());
                $buckets[$key]['routing_seconds'][] = $sec;
                if ($sec <= $slaTargetSec) {
                    $buckets[$key]['routing_within_sla']++;
                }
            }
            $printedAt = $tx->billing_received_at ?? ($tx->overall_status === 'Archived' ? $tx->updated_at : null);
            if ($printedAt) {
                $e2eSec = max(0, $printedAt->getTimestamp() - $tx->created_at->getTimestamp());
                $buckets[$key]['e2e_measured']++;
                if ($e2eSec <= $e2eTargetSec) {
                    $buckets[$key]['e2e_within_sla']++;
                }
            }
        }

        $series = [];
        foreach ($buckets as $b) {
            $rCount = count($b['routing_seconds']);
            sort($b['routing_seconds']);
            $medSec = self::percentile($b['routing_seconds'], 0.50);
            $series[] = [
                'date' => $b['date'],
                'label' => $b['label'],
                'routed' => $b['routed'],
                'completed' => $b['completed'],
                'cancelled' => $b['cancelled'],
                'median_routing_minutes' => $medSec !== null ? (int) round($medSec / 60) : null,
                'routing_sla_pct' => $rCount > 0 ? round(($b['routing_within_sla'] / $rCount) * 100, 1) : null,
                'e2e_sla_pct' => $b['e2e_measured'] > 0 ? round(($b['e2e_within_sla'] / $b['e2e_measured']) * 100, 1) : null,
            ];
        }

        return $series;
    }

    /**
     * Build unified audit & exception feed from existing clinical/billing logs.
     */
    public function buildAuditFeed(
        string $eventType = 'all',
        string $dateFrom = '',
        string $dateTo = '',
        string $search = '',
        int $stalledHours = 2
    ): array {
        $events = [];
        $now = now(self::TZ);

        $matchesDate = function (?Carbon $dt) use ($dateFrom, $dateTo): bool {
            if (!$dt) {
                return true;
            }
            $localDate = $dt->copy()->timezone(self::TZ)->format('Y-m-d');
            if ($dateFrom !== '' && $localDate < $dateFrom) {
                return false;
            }
            if ($dateTo !== '' && $localDate > $dateTo) {
                return false;
            }
            return true;
        };

        // 1. Reroutes
        if ($eventType === 'all' || $eventType === 'rerouted') {
            $reroutes = ClearanceRerouteHistory::with('transaction:enccode,hospital_number,patient_name,room_ward,overall_status')
                ->orderByDesc('created_at')
                ->limit(150)
                ->get();

            foreach ($reroutes as $r) {
                $dt = $r->created_at?->copy()->timezone(self::TZ);
                if (!$matchesDate($dt)) {
                    continue;
                }
                $tx = $r->transaction;
                $events[] = [
                    'id' => 'reroute-' . $r->id,
                    'event_type' => 'rerouted',
                    'event_label' => "Rerouted (Cycle #{$r->cycle_number})",
                    'severity_hint' => 'Medium',
                    'suggested_category' => 'Reroute / Late Flag',
                    'enccode' => $r->enccode,
                    'hospital_number' => $tx->hospital_number ?? '—',
                    'patient_name' => $tx->patient_name ?? $r->enccode,
                    'room_ward' => $tx->room_ward ?? '—',
                    'department' => $tx->room_ward ?? 'Ward',
                    'actor' => $r->rerouted_by ?: 'Staff',
                    'details' => $r->reroute_reason ?: 'Clearance returned to active routing.',
                    'occurred_at' => $dt?->toIso8601String(),
                    'occurred_at_formatted' => $dt ? $dt->format('M d, Y h:i A') : '—',
                    'timestamp' => $dt ? $dt->getTimestamp() : 0,
                ];
            }
        }

        // 2. Cancelled transactions
        if ($eventType === 'all' || $eventType === 'cancelled') {
            $cancelled = ClearanceTransaction::where('overall_status', 'Cancelled')
                ->orderByDesc('updated_at')
                ->limit(150)
                ->get();

            foreach ($cancelled as $tx) {
                $dt = ($tx->updated_at ?? $tx->created_at)?->copy()->timezone(self::TZ);
                if (!$matchesDate($dt)) {
                    continue;
                }
                $events[] = [
                    'id' => 'cancelled-' . $tx->id,
                    'event_type' => 'cancelled',
                    'event_label' => 'Clearance Cancelled',
                    'severity_hint' => 'High',
                    'suggested_category' => 'Cancelled / Reactivated',
                    'enccode' => $tx->enccode,
                    'hospital_number' => $tx->hospital_number,
                    'patient_name' => $tx->patient_name,
                    'room_ward' => $tx->room_ward,
                    'department' => $tx->room_ward,
                    'actor' => $tx->encoded_by ?: 'Supervisor / Admin',
                    'details' => 'Clearance transaction marked Cancelled.',
                    'occurred_at' => $dt?->toIso8601String(),
                    'occurred_at_formatted' => $dt ? $dt->format('M d, Y h:i A') : '—',
                    'timestamp' => $dt ? $dt->getTimestamp() : 0,
                ];
            }
        }

        // 3. Stalled active clearances
        if ($eventType === 'all' || $eventType === 'stalled') {
            $cutoff = $now->copy()->subHours($stalledHours);
            $stalled = ClearanceTransaction::where('overall_status', 'Routing in Progress')
                ->where('created_at', '<=', $cutoff)
                ->orderBy('created_at', 'asc')
                ->limit(100)
                ->get();

            foreach ($stalled as $tx) {
                $dt = $tx->created_at?->copy()->timezone(self::TZ);
                if (!$matchesDate($dt)) {
                    continue;
                }
                $elapsedSec = $tx->created_at ? max(0, $now->getTimestamp() - $tx->created_at->getTimestamp()) : 0;
                $events[] = [
                    'id' => 'stalled-' . $tx->id,
                    'event_type' => 'stalled',
                    'event_label' => 'Stalled Clearance (' . BillingController::formatDuration($elapsedSec) . ')',
                    'severity_hint' => $elapsedSec >= 86400 ? 'Critical' : 'High',
                    'suggested_category' => 'SLA Breach',
                    'enccode' => $tx->enccode,
                    'hospital_number' => $tx->hospital_number,
                    'patient_name' => $tx->patient_name,
                    'room_ward' => $tx->room_ward,
                    'department' => $tx->room_ward,
                    'actor' => $tx->encoded_by ?: 'Ward Staff',
                    'details' => 'Still Routing in Progress since ' . ($dt ? $dt->format('M d, h:i A') : '—') . '.',
                    'occurred_at' => $dt?->toIso8601String(),
                    'occurred_at_formatted' => $dt ? $dt->format('M d, Y h:i A') : '—',
                    'timestamp' => $dt ? $dt->getTimestamp() : 0,
                ];
            }
        }

        // 4. Admin overrides & Billing off-hours CAC clearances
        if ($eventType === 'all' || $eventType === 'admin_override' || $eventType === 'off_hours_cac') {
            $logs = ClearanceLog::with(['user:id,name,department', 'transaction:enccode,hospital_number,patient_name,room_ward'])
                ->whereHas('user', function ($q) {
                    $q->where('department', 'ICT / Admin')
                        ->orWhereRaw("LOWER(department) IN ('billing & claims', 'billing', 'claims', 'billing and claims')");
                })
                ->orderByDesc('created_at')
                ->limit(250)
                ->get();

            foreach ($logs as $log) {
                $actorDept = trim((string) ($log->user?->department ?? ''));
                $isAdmin = DepartmentRoleResolver::isAdmin($actorDept);
                $isBillingCac = !$isAdmin
                    && BillingController::departmentsMatch('Credit and Collection', (string) $log->department)
                    && DepartmentRoleResolver::isBillingDepartment($actorDept);

                if (!$isAdmin && !$isBillingCac) {
                    continue;
                }
                if ($isAdmin && $eventType === 'off_hours_cac') {
                    continue;
                }
                if ($isBillingCac && $eventType === 'admin_override') {
                    continue;
                }

                $dt = $log->created_at?->copy()->timezone(self::TZ);
                if (!$matchesDate($dt)) {
                    continue;
                }

                $tx = $log->transaction;
                $events[] = [
                    'id' => ($isAdmin ? 'admin-' : 'cac-') . $log->id,
                    'event_type' => $isAdmin ? 'admin_override' : 'off_hours_cac',
                    'event_label' => $isAdmin
                        ? "Admin Override ({$log->department})"
                        : 'Billing Off-Hours CAC Clear',
                    'severity_hint' => $isAdmin ? 'High' : 'Low',
                    'suggested_category' => $isAdmin ? 'Override / Bypass' : 'Off-Hours Bottleneck',
                    'enccode' => $log->enccode,
                    'hospital_number' => $tx->hospital_number ?? '—',
                    'patient_name' => $tx->patient_name ?? $log->enccode,
                    'room_ward' => $tx->room_ward ?? '—',
                    'department' => $log->department,
                    'actor' => $log->user?->name ?? 'Staff',
                    'details' => $isAdmin
                        ? "Cleared {$log->department} by ICT / Admin" . ($log->remarks ? " ({$log->remarks})" : '.')
                        : 'Credit and Collection cleared by Billing & Claims during off-hours / holiday.',
                    'occurred_at' => $dt?->toIso8601String(),
                    'occurred_at_formatted' => $dt ? $dt->format('M d, Y h:i A') : '—',
                    'timestamp' => $dt ? $dt->getTimestamp() : 0,
                ];
            }
        }

        // 5. Discharge Slip (F01/F02) cancellations / billing edits
        if (($eventType === 'all' || $eventType === 'discharge_slip_exception') && Schema::hasTable('discharge_slip_logs')) {
            $slipLogs = DischargeSlipLog::with(['slip', 'user:id,name'])
                ->whereIn('action', ['cancelled', 'billing_updated'])
                ->orderByDesc('id')
                ->limit(100)
                ->get();

            foreach ($slipLogs as $sl) {
                $dt = $sl->created_at?->copy()->timezone(self::TZ);
                if (!$matchesDate($dt)) {
                    continue;
                }
                $slip = $sl->slip;
                $events[] = [
                    'id' => 'slip-' . $sl->id,
                    'event_type' => 'discharge_slip_exception',
                    'event_label' => $sl->action === 'cancelled'
                        ? "Discharge Slip Cancelled ({$slip?->form_type})"
                        : "Discharge Slip Edited ({$slip?->form_type})",
                    'severity_hint' => $sl->action === 'cancelled' ? 'Medium' : 'Low',
                    'suggested_category' => 'Documentation Gap',
                    'enccode' => $slip?->enccode ?? ($slip?->slip_number ?? ''),
                    'hospital_number' => $slip?->hospital_number ?? '—',
                    'patient_name' => $slip?->patient_name ?? '—',
                    'room_ward' => $slip?->ward_room ?? '—',
                    'department' => 'Billing & Claims',
                    'actor' => $sl->user?->name ?? 'Billing Staff',
                    'details' => $sl->action === 'cancelled'
                        ? ('Slip ' . ($slip?->slip_number ?? '') . ' cancelled' . ($slip?->cancelled_reason ? ": {$slip->cancelled_reason}" : '.'))
                        : ('Billing details updated on slip ' . ($slip?->slip_number ?? '') . '.'),
                    'occurred_at' => $dt?->toIso8601String(),
                    'occurred_at_formatted' => $dt ? $dt->format('M d, Y h:i A') : '—',
                    'timestamp' => $dt ? $dt->getTimestamp() : 0,
                ];
            }
        }

        // Apply search filter
        $needle = strtolower(trim($search));
        if ($needle !== '') {
            $events = array_values(array_filter($events, function ($e) use ($needle) {
                return str_contains(strtolower((string) $e['patient_name']), $needle)
                    || str_contains(strtolower((string) $e['hospital_number']), $needle)
                    || str_contains(strtolower((string) $e['enccode']), $needle)
                    || str_contains(strtolower((string) $e['actor']), $needle)
                    || str_contains(strtolower((string) $e['details']), $needle)
                    || str_contains(strtolower((string) $e['department']), $needle);
            }));
        }

        usort($events, fn ($a, $b) => $b['timestamp'] <=> $a['timestamp']);

        $counts = [
            'all' => count($events),
            'rerouted' => 0,
            'cancelled' => 0,
            'stalled' => 0,
            'admin_override' => 0,
            'off_hours_cac' => 0,
            'discharge_slip_exception' => 0,
        ];
        foreach ($events as $ev) {
            if (isset($counts[$ev['event_type']])) {
                $counts[$ev['event_type']]++;
            }
        }

        return [
            'events' => array_slice($events, 0, 200),
            'counts' => $counts,
        ];
    }

    private function fetchMghOrderedAtSafe(array $enccodes): array
    {
        if (empty($enccodes) || IctDemoService::isActive()) {
            return [];
        }

        try {
            $rows = DB::connection('ihomis')
                ->table('hdocord')
                ->whereIn('enccode', $enccodes)
                ->where('orcode', 'DISCH')
                ->where(function ($q) {
                    $q->whereNull('ordcon')->orWhere('ordcon', '!=', 'CANOR');
                })
                ->groupBy('enccode')
                ->select(['enccode', DB::raw('MAX(dodate) as mgh_ordered_at')])
                ->get();

            $map = [];
            foreach ($rows as $r) {
                if (!empty($r->mgh_ordered_at)) {
                    $map[$r->enccode] = $r->mgh_ordered_at;
                }
            }
            return $map;
        } catch (\Throwable) {
            return [];
        }
    }

    public static function summarizeDurations(array $secondsList): array
    {
        $count = count($secondsList);
        if ($count === 0) {
            return [
                'count' => 0,
                'avg_seconds' => null,
                'median_seconds' => null,
                'p90_seconds' => null,
                'avg_formatted' => '—',
                'median_formatted' => '—',
                'p90_formatted' => '—',
            ];
        }

        sort($secondsList);
        $avgSec = (int) round(array_sum($secondsList) / $count);
        $medianSec = self::percentile($secondsList, 0.50);
        $p90Sec = self::percentile($secondsList, 0.90);

        return [
            'count' => $count,
            'avg_seconds' => $avgSec,
            'median_seconds' => $medianSec,
            'p90_seconds' => $p90Sec,
            'avg_formatted' => BillingController::formatDuration($avgSec),
            'median_formatted' => $medianSec !== null ? BillingController::formatDuration($medianSec) : '—',
            'p90_formatted' => $p90Sec !== null ? BillingController::formatDuration($p90Sec) : '—',
        ];
    }

    public static function percentile(array $sortedValues, float $p): ?int
    {
        $n = count($sortedValues);
        if ($n === 0) {
            return null;
        }
        if ($n === 1) {
            return (int) $sortedValues[0];
        }

        $idx = ($n - 1) * $p;
        $lo = (int) floor($idx);
        $hi = (int) ceil($idx);
        if ($lo === $hi) {
            return (int) $sortedValues[$lo];
        }
        $frac = $idx - $lo;
        return (int) round($sortedValues[$lo] + ($sortedValues[$hi] - $sortedValues[$lo]) * $frac);
    }
}
