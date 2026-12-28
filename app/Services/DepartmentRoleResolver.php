<?php

namespace App\Services;

use App\Http\Controllers\BillingController;
use App\Models\Department;

class DepartmentRoleResolver
{
    public const OPEN_CRITICAL_CARE_WARDS = ['ICU', 'NICU'];

    private const DEFAULT_WARD_CODE_MAP = [
        'surgical ward' => ['FMSUR', 'MLSUR'],
        'ortho ward' => ['ORW'],
        'ob ward' => ['OBGYN'],
        'pedia ward' => ['PDW'],
        'male medical ward' => ['MEDML', 'MISOM', 'MISOF'],
        'female medical ward' => ['MEDFM', 'MISOM', 'MISOF'],
        'veterans ward' => ['VTWRD'],
        'pay ward' => ['PAY', 'WRDEX', 'MISOM', 'MISOF', 'PRIV', 'INF', 'PWRD'],
    ];

    private const LEGACY_COST_CENTERS = [
        'Laboratory',
        'Radiology',
        'Pharmacy',
        'Cardiopulmonary',
        'CSR',
        'Cardio Pulmo',
        'OR',
        'LR/DR',
        'LR / DR',
        'HDU',
        'Operating Room',
        'Delivery Room',
        'Dialysis',
        'Credit and Collection',
        'Credit & Collection',
    ];

    public static function isAdmin(?string $department): bool
    {
        return trim((string) $department) === 'ICT / Admin';
    }

    public static function isSupervisor(?string $department): bool
    {
        $clean = trim((string) $department);

        return $clean === 'Supervisor' || str_contains(strtolower($clean), 'supervisor');
    }

    public static function isBillingDepartment(?string $department): bool
    {
        $deptLower = strtolower(trim((string) $department));

        return in_array($deptLower, [
            'billing & claims',
            'billing',
            'claims',
            'billing and claims',
            'head of billing & claims',
            'head of billing and claims',
            'billing head',
        ], true);
    }

    public static function isChiefOfHospital(?string $department): bool
    {
        $clean = trim((string) $department);
        if ($clean === '') {
            return false;
        }

        $deptLower = strtolower($clean);

        return in_array($deptLower, [
            'coh ii (chief of hospital ii)',
            'coh ii',
            'coh',
            'chief of hospital ii',
            'chief of hospital',
        ], true)
            || str_contains($deptLower, 'chief of hospital')
            || preg_match('/^coh(\s|$)/i', $clean) === 1;
    }

    public static function isErWard(?string $wardName): bool
    {
        $ward = strtolower(trim((string) $wardName));

        return $ward === 'emergency room' || $ward === 'er' || str_contains($ward, 'emergency');
    }

    public static function isOutpatientWard(?string $wardName): bool
    {
        $ward = strtolower(trim((string) $wardName));

        return str_contains($ward, 'outpatient')
            || str_contains($ward, 'opd')
            || str_contains($ward, 'hemodialysis')
            || str_contains($ward, 'dialysis')
            || str_contains($ward, 'hdu');
    }

    public static function isIcu(?string $department): bool
    {
        $clean = trim((string) $department);
        if ($clean === '' || self::isNicu($clean)) {
            return false;
        }

        return strtoupper($clean) === 'ICU' || str_contains(strtolower($clean), 'intensive care');
    }

    public static function isNicu(?string $department): bool
    {
        $clean = trim((string) $department);

        return strtoupper($clean) === 'NICU' || str_contains(strtolower($clean), 'neonatal');
    }

    public static function isHdu(?string $department): bool
    {
        $clean = trim((string) $department);
        if ($clean === '') {
            return false;
        }

        $upper = strtoupper($clean);

        return $upper === 'HDU'
            || $upper === 'CKD'
            || str_contains($upper, 'DIALYSIS');
    }

    public static function isCostCenter(string $deptName, bool $includeCanonical = false): bool
    {
        if ($deptName === '') {
            return false;
        }

        if (self::isIcu($deptName)) {
            return false;
        }

        if (self::isNicu($deptName)) {
            return $includeCanonical;
        }

        $deptRecord = Department::where('name', $deptName)->first();
        if ($deptRecord && $deptRecord->category === 'Cost Center') {
            return true;
        }

        if ($includeCanonical && BillingController::resolveCanonicalCostCenter($deptName) !== null) {
            return true;
        }

        return in_array($deptName, self::LEGACY_COST_CENTERS, true);
    }

