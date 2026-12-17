<?php

namespace App\Services;

use App\Models\ClearanceTransaction;
use App\Models\DischargeSlip;
use Illuminate\Support\Facades\DB;

class DischargeIhomisService
{
    private const HPERCODE_LENGTH = 15;

    /**
     * Look up a patient (by Hospital Number or Encounter Code) across iHOMIS and local ClearanceTransaction records.
     * Supports ER routed encounters (henctr without hadmlog), Admitted encounters (hadmlog), and Outpatient/HDU.
     *
     * @return array<string, mixed>|null
     */
    public function lookupPatient(string $query, ?string $requestedEnccode = null): ?array
    {
        $cleanQuery = trim($query);
        if ($cleanQuery === '' && ($requestedEnccode === null || trim($requestedEnccode) === '')) {
            return null;
        }

        $targetEnccode = $requestedEnccode !== null && trim($requestedEnccode) !== ''
            ? trim($requestedEnccode)
            : (str_contains($cleanQuery, '/') ? $cleanQuery : null);

        if (IctDemoService::isActive()) {
            return $this->lookupFromLocalClearance($cleanQuery, $targetEnccode);
        }

        try {
            $db = DB::connection('ihomis');
            $hpercode = null;

            if ($targetEnccode !== null) {
                $encRow = $db->table('henctr')
                    ->where('enccode', $targetEnccode)
                    ->select('enccode', 'hpercode')
                    ->first();

                if ($encRow) {
                    $hpercode = trim((string) $encRow->hpercode);
                }
            }

            if ($hpercode !== null && $hpercode !== '') {
                [$rawClean, $padded] = DischargeFormatters::normalizeHospitalNumber($hpercode, self::HPERCODE_LENGTH);
            } else {
                [$rawClean, $padded] = DischargeFormatters::normalizeHospitalNumber($cleanQuery, self::HPERCODE_LENGTH);
            }

            if ($rawClean !== '') {
                $patientRow = $db->table('hperson')
                    ->whereIn('hpercode', array_values(array_unique([$rawClean, $padded])))
                    ->select([
                        'hpercode as hospital_number',
                        'patlast as last_name',
                        'patfirst as first_name',
                        'patmiddle as middle_name',
                        'patsuffix as suffix',
                    ])
                    ->first();

                if ($patientRow !== null) {
                    $hospCandidates = array_values(array_unique([
                        trim((string) $patientRow->hospital_number),
                        $rawClean,
                        $padded,
                    ]));

                    $encounterRows = $db->table('henctr as e')
                        ->leftJoin('hadmlog as a', 'e.enccode', '=', 'a.enccode')
                        ->leftJoin('hpatcon as pc', 'e.enccode', '=', 'pc.enccode')
                        ->leftJoin('htypser as ts', 'a.tscode', '=', 'ts.tscode')
                        ->whereIn('e.hpercode', $hospCandidates)
                        ->orderByRaw("CASE WHEN a.admstat = 'A' THEN 0 ELSE 1 END ASC")
                        ->orderByDesc('e.encdate')
                        ->limit(15)
                        ->select([
                            'e.enccode',
                            'e.hpercode as hospital_number',
                            'e.toecode',
                            'e.encdate',
                            'e.phicclaim as phic_claim',
                            'a.admstat as adm_status',
                            'a.admdate as adm_date',
                            'a.disdate as dis_date',
                            'a.dispcode as disp_code',
                            'a.disnotice as dis_notice',
                            'pc.enccode as hpatcon_enccode',
                            'pc.nbb',
                            'ts.tsdesc as service_type',
                        ])
                        ->get();

                    $encCodes = $encounterRows->pluck('enccode')->filter()->values()->all();
                    $roomMap = $this->fetchWardRoomMap($db, $encCodes);
                    $clearanceMap = $this->fetchClearanceMap($encCodes);

                    $encounters = $encounterRows->map(function ($row) use ($roomMap, $clearanceMap) {
                        return $this->formatEncounter(
                            (array) $row,
                            $roomMap[$row->enccode] ?? null,
                            $clearanceMap[$row->enccode] ?? null
                        );
                    })->values()->all();

                    return $this->buildPayload((array) $patientRow, $encounters, $targetEnccode, 'mysql');
                }
            }
        } catch (\Throwable) {
            // Fall through to local ClearanceTransaction lookup when iHOMIS is unavailable
        }

        return $this->lookupFromLocalClearance($cleanQuery, $targetEnccode);
    }

