<?php

namespace App\Services;

use App\Models\ClearanceTransaction;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class CohDischargedReportService
{
    private const TZ = 'Asia/Manila';
    public const PER_PAGE = 50;
    public const MAX_EXPORT_ROWS = 5000;

    /**
     * Normalize incoming filter parameters and resolve Asia/Manila date bounds.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function resolveFilters(array $input): array
    {
        $now = now(self::TZ);
        $today = $now->toDateString();

        $period = strtolower(trim((string) ($input['period'] ?? 'month')));
        if (!in_array($period, ['today', '7d', 'month', 'custom'], true)) {
            $period = 'month';
        }

        if ($period === 'today') {
            $dateFrom = $today;
            $dateTo = $today;
        } elseif ($period === '7d') {
            $dateFrom = $now->copy()->subDays(6)->toDateString();
            $dateTo = $today;
        } elseif ($period === 'month') {
            $dateFrom = $now->copy()->startOfMonth()->toDateString();
            $dateTo = $today;
        } else {
            $rawFrom = trim((string) ($input['date_from'] ?? ''));
            $rawTo = trim((string) ($input['date_to'] ?? ''));
            $dateFrom = $this->parseDateOrDefault($rawFrom, $now->copy()->startOfMonth()->toDateString());
            $dateTo = $this->parseDateOrDefault($rawTo, $today);
            if ($dateFrom > $dateTo) {
                [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
            }
        }

        $philhealth = strtolower(trim((string) ($input['philhealth'] ?? 'all')));
        if (!in_array($philhealth, ['all', 'philhealth', 'non_philhealth'], true)) {
            $philhealth = 'all';
        }

        $ward = trim((string) ($input['ward'] ?? 'all'));
        if ($ward === '') {
            $ward = 'all';
        }

        $disposition = trim((string) ($input['disposition'] ?? 'all'));
        if ($disposition === '') {
            $disposition = 'all';
        }

        $search = trim((string) ($input['search'] ?? ''));
        $page = max(1, (int) ($input['page'] ?? 1));

        return [
            'period' => $period,
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'philhealth' => $philhealth,
            'ward' => $ward,
            'disposition' => $disposition,
            'search' => $search,
            'page' => $page,
        ];
    }

    /**
     * Build discharged patient census (PhilHealth & Non-PhilHealth) strictly read-only from iHOMIS.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function buildReport(array $filters, bool $paginate = true): array
    {
        if (IctDemoService::isActive()) {
            return $this->emptyPayload($filters, true);
        }

        $db = DB::connection('ihomis');
        $startAt = $filters['date_from'] . ' 00:00:00';
        $endAt = $filters['date_to'] . ' 23:59:59';

        $rows = $db->table('hadmlog as a')
            ->join('henctr as e', 'a.enccode', '=', 'e.enccode')
            ->join('hperson as p', 'a.hpercode', '=', 'p.hpercode')
            ->leftJoin('hpatcon as pc', 'a.enccode', '=', 'pc.enccode')
            ->leftJoin('htypser as ts', 'a.tscode', '=', 'ts.tscode')
            ->where('a.admstat', 'I')
            ->whereNotNull('a.disdate')
            ->whereBetween('a.disdate', [$startAt, $endAt])
            ->orderByDesc('a.disdate')
            ->select([
                'a.enccode',
                'a.hpercode',
                'a.admstat',
                'a.admdate',
                'a.disdate',
                'a.dispcode',
                'p.patlast',
                'p.patfirst',
                'p.patmiddle',
                'p.patsuffix',
                'e.phicclaim',
                'ts.tsdesc as service_type',
                'pc.enccode as hpatcon_enccode',
                'pc.nbb',
                'pc.oecbclaim',
            ])
            ->get();

        $hydrated = $this->hydrateDischargedRows($db, $rows);

        $availableWards = $hydrated->pluck('ward')
            ->filter()
            ->unique()
            ->sort()
            ->values()
            ->all();

        $availableDispositions = $hydrated->pluck('disposition')
            ->filter()
            ->unique()
            ->sort()
            ->values()
            ->all();

        $periodSummary = $this->summarizeCollection($hydrated);

        $filtered = $this->applySubFilters($hydrated, $filters);
        $filteredSummary = $this->summarizeCollection($filtered);
        $wardBreakdown = $this->buildWardBreakdown($filtered);

        $totalFiltered = $filtered->count();
        if ($paginate) {
            $lastPage = max(1, (int) ceil($totalFiltered / self::PER_PAGE));
            $safePage = min($filters['page'], $lastPage);
            $records = $filtered->slice(($safePage - 1) * self::PER_PAGE, self::PER_PAGE)->values()->all();
            $pagination = [
                'current_page' => $safePage,
                'per_page' => self::PER_PAGE,
                'has_prev' => $safePage > 1,
                'has_next' => $safePage < $lastPage,
                'total' => $totalFiltered,
                'last_page' => $lastPage,
                'from' => $totalFiltered === 0 ? 0 : (($safePage - 1) * self::PER_PAGE + 1),
                'to' => $totalFiltered === 0 ? 0 : (($safePage - 1) * self::PER_PAGE + count($records)),
            ];
        } else {
            $records = $filtered->take(self::MAX_EXPORT_ROWS)->values()->all();
            $pagination = [
                'current_page' => 1,
                'per_page' => self::MAX_EXPORT_ROWS,
                'has_prev' => false,
                'has_next' => $totalFiltered > self::MAX_EXPORT_ROWS,
                'total' => $totalFiltered,
                'last_page' => 1,
                'from' => $totalFiltered === 0 ? 0 : 1,
                'to' => count($records),
            ];
        }

        return [
            'filters' => $filters,
            'range_label' => $this->formatRangeLabel($filters['date_from'], $filters['date_to']),
            'records' => $records,
            'summary' => $periodSummary,
            'filtered_summary' => $filteredSummary,
            'ward_breakdown' => $wardBreakdown,
            'available_wards' => $availableWards,
            'available_dispositions' => $availableDispositions,
            'pagination' => $pagination,
            'truncated_export' => !$paginate && $totalFiltered > self::MAX_EXPORT_ROWS,
            'is_demo_active' => false,
            'synced_at' => now(self::TZ)->format('M d, Y h:i:s A'),
        ];
    }

    /**
     * @param  Collection<int, object>  $rows
     * @return Collection<int, array<string, mixed>>
     */
    private function hydrateDischargedRows($db, Collection $rows): Collection
    {
        if ($rows->isEmpty()) {
            return collect();
        }

        $enccodes = $rows->pluck('enccode')->unique()->values()->all();

        $wardByEnccode = [];
        try {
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
        } catch (\Throwable) {
            // Allow minimal iHOMIS test schemas that omit hroom/hbed.
            try {
                $roomRows = $db->table('hpatroom as pr')
                    ->leftJoin('hward as w', 'pr.wardcode', '=', 'w.wardcode')
                    ->whereIn('pr.enccode', $enccodes)
                    ->orderByRaw("CASE WHEN pr.patrmstat = 'A' THEN 0 ELSE 1 END ASC")
                    ->orderByDesc('pr.hprdate')
                    ->orderByDesc('pr.hprtime')
                    ->select(['pr.enccode', 'w.wardname'])
                    ->get();

                foreach ($roomRows as $rr) {
                    if (!isset($wardByEnccode[$rr->enccode])) {
                        $wardByEnccode[$rr->enccode] = $rr;
                    }
                }
            } catch (\Throwable) {
                $wardByEnccode = [];
            }
        }

        $clearanceByEnccode = ClearanceTransaction::whereIn('enccode', $enccodes)
            ->get(['enccode', 'disposition', 'overall_status', 'room_ward'])
            ->keyBy('enccode')
            ->all();

        return $rows->map(function ($row) use ($wardByEnccode, $clearanceByEnccode) {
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
            $disposition = $this->resolveDisposition($row->dispcode, $clearanceTx->disposition ?? null);

            $isPhilHealth = strtoupper(trim((string) ($row->phicclaim ?? ''))) === 'Y'
                || !empty($row->hpatcon_enccode);
            $isNbb = $isPhilHealth && strtoupper(trim((string) ($row->nbb ?? ''))) === 'Y';
            $isOecb = $isPhilHealth && strtoupper(trim((string) ($row->oecbclaim ?? ''))) === 'Y';

            $admTs = !empty($row->admdate) ? strtotime((string) $row->admdate) : false;
            $disTs = !empty($row->disdate) ? strtotime((string) $row->disdate) : false;
            $losDays = ($admTs !== false && $disTs !== false && $disTs >= $admTs)
                ? max(1, (int) ceil(($disTs - $admTs) / 86400))
                : null;

            return [
                'enccode' => (string) $row->enccode,
                'hpercode' => (string) $row->hpercode,
                'patient_name' => trim($fullName),
                'ward' => $wardName !== '' ? $wardName : ($clearanceTx->room_ward ?? 'Unspecified Ward'),
                'room_bed' => trim(implode(' / ', array_filter([$roomName, $bedName]))),
                'service_type' => trim((string) ($row->service_type ?? '')),
                'admdate' => $row->admdate,
                'admdate_formatted' => $admTs !== false ? date('M d, Y h:i A', $admTs) : '—',
                'disdate' => $row->disdate,
                'disdate_formatted' => $disTs !== false ? date('M d, Y h:i A', $disTs) : '—',
                'length_of_stay_days' => $losDays,
                'disposition' => $disposition['label'],
                'disposition_code' => $disposition['code'],
                'is_philhealth' => $isPhilHealth,
                'philhealth_label' => $isPhilHealth ? 'PhilHealth' : 'Non-PhilHealth',
                'is_nbb' => $isNbb,
                'is_oecb' => $isOecb,
                'clearance_status' => $clearanceTx->overall_status ?? null,
            ];
        })->values();
    }

    /**
     * @return array{label: string, code: ?string}
     */
    private function resolveDisposition(?string $ihomisDispCode, ?string $clearanceDisp): array
    {
        $code = strtoupper(trim((string) $ihomisDispCode));
        $map = [
            'DISCH' => 'Discharged / Improved',
            'DAMA' => 'HAMA / DAMA',
            'TRANS' => 'Transferred',
            'DIEDD' => 'Died',
            'EXPIR' => 'Died',
            'XPIRE' => 'Died',
            'ABSC' => 'Absconded',
        ];

        if ($code !== '' && isset($map[$code])) {
            return ['label' => $map[$code], 'code' => $code];
        }
        if ($code !== '') {
            return ['label' => $code, 'code' => $code];
        }

        $localDisp = trim((string) $clearanceDisp);
        if ($localDisp !== '') {
            return ['label' => $localDisp, 'code' => null];
        }

        return ['label' => 'Discharged (Unspecified)', 'code' => null];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $items
     * @param  array<string, mixed>  $filters
     * @return Collection<int, array<string, mixed>>
     */
    private function applySubFilters(Collection $items, array $filters): Collection
    {
        $philhealth = $filters['philhealth'];
        $ward = $filters['ward'];
        $disposition = $filters['disposition'];
        $search = $filters['search'];

        return $items->filter(function (array $item) use ($philhealth, $ward, $disposition, $search) {
            if ($philhealth === 'philhealth' && !$item['is_philhealth']) {
                return false;
            }
            if ($philhealth === 'non_philhealth' && $item['is_philhealth']) {
                return false;
            }
            if ($ward !== 'all' && strcasecmp((string) $item['ward'], $ward) !== 0) {
                return false;
            }
            if ($disposition !== 'all' && strcasecmp((string) $item['disposition'], $disposition) !== 0) {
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
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    private function summarizeCollection(Collection $items): array
    {
        $total = $items->count();
        $philhealth = $items->where('is_philhealth', true)->count();
        $nonPhilhealth = $total - $philhealth;
        $nbb = $items->where('is_nbb', true)->count();
        $oecb = $items->where('is_oecb', true)->count();

        $dispositions = $items->groupBy('disposition')
            ->map(function (Collection $group, string $label) {
                return [
                    'label' => $label,
                    'total' => $group->count(),
                    'philhealth' => $group->where('is_philhealth', true)->count(),
                    'non_philhealth' => $group->where('is_philhealth', false)->count(),
                ];
            })
            ->sortByDesc('total')
            ->values()
            ->all();

        return [
            'total' => $total,
            'philhealth' => $philhealth,
            'non_philhealth' => $nonPhilhealth,
            'philhealth_pct' => $total > 0 ? round(($philhealth / $total) * 100, 1) : 0.0,
            'non_philhealth_pct' => $total > 0 ? round(($nonPhilhealth / $total) * 100, 1) : 0.0,
            'nbb' => $nbb,
            'oecb' => $oecb,
            'dispositions' => $dispositions,
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    private function buildWardBreakdown(Collection $items): array
    {
        return $items->groupBy('ward')
            ->map(function (Collection $group, string $wardName) {
                return [
                    'ward' => $wardName,
                    'total' => $group->count(),
                    'philhealth' => $group->where('is_philhealth', true)->count(),
                    'non_philhealth' => $group->where('is_philhealth', false)->count(),
                    'nbb' => $group->where('is_nbb', true)->count(),
                ];
            })
            ->sortByDesc('total')
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function emptyPayload(array $filters, bool $isDemoActive = false): array
    {
        $emptySummary = [
            'total' => 0,
            'philhealth' => 0,
            'non_philhealth' => 0,
            'philhealth_pct' => 0.0,
            'non_philhealth_pct' => 0.0,
            'nbb' => 0,
            'oecb' => 0,
            'dispositions' => [],
        ];

        return [
            'filters' => $filters,
            'range_label' => $this->formatRangeLabel($filters['date_from'], $filters['date_to']),
            'records' => [],
            'summary' => $emptySummary,
            'filtered_summary' => $emptySummary,
            'ward_breakdown' => [],
            'available_wards' => [],
            'available_dispositions' => [],
            'pagination' => [
                'current_page' => 1,
                'per_page' => self::PER_PAGE,
                'has_prev' => false,
                'has_next' => false,
                'total' => 0,
                'last_page' => 1,
                'from' => 0,
                'to' => 0,
            ],
            'truncated_export' => false,
            'is_demo_active' => $isDemoActive,
            'synced_at' => now(self::TZ)->format('M d, Y h:i:s A'),
        ];
    }

    private function parseDateOrDefault(string $raw, string $fallback): string
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)) {
            return $fallback;
        }

        try {
            return Carbon::createFromFormat('Y-m-d', $raw, self::TZ)->toDateString();
        } catch (\Throwable) {
            return $fallback;
        }
    }

    private function formatRangeLabel(string $from, string $to): string
    {
        $fromFormatted = Carbon::createFromFormat('Y-m-d', $from, self::TZ)->format('M d, Y');
        $toFormatted = Carbon::createFromFormat('Y-m-d', $to, self::TZ)->format('M d, Y');

        return $from === $to ? $fromFormatted : "{$fromFormatted} - {$toFormatted}";
    }
}
