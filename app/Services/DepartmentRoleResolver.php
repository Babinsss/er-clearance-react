<?php

namespace App\Services;

use App\Http\Controllers\BillingController;
use App\Models\Department;

class DepartmentRoleResolver
{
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

    public static function isNicu(?string $department): bool
    {
        $clean = trim((string) $department);

        return strtoupper($clean) === 'NICU' || str_contains(strtolower($clean), 'neonatal');
    }

    public static function isCostCenter(string $deptName, bool $includeCanonical = false): bool
    {
        if ($deptName === '') {
            return false;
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

        if (self::isAdmin($deptName) || self::isSupervisor($deptName)) {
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
}