    public static function isAdmittedWard(string $deptName): bool
    {
        if ($deptName === '') {
            return false;
        }

        $deptLower = strtolower(trim($deptName));

        if (
            self::isAdmin($deptName)
            || self::isSupervisor($deptName)
            || self::isChiefOfHospital($deptName)
            || BillingController::isQualityManagement(new \App\Models\User(['department' => $deptName]))
        ) {
            return false;
        }

        if (self::isBillingDepartment($deptName) || str_contains($deptLower, 'billing') || str_contains($deptLower, 'claims')) {
            return false;
        }

        if (self::isCostCenter($deptName, false)) {
            return false;
        }

        return !self::isErWard($deptName) && !self::isOutpatientWard($deptName);
    }

    /**
     * @param  array<int, mixed>  $codes
     * @return array<int, string>
     */
    public static function normalizeIhomisWardCodes(array $codes): array
    {
        return array_values(array_unique(array_filter(array_map(
            fn ($code) => strtoupper(trim((string) $code)),
            $codes
        ))));
    }

    /**
     * @return array<int, string>
     */
    public static function getAllowedIhomisWardCodes(string $department): array
    {
        $clean = trim($department);
        if ($clean === '') {
            return [];
        }

        $deptRecord = Department::where('name', $clean)->first();
        if ($deptRecord && is_array($deptRecord->ihomis_ward_codes) && !empty($deptRecord->ihomis_ward_codes)) {
            return self::normalizeIhomisWardCodes($deptRecord->ihomis_ward_codes);
        }

        return self::DEFAULT_WARD_CODE_MAP[strtolower($clean)] ?? [];
    }

    public static function isOpenCriticalCareWard(?string $wardCode): bool
    {
        return in_array(strtoupper(trim((string) $wardCode)), self::OPEN_CRITICAL_CARE_WARDS, true);
    }

    public static function evaluateWardAccess(
        string $targetWard,
        ?string $toecode,
        ?string $wardCode,
        ?string $wardName = null,
        bool $hasPatroomSchema = true,
        ?string $admStat = null
    ): ?string {
        $cleanToecode = strtoupper(trim((string) $toecode));
        $cleanWardCode = strtoupper(trim((string) $wardCode));
        $cleanWardName = trim((string) ($wardName ?: $cleanWardCode));
        $cleanAdmStat = strtoupper(trim((string) $admStat));

        if (self::isErWard($targetWard)) {
            if ($cleanToecode === 'OPD') {
                return 'Patient encounter is Outpatient (OPD), not Emergency Room.';
            }

            if ($cleanToecode === 'ADM' || ($cleanWardCode !== '' && !in_array($cleanToecode, ['ER', 'ERADM'], true))) {
                $location = $cleanWardName !== '' ? " to {$cleanWardName}" : '';
                return "Patient is admitted{$location}, not Emergency Room.";
            }

            return null;
        }

        if (self::isOutpatientWard($targetWard)) {
            if ($cleanToecode !== '' && $cleanToecode !== 'OPD') {
                if ($cleanWardName !== '') {
                    return "Patient is admitted to {$cleanWardName}, not Outpatient.";
                }

                return "Patient encounter ({$cleanToecode}) is not Outpatient.";
            }

            return null;
        }

        if (self::isAdmittedWard($targetWard)) {
            if ($cleanAdmStat === 'I') {
                return 'Patient admission is already marked discharged in iHOMIS and cannot be routed.';
            }

            if ($cleanWardCode !== '') {
                if (self::isOpenCriticalCareWard($cleanWardCode)) {
                    return null;
                }

                $allowedCodes = self::getAllowedIhomisWardCodes($targetWard);
                if (!empty($allowedCodes) && !in_array($cleanWardCode, $allowedCodes, true)) {
                    return "Patient is admitted to {$cleanWardName} ({$cleanWardCode}), not {$targetWard}.";
                }

                $deptRecord = Department::where('name', trim($targetWard))->first();
                if (empty($allowedCodes) && $deptRecord && $deptRecord->category === 'Ward' && !self::isIcu($targetWard) && !self::isNicu($targetWard)) {
                    return "{$targetWard} has no iHOMIS ward assigned.";
                }

                return null;
            }

            if (in_array($cleanToecode, ['ER', 'OPD'], true)) {
                return "Patient encounter ({$cleanToecode}) is not admitted to {$targetWard}.";
            }

            if ($cleanToecode === 'ERADM' && $hasPatroomSchema) {
                return "Patient is in ER admission ({$cleanToecode}) with no ward room assigned yet.";
            }
        }

        return null;
    }
}