    /**
     * Build quick-pick lists for the Discharge Slip editor:
     * - er_clearances: routed ER patients with clearance
     * - admitted_clearances: admitted (and OPD/HDU) patients with clearance
     *
     * @return array{er_clearances: array<int, array<string, mixed>>, admitted_clearances: array<int, array<string, mixed>>}
     */
    public function getQuickPicks(): array
    {
        $issuedEnccodes = DischargeSlip::query()
            ->where('status', '!=', DischargeSlip::STATUS_CANCELLED)
            ->whereNotNull('enccode')
            ->pluck('enccode')
            ->flip()
            ->all();

        $routedTransactions = ClearanceTransaction::query()
            ->where('overall_status', '!=', 'Cancelled')
            ->orderByRaw("CASE WHEN overall_status = 'Cleared' THEN 0 WHEN overall_status = 'Routing in Progress' THEN 1 ELSE 2 END ASC")
            ->orderByDesc('updated_at')
            ->limit(100)
            ->get();

        $routedEncCodes = $routedTransactions->pluck('enccode')->filter()->values()->all();
        $phicByEnccode = $this->fetchMembershipMapSafe($routedEncCodes);

        $erClearances = [];
        $admittedClearances = [];

        foreach ($routedTransactions as $tx) {
            $phicRow = $phicByEnccode[$tx->enccode] ?? null;
            $isPhilHealth = $phicRow ? $phicRow['is_philhealth'] : null;
            $isEr = DepartmentRoleResolver::isErWard($tx->room_ward);

            $item = [
                'enccode' => $tx->enccode,
                'hospital_number' => $tx->hospital_number,
                'patient_name' => $tx->patient_name,
                'room_ward' => $tx->room_ward,
                'is_er' => $isEr,
                'overall_status' => $tx->overall_status,
                'disposition' => DischargeFormatters::mapDisposition($tx->disposition),
                'raw_disposition' => $tx->disposition,
                'is_philhealth' => $isPhilHealth,
                'has_slip' => isset($issuedEnccodes[$tx->enccode]),
            ];

            if ($isEr) {
                $erClearances[] = $item;
            } else {
                $admittedClearances[] = $item;
            }
        }

        return [
            'er_clearances' => array_slice($erClearances, 0, 50),
            'admitted_clearances' => array_slice($admittedClearances, 0, 50),
        ];
    }

    /**
     * @param  array<int, string>  $enccodes
     * @return array<string, object>
     */
    private function fetchWardRoomMap($db, array $enccodes): array
    {
        if (empty($enccodes)) {
            return [];
        }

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
                'pr.wardcode as ward_code',
                'w.wardname as ward_name',
                'r.rmname as room_name',
                'b.bdname as bed_name',
            ])
            ->get();

        $map = [];
        foreach ($roomRows as $rr) {
            if (! isset($map[$rr->enccode])) {
                $map[$rr->enccode] = $rr;
            }
        }

        return $map;
    }

    /**
     * @param  array<int, string>  $enccodes
     * @return array<string, ClearanceTransaction>
     */
    private function fetchClearanceMap(array $enccodes): array
    {
        if (empty($enccodes)) {
            return [];
        }

        return ClearanceTransaction::query()
            ->whereIn('enccode', $enccodes)
            ->where('overall_status', '!=', 'Cancelled')
            ->get()
            ->keyBy('enccode')
            ->all();
    }

    /**
     * @param  array<int, string>  $enccodes
     * @return array<string, array{is_philhealth: bool, is_indigent: bool, is_member_dependent: bool}>
     */
    private function fetchMembershipMapSafe(array $enccodes): array
    {
        if (empty($enccodes) || IctDemoService::isActive()) {
            return [];
        }

        try {
            $rows = DB::connection('ihomis')->table('henctr as e')
                ->leftJoin('hpatcon as pc', 'e.enccode', '=', 'pc.enccode')
                ->whereIn('e.enccode', $enccodes)
                ->select(['e.enccode', 'e.phicclaim', 'pc.enccode as hpatcon_enccode', 'pc.nbb'])
                ->get();

            $map = [];
            foreach ($rows as $row) {
                $isPhilHealth = strtoupper(trim((string) ($row->phicclaim ?? ''))) === 'Y'
                    || ! empty($row->hpatcon_enccode);
                $isIndigent = $isPhilHealth && strtoupper(trim((string) ($row->nbb ?? ''))) === 'Y';
                $map[$row->enccode] = [
                    'is_philhealth' => $isPhilHealth,
                    'is_indigent' => $isIndigent,
                    'is_member_dependent' => $isPhilHealth && ! $isIndigent,
                ];
            }

            return $map;
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * @param  array<string, mixed>  $patient
     * @param  array<int, array<string, mixed>>  $encounters
     * @return array<string, mixed>
     */
    private function buildPayload(
        array $patient,
        array $encounters,
        ?string $requestedEnccode,
        string $source,
    ): array {
        $lastName = mb_strtoupper(trim((string) ($patient['last_name'] ?? '')));
        $firstName = mb_strtoupper(trim((string) ($patient['first_name'] ?? '')));
        $middleName = mb_strtoupper(trim((string) ($patient['middle_name'] ?? '')));
        $suffix = mb_strtoupper(trim((string) ($patient['suffix'] ?? '')));

        $selected = $encounters[0] ?? null;
        if ($requestedEnccode !== null && $requestedEnccode !== '') {
            foreach ($encounters as $enc) {
                if ($enc['enccode'] === $requestedEnccode) {
                    $selected = $enc;
                    break;
                }
            }
        }

        return [
            'hospital_number' => trim((string) ($patient['hospital_number'] ?? '')),
            'full_name_inline' => DischargeFormatters::formatFullNameInline($firstName, $middleName, $lastName, $suffix),
            'source' => $source,
            'encounters' => $encounters,
            'selected_encounter' => $selected,
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function formatEncounter(array $row, ?object $roomRow, ?ClearanceTransaction $clearanceTx): array
    {
        $isPhilHealth = strtoupper(trim((string) ($row['phic_claim'] ?? ''))) === 'Y'
            || ! empty($row['hpatcon_enccode']);
        $isIndigent = $isPhilHealth && strtoupper(trim((string) ($row['nbb'] ?? ''))) === 'Y';
        $isMemberDependent = $isPhilHealth && ! $isIndigent;

        $toecode = strtoupper(trim((string) ($row['toecode'] ?? '')));
        $wardRoom = $roomRow
            ? DischargeFormatters::formatWardRoom(
                $roomRow->ward_code ?? null,
                $roomRow->ward_name ?? null,
                $roomRow->room_name ?? null,
                $roomRow->bed_name ?? null,
            )
            : '';

        if ($wardRoom === '' && $clearanceTx && filled($clearanceTx->room_ward)) {
            $wardRoom = mb_strtoupper(trim((string) $clearanceTx->room_ward));
        }
        if ($wardRoom === '') {
            $wardRoom = match ($toecode) {
                'ER' => 'EMERGENCY ROOM',
                'OPD' => 'OUTPATIENT',
                default => '',
            };
        }

        $isEr = $clearanceTx && filled($clearanceTx->room_ward)
            ? DepartmentRoleResolver::isErWard($clearanceTx->room_ward)
            : (DepartmentRoleResolver::isErWard($wardRoom) || $toecode === 'ER');

        $clearanceDisposition = $clearanceTx ? DischargeFormatters::mapDisposition($clearanceTx->disposition) : '';
        $ihomisDisposition = DischargeFormatters::mapDisposition($row['disp_code'] ?? null);
        $disposition = $clearanceDisposition !== '' ? $clearanceDisposition : $ihomisDisposition;

        [$disDate, $disTime] = DischargeFormatters::splitDateTimeParts($row['dis_date'] ?? null);
        [$admDate] = DischargeFormatters::splitDateTimeParts($row['adm_date'] ?? ($row['encdate'] ?? null));

        return [
            'enccode' => trim((string) ($row['enccode'] ?? '')),
            'toecode' => $toecode,
            'adm_status' => strtoupper(trim((string) ($row['adm_status'] ?? ''))),
            'is_discharged_in_ihomis' => strtoupper(trim((string) ($row['adm_status'] ?? ''))) === 'I',
            'is_mgh' => strtoupper(trim((string) ($row['dis_notice'] ?? ''))) === 'Y',
            'adm_date' => $admDate,
            'ward_room' => $wardRoom,
            'is_er' => $isEr,
            'is_routed_in_clearance' => $clearanceTx !== null,
            'clearance_status' => $clearanceTx?->overall_status,
            'service_type' => trim((string) ($row['service_type'] ?? '')),
            'is_philhealth' => $isPhilHealth,
            'is_non_philhealth' => ! $isPhilHealth,
            'is_member_dependent' => $isMemberDependent,
            'is_indigent' => $isIndigent,
            'disposition' => $disposition,
            'ihomis_discharge_date' => $disDate,
            'ihomis_discharge_time' => $disTime,
        ];
    }

    /**
     * Fallback lookup against local ClearanceTransaction when iHOMIS has no matching patient or is offline.
     *
     * @return array<string, mixed>|null
     */
    private function lookupFromLocalClearance(string $cleanQuery, ?string $targetEnccode): ?array
    {
        $txQuery = ClearanceTransaction::query()->where('overall_status', '!=', 'Cancelled');

        if ($targetEnccode !== null) {
            $txQuery->where('enccode', $targetEnccode);
        } else {
            [$rawClean, $padded] = DischargeFormatters::normalizeHospitalNumber($cleanQuery, self::HPERCODE_LENGTH);
            $txQuery->whereIn('hospital_number', array_values(array_unique([$rawClean, $padded])));
        }

        $tx = $txQuery->orderByDesc('updated_at')->first();
        if (! $tx) {
            return null;
        }

        $isEr = DepartmentRoleResolver::isErWard($tx->room_ward);
        $disposition = DischargeFormatters::mapDisposition($tx->disposition);

        $encounter = [
            'enccode' => $tx->enccode,
            'toecode' => $isEr ? 'ER' : 'ADM',
            'adm_status' => '',
            'is_discharged_in_ihomis' => false,
            'is_mgh' => false,
            'adm_date' => $tx->arrival_datetime ? date('Y-m-d', strtotime($tx->arrival_datetime)) : '',
            'ward_room' => mb_strtoupper(trim((string) $tx->room_ward)),
            'is_er' => $isEr,
            'is_routed_in_clearance' => true,
            'clearance_status' => $tx->overall_status,
            'service_type' => '',
            'is_philhealth' => false,
            'is_non_philhealth' => false,
            'is_member_dependent' => false,
            'is_indigent' => false,
            'disposition' => $disposition,
            'ihomis_discharge_date' => '',
            'ihomis_discharge_time' => '',
        ];

        return [
            'hospital_number' => $tx->hospital_number,
            'full_name_inline' => mb_strtoupper(trim((string) $tx->patient_name)),
            'source' => 'clearance',
            'encounters' => [$encounter],
            'selected_encounter' => $encounter,
        ];
    }
}
