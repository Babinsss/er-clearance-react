<?php

namespace App\Services;

use App\Models\ClearanceLog;
use App\Models\ClearancePendingRemark;
use App\Models\ClearanceTransaction;
use App\Models\Department;
use App\Models\DischargeSlip;
use App\Models\DischargeSlipLog;
use App\Models\Holiday;
use App\Models\QualityVariance;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

class IctDemoService
{
    public const SESSION_KEY = 'ict_demo_mode';
    public const SESSION_VERSION_KEY = 'ict_demo_version';
    public const SESSION_WARD_KEY = 'ict_demo_ward';
    public const SESSION_MAINTENANCE_KEY = 'ict_demo_maintenance';
    public const DEFAULT_DEMO_WARD = 'Emergency Room';
    public const CONNECTION_NAME = 'ict_demo';

    private static bool $active = false;

    public static function isEligible(?User $user): bool
    {
        return $user !== null && DepartmentRoleResolver::isAdmin($user->department);
    }

    public static function isEnabled(Request $request): bool
    {
        return self::isEligible($request->user())
            && $request->session()->get(self::SESSION_KEY, false) === true;
    }

    /**
     * @return array{active: bool, scope: string, departments: array<int, string>, title: string, message: string, eta: string, enabled_by: ?string, enabled_at: ?string}
     */
    public static function getMaintenanceState(Request $request): array
    {
        $default = [
            'active' => false,
            'scope' => 'all',
            'departments' => [],
            'title' => 'Scheduled System Maintenance',
            'message' => 'RMPH Clearance is temporarily paused while ICT performs system and iHOMIS maintenance.',
            'eta' => '',
            'enabled_by' => null,
            'enabled_at' => null,
        ];

        if (! self::isEnabled($request)) {
            return $default;
        }

        $stored = $request->session()->get(self::SESSION_MAINTENANCE_KEY);
        if (! is_array($stored)) {
            return $default;
        }

        $scope = ($stored['scope'] ?? 'all') === 'selected' ? 'selected' : 'all';
        $departments = self::normalizeMaintenanceDepartments($stored['departments'] ?? []);

        return [
            'active' => (bool) ($stored['active'] ?? false),
            'scope' => $scope,
            'departments' => $departments,
            'title' => trim((string) ($stored['title'] ?? '')) ?: $default['title'],
            'message' => trim((string) ($stored['message'] ?? '')) ?: $default['message'],
            'eta' => trim((string) ($stored['eta'] ?? '')),
            'enabled_by' => $stored['enabled_by'] ?? null,
            'enabled_at' => $stored['enabled_at'] ?? null,
        ];
    }

    public static function isMaintenanceActive(Request $request): bool
    {
        return self::getMaintenanceState($request)['active'] === true;
    }

    /**
     * @param  array{active: bool, scope?: ?string, departments?: array<int, string>, title?: ?string, message?: ?string, eta?: ?string}  $input
     * @return array{active: bool, scope: string, departments: array<int, string>, title: string, message: string, eta: string, enabled_by: ?string, enabled_at: ?string}
     */
    public static function setMaintenanceState(Request $request, array $input): array
    {
        $active = (bool) ($input['active'] ?? false);
        $scope = ($input['scope'] ?? 'all') === 'selected' ? 'selected' : 'all';
        $departments = self::normalizeMaintenanceDepartments($input['departments'] ?? []);
        $title = trim((string) ($input['title'] ?? '')) ?: 'Scheduled System Maintenance';
        $message = trim((string) ($input['message'] ?? ''))
            ?: 'RMPH Clearance is temporarily paused while ICT performs system and iHOMIS maintenance.';
        $eta = trim((string) ($input['eta'] ?? ''));

        $state = [
            'active' => $active,
            'scope' => $scope,
            'departments' => $departments,
            'title' => $title,
            'message' => $message,
            'eta' => $eta,
            'enabled_by' => $active ? ($request->user()?->name ?? 'ICT Admin') : null,
            'enabled_at' => $active ? now('Asia/Manila')->format('M d, Y h:i A') : null,
        ];

        $request->session()->put(self::SESSION_MAINTENANCE_KEY, $state);

        return $state;
    }

    public static function clearMaintenanceState(Request $request): void
    {
        $request->session()->forget(self::SESSION_MAINTENANCE_KEY);
    }

    /**
     * @param  array{active?: bool, scope?: string, departments?: array<int, string>}  $maintenance
     */
    public static function isDepartmentInMaintenance(array $maintenance, string $department): bool
    {
        if (! ($maintenance['active'] ?? false)) {
            return false;
        }

        if (($maintenance['scope'] ?? 'all') === 'all') {
            return true;
        }

        $target = trim($department);
        if ($target === '') {
            return false;
        }

        $targetLower = strtolower($target);
        $isTargetBilling = DepartmentRoleResolver::isBillingDepartment($target);

        foreach ($maintenance['departments'] ?? [] as $selected) {
            $cleanSelected = trim((string) $selected);
            if ($cleanSelected === '') {
                continue;
            }
            if (strtolower($cleanSelected) === $targetLower) {
                return true;
            }
            if (\App\Http\Controllers\BillingController::departmentsMatch($cleanSelected, $target)) {
                return true;
            }
            if ($isTargetBilling && DepartmentRoleResolver::isBillingDepartment($cleanSelected)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  mixed  $departments
     * @return array<int, string>
     */
    private static function normalizeMaintenanceDepartments(mixed $departments): array
    {
        if (! is_array($departments)) {
            return [];
        }

        $seen = [];
        $result = [];
        foreach ($departments as $dept) {
            $clean = trim((string) $dept);
            if ($clean === '' || DepartmentRoleResolver::isAdmin($clean)) {
                continue;
            }
            $key = strtolower($clean);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $result[] = $clean;
        }

        return $result;
    }

    public static function isActive(): bool
    {
        return self::$active;
    }

    public static function setActive(bool $active): void
    {
        self::$active = $active;
    }

    public static function databasePathForUser(User $user): string
    {
        $subDir = app()->runningUnitTests() ? 'framework/testing/ict-demo' : 'app/ict-demo';

        return storage_path("{$subDir}/admin_{$user->id}.sqlite");
    }

    public static function configureConnectionForUser(User $user): string
    {
        $path = self::databasePathForUser($user);
        File::ensureDirectoryExists(dirname($path));

        config([
            'database.connections.' . self::CONNECTION_NAME => [
                'driver' => 'sqlite',
                'database' => $path,
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
        ]);

        return $path;
    }

    public static function ensureInitialized(User $user): void
    {
        $path = self::configureConnectionForUser($user);
        $needsCreate = ! file_exists($path) || filesize($path) === 0;

        if ($needsCreate) {
            touch($path);
        }

        $needsBaseInit = $needsCreate
            || ! Schema::connection(self::CONNECTION_NAME)->hasTable('clearance_transactions')
            || ! Schema::connection(self::CONNECTION_NAME)->hasTable('discharge_slips');

        $needsMigrate = $needsBaseInit
            || ! Schema::connection(self::CONNECTION_NAME)->hasTable('ict_audit_logs')
            || ! Schema::connection(self::CONNECTION_NAME)->hasTable('quality_variances');

        if ($needsMigrate) {
            self::runWithDemoConnection($user, function () use ($user, $needsBaseInit) {
                Artisan::call('migrate', [
                    '--database' => self::CONNECTION_NAME,
                    '--force' => true,
                ]);

                if ($needsBaseInit) {
                    self::seedDemoData($user);
                } else {
                    self::upsertCurrentAdminUser($user);
                    self::seedDemoVariances($user);
                }
            }, false);

            return;
        }

        // Ensure the current ICT Admin user exists in the demo DB for foreign keys without overwriting demo edits
        self::runWithDemoConnection($user, function () use ($user) {
            if (! DB::table('users')->where('id', $user->id)->exists()) {
                self::upsertCurrentAdminUser($user);
            }
        }, false);
    }

    public static function resetForUser(User $user): void
    {
        DB::purge(self::CONNECTION_NAME);
        $path = self::databasePathForUser($user);

        if (file_exists($path)) {
            @unlink($path);
        }

        self::ensureInitialized($user);
    }

    /**
     * Execute a callback while temporarily pointing the default connection at the isolated demo SQLite database.
     */
    public static function runWithDemoConnection(User $user, callable $callback, bool $ensureInitialized = true): mixed
    {
        if ($ensureInitialized) {
            self::ensureInitialized($user);
        } else {
            self::configureConnectionForUser($user);
        }

        $previousDefault = DB::getDefaultConnection();
        $previousConfigDefault = config('database.default');
        $wasActive = self::$active;

        DB::setDefaultConnection(self::CONNECTION_NAME);
        config(['database.default' => self::CONNECTION_NAME]);
        self::$active = true;

        try {
            return $callback();
        } finally {
            self::$active = $wasActive;
            DB::setDefaultConnection($previousDefault);
            config(['database.default' => $previousConfigDefault]);
        }
    }

    /**
     * @return array<int, array{wardcode: string, wardname: string, wardstat: string}>
     */
    public static function demoIhomisWards(): array
    {
        return [
            ['wardcode' => 'ER', 'wardname' => 'EMERGENCY ROOM [DEMO]', 'wardstat' => 'A'],
            ['wardcode' => 'FMSUR', 'wardname' => 'FEMALE SURGICAL WARD [DEMO]', 'wardstat' => 'A'],
            ['wardcode' => 'MLSUR', 'wardname' => 'MALE SURGICAL WARD [DEMO]', 'wardstat' => 'A'],
            ['wardcode' => 'ORW', 'wardname' => 'ORTHOPEDIC WARD [DEMO]', 'wardstat' => 'A'],
            ['wardcode' => 'OBGYN', 'wardname' => 'OB-GYNE WARD [DEMO]', 'wardstat' => 'A'],
            ['wardcode' => 'PDW', 'wardname' => 'PEDIA WARD [DEMO]', 'wardstat' => 'A'],
            ['wardcode' => 'MEDML', 'wardname' => 'MALE MEDICAL WARD [DEMO]', 'wardstat' => 'A'],
            ['wardcode' => 'MEDFM', 'wardname' => 'FEMALE MEDICAL WARD [DEMO]', 'wardstat' => 'A'],
            ['wardcode' => 'MISOM', 'wardname' => 'MEDICAL ISOLATION (MALE) [DEMO]', 'wardstat' => 'A'],
            ['wardcode' => 'MISOF', 'wardname' => 'MEDICAL ISOLATION (FEMALE) [DEMO]', 'wardstat' => 'A'],
            ['wardcode' => 'ICU', 'wardname' => 'INTENSIVE CARE UNIT [DEMO]', 'wardstat' => 'A'],
            ['wardcode' => 'NICU', 'wardname' => 'NEONATAL ICU [DEMO]', 'wardstat' => 'A'],
            ['wardcode' => 'OPD', 'wardname' => 'OUTPATIENT DEPARTMENT [DEMO]', 'wardstat' => 'A'],
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function demoWardOptions(): array
    {
        return [
            'Emergency Room',
            'Surgical Ward',
            'Ortho Ward',
            'OB Ward',
            'Pedia Ward',
            'Male Medical Ward',
            'Female Medical Ward',
            'ICU',
            'NICU',
            'Outpatient',
            'HDU',
        ];
    }

    public static function resolveDemoRoutingTargetWard(string $demoWard): string
    {
        return DepartmentRoleResolver::isHdu($demoWard) ? 'Outpatient' : $demoWard;
    }

    public static function resolveDemoWard(Request $request): string
    {
        $options = self::demoWardOptions();
        $candidate = trim((string) ($request->input('room_ward') ?: $request->session()->get(self::SESSION_WARD_KEY, self::DEFAULT_DEMO_WARD)));

        foreach ($options as $option) {
            if (strcasecmp($option, $candidate) === 0) {
                return $option;
            }
        }

        return self::DEFAULT_DEMO_WARD;
    }

    /**
     * @param  array<int, string>  $enccodes
     * @return array<string, bool>
     */
    public static function demoPhilHealthMap(array $enccodes): array
    {
        $fixtureMap = [
            'DEMO-SUR-2026-0002' => true,
            'DEMO-MED-2026-0004' => true,
            'DEMO-OB-2026-0005' => true,
        ];

        foreach (self::demoEncounterFixtures() as $fixture) {
            if (array_key_exists('is_philhealth', $fixture)) {
                $fixtureMap[$fixture['enccode']] = (bool) $fixture['is_philhealth'];
            }
        }

        $result = [];
        foreach ($enccodes as $enc) {
            $key = (string) $enc;
            if (array_key_exists($key, $fixtureMap)) {
                $result[$key] = $fixtureMap[$key];
            }
        }

        return $result;
    }

    /**
     * Sample iHOMIS encounter fixtures for the ICT Demo Ward routing simulator.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function demoEncounterFixtures(): array
    {
        return [
            [
                'enccode' => 'DEMO-ER-2026-0010',
                'hpercode' => '000000900001010',
                'name' => 'RAMOS, PEDRO A. [DEMO]',
                'toecode' => 'ER',
                'adm_status' => null,
                'ward_code' => 'ER',
                'ward_name' => 'EMERGENCY ROOM [DEMO]',
                'default_disposition' => 'Improved',
                'default_arrival' => now('Asia/Manila')->subHours(3)->format('Y-m-d\TH:i'),
                'target_wards' => ['Emergency Room'],
                'note' => 'Unrouted ER patient',
            ],
            [
                'enccode' => 'DEMO-ER-2026-0003',
                'hpercode' => '000000900001003',
                'name' => 'REYES, CARLOS M. [DEMO]',
                'toecode' => 'ER',
                'adm_status' => null,
                'ward_code' => 'ER',
                'ward_name' => 'EMERGENCY ROOM [DEMO]',
                'default_disposition' => 'Improved',
                'default_arrival' => now('Asia/Manila')->subDay()->format('Y-m-d\TH:i'),
                'target_wards' => ['Emergency Room'],
                'note' => 'Cleared ER patient (ready to print F07)',
            ],
            [
                'enccode' => 'DEMO-SUR-2026-0002',
                'hpercode' => '000000900001002',
                'name' => 'SANTOS, MARIA L. [DEMO]',
                'toecode' => 'ADM',
                'adm_status' => 'A',
                'ward_code' => 'FMSUR',
                'ward_name' => 'FEMALE SURGICAL WARD [DEMO]',
                'default_disposition' => 'Improved',
                'default_arrival' => now('Asia/Manila')->subDays(2)->format('Y-m-d'),
                'target_wards' => ['Surgical Ward'],
                'is_philhealth' => true,
                'has_mgh' => true,
                'quick_pick' => false,
                'note' => 'Routed Surgical patient (PhilHealth)',
            ],
            [
                'enccode' => 'DEMO-SUR-2026-0011',
                'hpercode' => '000000900001011',
                'name' => 'GARCIA, LOURDES B. [DEMO]',
                'toecode' => 'ADM',
                'adm_status' => 'A',
                'ward_code' => 'FMSUR',
                'ward_name' => 'FEMALE SURGICAL WARD [DEMO]',
                'default_disposition' => 'Improved',
                'default_arrival' => now('Asia/Manila')->subDays(2)->format('Y-m-d'),
                'target_wards' => ['Surgical Ward'],
                'is_philhealth' => false,
                'has_mgh' => true,
                'note' => 'Unrouted Surgical patient',
            ],
            [
                'enccode' => 'DEMO-SUR-2026-0019',
                'hpercode' => '000000900001019',
                'name' => 'MENDOZA, CARLOS R. [DEMO]',
                'toecode' => 'ADM',
                'adm_status' => 'A',
                'ward_code' => 'MLSUR',
                'ward_name' => 'MALE SURGICAL WARD [DEMO]',
                'default_disposition' => 'Improved',
                'default_arrival' => now('Asia/Manila')->subDay()->format('Y-m-d'),
                'target_wards' => ['Surgical Ward'],
                'is_philhealth' => true,
                'note' => 'Unrouted Male Surgical patient',
            ],
            [
                'enccode' => 'DEMO-ORT-2026-0012',
                'hpercode' => '000000900001012',
                'name' => 'AQUINO, MARCO S. [DEMO]',
                'toecode' => 'ADM',
                'adm_status' => 'A',
                'ward_code' => 'ORW',
                'ward_name' => 'ORTHOPEDIC WARD [DEMO]',
                'default_disposition' => 'Improved',
                'default_arrival' => now('Asia/Manila')->subDays(3)->format('Y-m-d'),
                'target_wards' => ['Ortho Ward'],
                'is_philhealth' => true,
                'note' => 'Unrouted Ortho patient',
            ],
            [
                'enccode' => 'DEMO-OB-2026-0007',
                'hpercode' => '000000900001007',
                'name' => 'RAMOS, BABY GIRL [DEMO]',
                'toecode' => 'ADM',
                'adm_status' => 'A',
                'ward_code' => 'OBGYN',
                'ward_name' => 'OB-GYNE WARD [DEMO]',
                'default_disposition' => 'Improved',
                'default_arrival' => now('Asia/Manila')->subDay()->format('Y-m-d'),
                'target_wards' => ['OB Ward'],
                'is_philhealth' => true,
                'quick_pick' => false,
                'note' => 'Routed OB patient (PhilHealth)',
            ],
            [
                'enccode' => 'DEMO-OB-2026-0013',
                'hpercode' => '000000900001013',
                'name' => 'CRUZ, ANGELICA C. [DEMO]',
                'toecode' => 'ADM',
                'adm_status' => 'A',
                'ward_code' => 'OBGYN',
                'ward_name' => 'OB-GYNE WARD [DEMO]',
                'default_disposition' => 'Improved',
                'default_arrival' => now('Asia/Manila')->subDays(2)->format('Y-m-d'),
                'target_wards' => ['OB Ward'],
                'is_philhealth' => true,
                'note' => 'Unrouted OB patient',
            ],
            [
                'enccode' => 'DEMO-MED-2026-0014',
                'hpercode' => '000000900001014',
                'name' => 'NAVARRO, DANILO E. [DEMO]',
                'toecode' => 'ADM',
                'adm_status' => 'A',
                'ward_code' => 'MEDML',
                'ward_name' => 'MALE MEDICAL WARD [DEMO]',
                'default_disposition' => 'Improved',
                'default_arrival' => now('Asia/Manila')->subDays(4)->format('Y-m-d'),
                'target_wards' => ['Male Medical Ward'],
                'is_philhealth' => false,
                'note' => 'Unrouted Male Medical patient',
            ],
            [
                'enccode' => 'DEMO-MED-2026-0004',
                'hpercode' => '000000900001004',
                'name' => 'BAUTISTA, ELENA R. [DEMO]',
                'toecode' => 'ADM',
                'adm_status' => 'A',
                'ward_code' => 'MEDFM',
                'ward_name' => 'FEMALE MEDICAL WARD [DEMO]',
                'default_disposition' => 'Improved',
                'default_arrival' => now('Asia/Manila')->subDays(2)->format('Y-m-d'),
                'target_wards' => ['Female Medical Ward'],
                'is_philhealth' => true,
                'note' => 'Cleared Female Medical patient (F07 ready)',
            ],
            [
                'enccode' => 'DEMO-MED-2026-0020',
                'hpercode' => '000000900001020',
                'name' => 'RAMOS, TERESITA L. [DEMO]',
                'toecode' => 'ADM',
                'adm_status' => 'A',
                'ward_code' => 'MEDFM',
                'ward_name' => 'FEMALE MEDICAL WARD [DEMO]',
                'default_disposition' => 'Improved',
                'default_arrival' => now('Asia/Manila')->subDay()->format('Y-m-d'),
                'target_wards' => ['Female Medical Ward'],
                'is_philhealth' => false,
                'has_mgh' => true,
                'note' => 'Unrouted Female Medical patient (Non-PhilHealth)',
            ],
            [
                'enccode' => 'DEMO-PED-2026-0015',
                'hpercode' => '000000900001015',
                'name' => 'LIM, SOFIA K. [DEMO]',
                'toecode' => 'ADM',
                'adm_status' => 'A',
                'ward_code' => 'PDW',
                'ward_name' => 'PEDIA WARD [DEMO]',
                'default_disposition' => 'Improved',
                'default_arrival' => now('Asia/Manila')->subDays(2)->format('Y-m-d'),
                'target_wards' => ['Pedia Ward'],
                'is_philhealth' => true,
                'note' => 'Unrouted Pedia patient',
            ],
            [
                'enccode' => 'DEMO-ICU-2026-0016',
                'hpercode' => '000000900001016',
                'name' => 'FERNANDEZ, LUIS G. [DEMO]',
                'toecode' => 'ADM',
                'adm_status' => 'A',
                'ward_code' => 'ICU',
                'ward_name' => 'INTENSIVE CARE UNIT [DEMO]',
                'default_disposition' => 'Improved',
                'default_arrival' => now('Asia/Manila')->subDays(5)->format('Y-m-d'),
                'target_wards' => ['ICU'],
                'is_philhealth' => false,
                'note' => 'Unrouted ICU patient',
            ],
            [
                'enccode' => 'DEMO-NICU-2026-0017',
                'hpercode' => '000000900001017',
                'name' => 'BABY BOY REYES [DEMO]',
                'toecode' => 'ADM',
                'adm_status' => 'A',
                'ward_code' => 'NICU',
                'ward_name' => 'NEONATAL ICU [DEMO]',
                'default_disposition' => 'Improved',
                'default_arrival' => now('Asia/Manila')->subDays(3)->format('Y-m-d'),
                'target_wards' => ['NICU'],
                'is_philhealth' => true,
                'note' => 'Unrouted NICU patient',
            ],
            [
                'enccode' => 'DEMO-OPD-2026-0018',
                'hpercode' => '000000900001018',
                'name' => 'CASTRO, TERESA F. [DEMO]',
                'toecode' => 'OPD',
                'adm_status' => null,
                'ward_code' => 'OPD',
                'ward_name' => 'OUTPATIENT DEPARTMENT [DEMO]',
                'default_disposition' => 'Improved',
                'default_arrival' => now('Asia/Manila')->format('Y-m-d'),
                'target_wards' => ['Outpatient', 'HDU'],
                'note' => 'Unrouted Outpatient patient',
            ],
        ];
    }

    /**
     * @return array<int, array{hpercode: string, enccode: string, name: string, note: string}>
     */
    public static function demoPatientsForWard(string $wardName): array
    {
        return collect(self::demoEncounterFixtures())
            ->filter(fn (array $item) => ($item['quick_pick'] ?? true) && in_array($wardName, $item['target_wards'], true))
            ->map(fn (array $item) => [
                'hpercode' => $item['hpercode'],
                'enccode' => $item['enccode'],
                'name' => $item['name'],
                'note' => $item['note'],
            ])
            ->values()
            ->all();
    }

    /**
     * Pull all currently admitted demo patients assigned to a specific ward (excluding ER/Outpatient).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function demoAdmittedPatientsForWard(string $wardName): array
    {
        if (! DepartmentRoleResolver::isAdmittedWard($wardName)) {
            return [];
        }

        $allowedCodes = DepartmentRoleResolver::getAllowedIhomisWardCodes($wardName);

        $admittedFixtures = collect(self::demoEncounterFixtures())
            ->filter(function (array $item) use ($wardName, $allowedCodes) {
                if (strtoupper((string) ($item['toecode'] ?? '')) !== 'ADM') {
                    return false;
                }
                if (strtoupper((string) ($item['adm_status'] ?? '')) !== 'A') {
                    return false;
                }

                $wardCode = strtoupper(trim((string) ($item['ward_code'] ?? '')));
                if (! empty($allowedCodes)) {
                    return in_array($wardCode, $allowedCodes, true);
                }

                return DepartmentRoleResolver::isIcu($wardName) || DepartmentRoleResolver::isNicu($wardName);
            })
            ->values();

        $enccodes = $admittedFixtures->pluck('enccode')->all();
        $transactionsByEnccode = empty($enccodes)
            ? collect()
            : ClearanceTransaction::whereIn('enccode', $enccodes)
                ->where('overall_status', '!=', 'Cancelled')
                ->get()
                ->keyBy('enccode');

        return $admittedFixtures
            ->map(function (array $item) use ($transactionsByEnccode) {
                $tx = $transactionsByEnccode->get($item['enccode']);

                return [
                    'enccode' => $item['enccode'],
                    'hpercode' => $item['hpercode'],
                    'name' => $item['name'],
                    'ihomis_ward_code' => $item['ward_code'],
                    'ihomis_ward_name' => $item['ward_name'],
                    'date_admitted' => $item['default_arrival'],
                    'is_philhealth' => array_key_exists('is_philhealth', $item) ? (bool) $item['is_philhealth'] : null,
                    'has_mgh' => (bool) ($item['has_mgh'] ?? false),
                    'is_routed' => (bool) $tx,
                    'routed_ward' => $tx?->room_ward,
                    'overall_status' => $tx?->overall_status,
                ];
            })
            ->sortBy([
                ['is_routed', 'asc'],
                ['has_mgh', 'desc'],
                ['name', 'asc'],
            ])
            ->values()
            ->all();
    }

    /**
     * @return array{patient: ?array<string, mixed>, clearances: array<int, string>}
     */
    public static function lookupDemoPatientForRouting(?string $search, string $stationDepartment): array
    {
        $clean = trim((string) ($search ?? ''));
        if ($clean === '') {
            return ['patient' => null, 'clearances' => []];
        }

        $cleanUpper = strtoupper($clean);
        $fixture = collect(self::demoEncounterFixtures())->first(function (array $item) use ($cleanUpper) {
            return strtoupper($item['enccode']) === $cleanUpper
                || strtoupper($item['hpercode']) === $cleanUpper
                || ltrim($item['hpercode'], '0') === ltrim($cleanUpper, '0');
        });

        if (! $fixture) {
            return ['patient' => null, 'clearances' => []];
        }

        $transaction = ClearanceTransaction::where('enccode', $fixture['enccode'])->first();
        $alreadyRoutedHere = $transaction
            && $transaction->overall_status !== 'Cancelled'
            && strcasecmp(trim((string) $transaction->room_ward), trim($stationDepartment)) === 0;

        $wardAccessError = $alreadyRoutedHere
            ? null
            : DepartmentRoleResolver::evaluateWardAccess(
                $stationDepartment,
                $fixture['toecode'],
                $fixture['ward_code'],
                $fixture['ward_name'],
                true,
                $fixture['adm_status']
            );

        $isErStation = DepartmentRoleResolver::isErWard($stationDepartment);
        $isAdmittedStation = DepartmentRoleResolver::isAdmittedWard($stationDepartment);

        $patient = [
            'enccode' => $fixture['enccode'],
            'hpercode' => $fixture['hpercode'],
            'name' => $fixture['name'],
            'toecode' => $fixture['toecode'],
            'adm_status' => $fixture['adm_status'],
            'ihomis_ward_code' => $fixture['ward_code'],
            'ihomis_ward_name' => $fixture['ward_name'],
            'is_philhealth' => ($isAdmittedStation && array_key_exists('is_philhealth', $fixture))
                ? (bool) $fixture['is_philhealth']
                : null,
            'can_route' => $wardAccessError === null,
            'ward_access_error' => $wardAccessError,
            'is_routed' => ($transaction && $transaction->overall_status !== 'Cancelled') ? true : false,
            'routed_ward' => ($transaction && $transaction->overall_status !== 'Cancelled') ? $transaction->room_ward : null,
            'overall_status' => $transaction ? $transaction->overall_status : null,
            'can_reroute' => (bool) (
                $transaction
                && DepartmentRoleResolver::isAdmittedWard($stationDepartment)
                && in_array($transaction->overall_status, ['Routing in Progress', 'Cleared', 'Archived'], true)
                && strcasecmp(trim((string) $transaction->room_ward), trim($stationDepartment)) === 0
            ),
            'reroute_count' => (int) ($transaction->reroute_count ?? 0),
            'reroute_reason' => $transaction ? $transaction->reroute_reason : null,
            'is_oecb' => $transaction ? (bool) $transaction->is_oecb : null,
            'is_for_procedure' => $transaction ? (bool) $transaction->is_for_procedure : false,
            'procedure_type' => $transaction ? ($transaction->procedure_type ?? '') : '',
            'arrival_datetime' => $transaction && $transaction->arrival_datetime
                ? date($isErStation ? 'Y-m-d\TH:i' : 'Y-m-d', strtotime($transaction->arrival_datetime))
                : $fixture['default_arrival'],
            'disposition' => $transaction ? $transaction->disposition : $fixture['default_disposition'],
            'diagnosis' => $transaction ? ($transaction->diagnosis ?? '') : '',
            'requires_or' => (bool) ($transaction->requires_or ?? false),
            'requires_nicu' => (bool) ($transaction->requires_nicu ?? false),
            'requires_hdu' => (bool) ($transaction->requires_hdu ?? false),
        ];

        $clearances = ClearanceLog::where('enccode', $fixture['enccode'])
            ->pluck('department')
            ->toArray();

        return ['patient' => $patient, 'clearances' => $clearances];
    }

    public static function validateDemoEncounterWardAccess(string $enccode, string $targetWard): ?string
    {
        $fixture = collect(self::demoEncounterFixtures())->first(
            fn (array $item) => strcasecmp($item['enccode'], trim($enccode)) === 0
        );

        if (! $fixture) {
            return null;
        }

        return DepartmentRoleResolver::evaluateWardAccess(
            $targetWard,
            $fixture['toecode'],
            $fixture['ward_code'],
            $fixture['ward_name'],
            true,
            $fixture['adm_status']
        );
    }

    private static function upsertCurrentAdminUser(User $user): void
    {
        $exists = DB::table('users')->where('id', $user->id)->exists();
        $payload = [
            'name' => $user->name,
            'email' => $user->email,
            'department' => 'ICT / Admin',
            'is_online' => true,
            'last_seen_at' => now(),
            'last_login_at' => $user->last_login_at ?? now(),
            'last_ip_address' => '127.0.0.1',
            'updated_at' => now(),
        ];

        if ($exists) {
            DB::table('users')->where('id', $user->id)->update($payload);
        } else {
            DB::table('users')->insert(array_merge($payload, [
                'id' => $user->id,
                'password' => $user->password ?: Hash::make('demo-password-only'),
                'created_at' => now(),
            ]));
        }
    }

    private static function seedDemoData(User $user): void
    {
        self::upsertCurrentAdminUser($user);

        $demoPassword = Hash::make('DemoOnly123!');
        $staffSeeds = [
            ['name' => 'Demo ER Nurse', 'email' => 'demo.er@rmph.local', 'department' => 'Emergency Room', 'is_online' => true, 'mins_ago' => 1],
            ['name' => 'Demo Surgical Clerk', 'email' => 'demo.surgical@rmph.local', 'department' => 'Surgical Ward', 'is_online' => true, 'mins_ago' => 2],
            ['name' => 'Demo OB Nurse', 'email' => 'demo.ob@rmph.local', 'department' => 'OB Ward', 'is_online' => false, 'mins_ago' => 45],
            ['name' => 'Demo Pharmacy Staff', 'email' => 'demo.pharmacy@rmph.local', 'department' => 'Pharmacy', 'is_online' => true, 'mins_ago' => 1],
            ['name' => 'Demo Laboratory Staff', 'email' => 'demo.lab@rmph.local', 'department' => 'Laboratory', 'is_online' => true, 'mins_ago' => 3],
            ['name' => 'Demo Radiology Staff', 'email' => 'demo.radiology@rmph.local', 'department' => 'Radiology', 'is_online' => true, 'mins_ago' => 2],
            ['name' => 'Demo CSR Staff', 'email' => 'demo.csr@rmph.local', 'department' => 'CSR', 'is_online' => false, 'mins_ago' => 90],
            ['name' => 'Demo Cardiopulmonary', 'email' => 'demo.cardio@rmph.local', 'department' => 'Cardiopulmonary', 'is_online' => true, 'mins_ago' => 4],
            ['name' => 'Demo OR Nurse', 'email' => 'demo.or@rmph.local', 'department' => 'OR', 'is_online' => false, 'mins_ago' => 120],
            ['name' => 'Demo Credit Officer', 'email' => 'demo.credit@rmph.local', 'department' => 'Credit and Collection', 'is_online' => true, 'mins_ago' => 2],
            ['name' => 'Demo Billing Officer', 'email' => 'demo.billing@rmph.local', 'department' => 'Billing & Claims', 'is_online' => true, 'mins_ago' => 1],
            ['name' => 'Demo Nursing Supervisor', 'email' => 'demo.supervisor@rmph.local', 'department' => 'Supervisor', 'is_online' => false, 'mins_ago' => 35],
        ];

        $staffByDept = [];
        foreach ($staffSeeds as $seed) {
            if ($seed['email'] === $user->email) {
                continue;
            }
            $created = User::create([
                'name' => $seed['name'],
                'email' => $seed['email'],
                'department' => $seed['department'],
                'password' => $demoPassword,
                'is_online' => $seed['is_online'],
                'last_seen_at' => now()->subMinutes($seed['mins_ago']),
                'last_login_at' => now()->subHours(2),
                'last_ip_address' => '192.168.100.' . rand(20, 99),
            ]);
            $staffByDept[$seed['department']] = $created->id;
        }

        $departments = [
            ['name' => 'Emergency Room', 'category' => 'Ward', 'ihomis_ward_codes' => ['ER']],
            ['name' => 'Surgical Ward', 'category' => 'Ward', 'ihomis_ward_codes' => ['FMSUR', 'MLSUR']],
            ['name' => 'Ortho Ward', 'category' => 'Ward', 'ihomis_ward_codes' => ['ORW']],
            ['name' => 'OB Ward', 'category' => 'Ward', 'ihomis_ward_codes' => ['OBGYN']],
            ['name' => 'Pedia Ward', 'category' => 'Ward', 'ihomis_ward_codes' => ['PDW']],
            ['name' => 'Male Medical Ward', 'category' => 'Ward', 'ihomis_ward_codes' => ['MEDML', 'MISOM', 'MISOF']],
            ['name' => 'Female Medical Ward', 'category' => 'Ward', 'ihomis_ward_codes' => ['MEDFM', 'MISOM', 'MISOF']],
            ['name' => 'ICU', 'category' => 'Ward', 'ihomis_ward_codes' => ['ICU']],
            ['name' => 'NICU', 'category' => 'Ward', 'ihomis_ward_codes' => ['NICU']],
            ['name' => 'Outpatient', 'category' => 'Ward', 'ihomis_ward_codes' => ['OPD']],
            ['name' => 'Pharmacy', 'category' => 'Cost Center', 'ihomis_ward_codes' => null],
            ['name' => 'Laboratory', 'category' => 'Cost Center', 'ihomis_ward_codes' => null],
            ['name' => 'Radiology', 'category' => 'Cost Center', 'ihomis_ward_codes' => null],
            ['name' => 'CSR', 'category' => 'Cost Center', 'ihomis_ward_codes' => null],
            ['name' => 'Cardiopulmonary', 'category' => 'Cost Center', 'ihomis_ward_codes' => null],
            ['name' => 'OR', 'category' => 'Cost Center', 'ihomis_ward_codes' => null],
            ['name' => 'LR/DR', 'category' => 'Cost Center', 'ihomis_ward_codes' => null],
            ['name' => 'HDU', 'category' => 'Cost Center', 'ihomis_ward_codes' => null],
            ['name' => 'Credit and Collection', 'category' => 'Cost Center', 'ihomis_ward_codes' => null],
            ['name' => 'Billing & Claims', 'category' => 'Management', 'ihomis_ward_codes' => null],
            ['name' => 'Supervisor', 'category' => 'Management', 'ihomis_ward_codes' => null],
            ['name' => 'ICT / Admin', 'category' => 'System', 'ihomis_ward_codes' => null],
        ];

        foreach ($departments as $dept) {
            Department::updateOrCreate(
                ['name' => $dept['name']],
                [
                    'category' => $dept['category'],
                    'ihomis_ward_codes' => $dept['ihomis_ward_codes'],
                ]
            );
        }

        $year = now('Asia/Manila')->format('Y');
        $holidays = [
            ['holiday_date' => "{$year}-01-01", 'name' => "New Year's Day", 'created_by' => 'System (PH National)'],
            ['holiday_date' => "{$year}-04-09", 'name' => 'Araw ng Kagitingan', 'created_by' => 'System (PH National)'],
            ['holiday_date' => "{$year}-04-15", 'name' => 'Capiz Foundation Day (Demo)', 'created_by' => $user->name],
            ['holiday_date' => "{$year}-12-25", 'name' => 'Christmas Day', 'created_by' => 'System (PH National)'],
        ];

        foreach ($holidays as $holiday) {
            Holiday::updateOrCreate(
                ['holiday_date' => $holiday['holiday_date']],
                ['name' => $holiday['name'], 'created_by' => $holiday['created_by']]
            );
        }

        // Pick a recent weekday daytime anchor (10:00 AM Asia/Manila) outside holidays so operating-hours turnaround math produces realistic minutes
        $anchor = Carbon::now('Asia/Manila')->subDays(2)->setTime(10, 0, 0);
        while ($anchor->isWeekend() || Holiday::whereDate('holiday_date', $anchor->toDateString())->exists()) {
            $anchor->subDay();
        }
        $anchorUtc = $anchor->copy()->utc();

        $txSpecs = [
            [
                'enccode' => 'DEMO-ER-2026-0001',
                'hospital_number' => '000000900001001',
                'patient_name' => 'DELA CRUZ, JUAN D. [DEMO]',
                'room_ward' => 'Emergency Room',
                'disposition' => 'Improved',
                'diagnosis' => 'Acute Gastroenteritis (Demo)',
                'overall_status' => 'Routing in Progress',
                'is_oecb' => true,
                'has_oxygen' => false,
                'requires_or' => false,
                'requires_nicu' => false,
                'requires_hdu' => false,
                'encoded_by' => 'Demo ER Nurse',
                'started_at' => $anchorUtc->copy()->addHours(1),
                'cleared' => ['Pharmacy' => 7, 'CSR' => 11, 'Laboratory' => 15],
                'pending_remark' => ['department' => 'Radiology', 'remarks' => 'Awaiting chest X-ray film verification (Demo)'],
            ],
            [
                'enccode' => 'DEMO-SUR-2026-0002',
                'hospital_number' => '000000900001002',
                'patient_name' => 'SANTOS, MARIA L. [DEMO]',
                'room_ward' => 'Surgical Ward',
                'disposition' => 'Improved',
                'diagnosis' => 'Post-Op Appendectomy (Demo)',
                'overall_status' => 'Routing in Progress',
                'is_oecb' => false,
                'has_oxygen' => true,
                'oxygen_remarks' => '1 cylinder returned to CSR (Demo)',
                'requires_or' => true,
                'requires_nicu' => false,
                'requires_hdu' => false,
                'encoded_by' => 'Demo Surgical Clerk',
                'started_at' => $anchorUtc->copy()->addMinutes(20),
                'cleared' => ['Pharmacy' => 9, 'Laboratory' => 14, 'OR' => 24],
            ],
            [
                'enccode' => 'DEMO-ER-2026-0003',
                'hospital_number' => '000000900001003',
                'patient_name' => 'REYES, CARLOS M. [DEMO]',
                'room_ward' => 'Emergency Room',
                'disposition' => 'Improved',
                'diagnosis' => 'Hypertensive Urgency (Demo)',
                'overall_status' => 'Cleared',
                'is_oecb' => false,
                'has_oxygen' => false,
                'requires_or' => false,
                'requires_nicu' => false,
                'requires_hdu' => false,
                'encoded_by' => 'Demo ER Nurse',
                'started_at' => $anchorUtc->copy()->subDays(1),
                'cleared' => ['Pharmacy' => 8, 'Laboratory' => 13, 'Radiology' => 21, 'CSR' => 10, 'Cardiopulmonary' => 17],
            ],
            [
                'enccode' => 'DEMO-MED-2026-0004',
                'hospital_number' => '000000900001004',
                'patient_name' => 'BAUTISTA, ELENA R. [DEMO]',
                'room_ward' => 'Female Medical Ward',
                'disposition' => 'Improved',
                'diagnosis' => 'Community Acquired Pneumonia (Demo)',
                'overall_status' => 'Cleared',
                'is_oecb' => false,
                'has_oxygen' => false,
                'requires_or' => false,
                'requires_nicu' => false,
                'requires_hdu' => false,
                'encoded_by' => 'Demo Surgical Clerk',
                'started_at' => $anchorUtc->copy()->subDays(2),
                'cleared' => ['Pharmacy' => 11, 'Laboratory' => 16, 'Radiology' => 26, 'CSR' => 12, 'Cardiopulmonary' => 19, 'Credit and Collection' => 34],
            ],
            [
                'enccode' => 'DEMO-OB-2026-0005',
                'hospital_number' => '000000900001005',
                'patient_name' => 'VILLANUEVA, GRACE P. [DEMO]',
                'room_ward' => 'OB Ward',
                'disposition' => 'Improved',
                'diagnosis' => 'Normal Spontaneous Delivery (Demo)',
                'overall_status' => 'Archived',
                'is_oecb' => false,
                'has_oxygen' => false,
                'requires_or' => false,
                'requires_nicu' => true,
                'requires_hdu' => false,
                'encoded_by' => 'Demo OB Nurse',
                'started_at' => $anchorUtc->copy()->subDays(3),
                'cleared' => ['Pharmacy' => 6, 'Laboratory' => 12, 'Radiology' => 18, 'CSR' => 9, 'Cardiopulmonary' => 15, 'LR/DR' => 22, 'Credit and Collection' => 28],
            ],
            [
                'enccode' => 'DEMO-OPD-2026-0006',
                'hospital_number' => '000000900001006',
                'patient_name' => 'MENDOZA, ROBERTO T. [DEMO]',
                'room_ward' => 'Outpatient',
                'disposition' => 'HAMA',
                'diagnosis' => 'Chronic Kidney Disease Stage 5 (Demo)',
                'overall_status' => 'Cancelled',
                'is_oecb' => false,
                'has_oxygen' => false,
                'requires_or' => false,
                'requires_nicu' => false,
                'requires_hdu' => true,
                'encoded_by' => 'Demo ER Nurse',
                'started_at' => $anchorUtc->copy()->subDays(1),
                'cleared' => [],
            ],
            [
                'enccode' => 'DEMO-OB-2026-0007',
                'hospital_number' => '000000900001007',
                'patient_name' => 'RAMOS, BABY GIRL [DEMO]',
                'room_ward' => 'OB Ward',
                'disposition' => 'Improved',
                'diagnosis' => 'Newborn Observation (Demo)',
                'overall_status' => 'Routing in Progress',
                'is_oecb' => false,
                'has_oxygen' => false,
                'requires_or' => false,
                'requires_nicu' => true,
                'requires_hdu' => false,
                'encoded_by' => 'Demo OB Nurse',
                'started_at' => $anchorUtc->copy()->addMinutes(40),
                'cleared' => ['Pharmacy' => 10, 'Laboratory' => 15],
            ],
            [
                'enccode' => 'DEMO-OPD-2026-0008',
                'hospital_number' => '000000900001008',
                'patient_name' => 'TORRES, MARIO V. [DEMO]',
                'room_ward' => 'Outpatient',
                'disposition' => 'Improved',
                'diagnosis' => 'Maintenance Hemodialysis (Demo)',
                'overall_status' => 'Routing in Progress',
                'is_oecb' => false,
                'has_oxygen' => false,
                'requires_or' => false,
                'requires_nicu' => false,
                'requires_hdu' => true,
                'encoded_by' => 'Demo HDU Nurse',
                'started_at' => $anchorUtc->copy()->addMinutes(50),
                'cleared' => ['Pharmacy' => 8, 'CSR' => 12],
            ],
        ];

        foreach ($txSpecs as $spec) {
            $startedAt = $spec['started_at'];
            $tx = new ClearanceTransaction([
                'enccode' => $spec['enccode'],
                'hospital_number' => $spec['hospital_number'],
                'patient_name' => $spec['patient_name'],
                'room_ward' => $spec['room_ward'],
                'arrival_datetime' => $startedAt->copy()->subHours(4),
                'disposition' => $spec['disposition'],
                'diagnosis' => $spec['diagnosis'],
                'overall_status' => $spec['overall_status'],
                'cleared_at' => in_array($spec['overall_status'], ['Cleared', 'Archived'], true)
                    ? $startedAt->copy()->addMinutes(35)
                    : null,
                'is_oecb' => $spec['is_oecb'],
                'has_oxygen' => $spec['has_oxygen'],
                'oxygen_remarks' => $spec['oxygen_remarks'] ?? null,
                'requires_or' => $spec['requires_or'],
                'requires_nicu' => $spec['requires_nicu'],
                'requires_hdu' => $spec['requires_hdu'],
                'encoded_by' => $spec['encoded_by'],
            ]);
            $tx->created_at = $startedAt;
            $tx->updated_at = $startedAt->copy()->addMinutes(25);
            $tx->save();

            foreach ($spec['cleared'] as $dept => $offsetMinutes) {
                $log = new ClearanceLog([
                    'enccode' => $spec['enccode'],
                    'department' => $dept,
                    'user_id' => $staffByDept[$dept] ?? $user->id,
                    'remarks' => 'Cleared (Demo)',
                ]);
                $logTime = $startedAt->copy()->addMinutes($offsetMinutes);
                $log->created_at = $logTime;
                $log->updated_at = $logTime;
                $log->save();
            }

            if (! empty($spec['pending_remark'])) {
                ClearancePendingRemark::create([
                    'enccode' => $spec['enccode'],
                    'department' => $spec['pending_remark']['department'],
                    'user_id' => $staffByDept[$spec['pending_remark']['department']] ?? $user->id,
                    'remarks' => $spec['pending_remark']['remarks'],
                ]);
            }
        }

        $todayManila = now('Asia/Manila')->toDateString();
        $billingStaffId = $staffByDept['Billing & Claims'] ?? $user->id;
        $slipSeeds = [
            [
                'slip_number' => "BCS-{$year}-90001",
                'form_type' => DischargeSlip::FORM_DISCHARGE,
                'hospital_number' => '000000900001003',
                'enccode' => 'DEMO-ER-2026-0003',
                'patient_name' => 'REYES, CARLOS M. [DEMO]',
                'ward_room' => 'EMERGENCY ROOM',
                'slip_date' => $todayManila,
                'is_philhealth' => true,
                'is_member_dependent' => true,
                'disposition' => 'IMPROVED',
                'status' => DischargeSlip::STATUS_DISCHARGED,
                'ihomis_source' => 'clearance',
                'remarks' => 'Sample issued ER slip (Demo)',
            ],
            [
                'slip_number' => "BCS-{$year}-90002",
                'form_type' => DischargeSlip::FORM_DISCHARGE,
                'hospital_number' => '000000900001004',
                'enccode' => 'DEMO-MED-2026-0004',
                'patient_name' => 'BAUTISTA, ELENA R. [DEMO]',
                'ward_room' => 'FEMALE MEDICAL WARD',
                'slip_date' => $todayManila,
                'is_philhealth' => true,
                'is_indigent' => true,
                'disposition' => 'IMPROVED',
                'status' => DischargeSlip::STATUS_DRAFT,
                'ihomis_source' => 'clearance',
                'remarks' => 'Sample draft slip awaiting final billing (Demo)',
            ],
            [
                'slip_number' => "BCS-F02-{$year}-90001",
                'form_type' => DischargeSlip::FORM_CADAVER,
                'hospital_number' => '000000900001099',
                'enccode' => null,
                'patient_name' => 'TORRES, ANTONIO V. [DEMO]',
                'ward_room' => 'ICU',
                'slip_date' => $todayManila,
                'is_non_philhealth' => true,
                'disposition' => 'DIED',
                'status' => DischargeSlip::STATUS_DISCHARGED,
                'ihomis_source' => 'manual',
                'remarks' => 'Sample F02 cadaver release record (Demo)',
            ],
        ];

        foreach ($slipSeeds as $slipData) {
            $slip = DischargeSlip::create([
                'slip_number' => $slipData['slip_number'],
                'form_type' => $slipData['form_type'],
                'hospital_number' => $slipData['hospital_number'],
                'enccode' => $slipData['enccode'],
                'patient_name' => $slipData['patient_name'],
                'ward_room' => $slipData['ward_room'],
                'slip_date' => $slipData['slip_date'],
                'is_philhealth' => $slipData['is_philhealth'] ?? false,
                'is_non_philhealth' => $slipData['is_non_philhealth'] ?? false,
                'is_member_dependent' => $slipData['is_member_dependent'] ?? false,
                'is_indigent' => $slipData['is_indigent'] ?? false,
                'billing_user_id' => $billingStaffId,
                'billing_staff_name' => 'DEMO BILLING OFFICER',
                'billing_discharge_staff_name' => 'DEMO BILLING OFFICER',
                'billing_discharge_date' => $todayManila,
                'billing_discharge_time' => '14:30',
                'billing_cleared_at' => now()->subMinutes(15),
                'disposition' => $slipData['disposition'],
                'status' => $slipData['status'],
                'ihomis_source' => $slipData['ihomis_source'],
                'remarks' => $slipData['remarks'],
            ]);

            DischargeSlipLog::create([
                'discharge_slip_id' => $slip->id,
                'user_id' => $billingStaffId,
                'action' => $slip->status === DischargeSlip::STATUS_DRAFT ? 'draft_created' : 'issued',
                'payload' => ['demo' => true],
                'created_at' => now()->subMinutes(15),
            ]);
        }

        self::seedDemoVariances($user);
    }

    private static function seedDemoVariances(User $user): void
    {
        if (QualityVariance::query()->exists()) {
            return;
        }

        $year = now('Asia/Manila')->format('Y');
        $today = now('Asia/Manila');

        $seeds = [
            [
                'reference_code' => "QMO-VAR-{$year}-9001",
                'enccode' => 'DEMO-ER-2026-0001',
                'hospital_number' => '000000900001001',
                'patient_name' => 'DELA CRUZ, JUAN D. [DEMO]',
                'room_ward' => 'Emergency Room',
                'department' => 'Radiology',
                'category' => 'Pending Hold',
                'severity' => 'High',
                'status' => 'Open',
                'summary' => 'Chest X-ray film verification delayed >30m (Demo)',
                'root_cause' => 'Shift handover backlog at Radiology reading station.',
                'corrective_action' => 'Assign dedicated ER stat film checker during peak afternoon hours.',
                'assigned_to' => 'Demo Radiology Staff',
                'due_date' => $today->copy()->subDays(2)->toDateString(),
                'resolution_notes' => null,
                'resolved_at' => null,
            ],
            [
                'reference_code' => "QMO-VAR-{$year}-9002",
                'enccode' => 'DEMO-SUR-2026-0002',
                'hospital_number' => '000000900001002',
                'patient_name' => 'SANTOS, MARIA L. [DEMO]',
                'room_ward' => 'Surgical Ward',
                'department' => 'CSR',
                'category' => 'Documentation Gap',
                'severity' => 'Medium',
                'status' => 'Under Review',
                'summary' => 'Oxygen cylinder return remark incomplete at routing (Demo)',
                'root_cause' => 'Ward clerk routed clearance before logging cylinder serial number.',
                'corrective_action' => 'Verify oxygen remark prompt before ward routing submission.',
                'assigned_to' => 'Demo Surgical Clerk',
                'due_date' => $today->copy()->addDays(3)->toDateString(),
                'resolution_notes' => null,
                'resolved_at' => null,
            ],
            [
                'reference_code' => "QMO-VAR-{$year}-9003",
                'enccode' => 'DEMO-MED-2026-0004',
                'hospital_number' => '000000900001004',
                'patient_name' => 'BAUTISTA, ELENA R. [DEMO]',
                'room_ward' => 'Female Medical Ward',
                'department' => 'Credit and Collection',
                'category' => 'SLA Breach',
                'severity' => 'Medium',
                'status' => 'Resolved',
                'summary' => 'Promissory note assessment exceeded 30m target (Demo)',
                'root_cause' => 'Missing PhilHealth indigent attachment during initial billing review.',
                'corrective_action' => 'Pre-check NBB documentation at ward intake.',
                'assigned_to' => 'Demo Credit Officer',
                'due_date' => $today->copy()->subDay()->toDateString(),
                'resolution_notes' => 'Attachment verified and billing clearance completed.',
                'resolved_at' => now()->subHours(5),
            ],
        ];

        foreach ($seeds as $seed) {
            QualityVariance::create([
                'reference_code' => $seed['reference_code'],
                'enccode' => $seed['enccode'],
                'hospital_number' => $seed['hospital_number'],
                'patient_name' => $seed['patient_name'],
                'room_ward' => $seed['room_ward'],
                'department' => $seed['department'],
                'category' => $seed['category'],
                'severity' => $seed['severity'],
                'status' => $seed['status'],
                'summary' => $seed['summary'],
                'root_cause' => $seed['root_cause'],
                'corrective_action' => $seed['corrective_action'],
                'assigned_to' => $seed['assigned_to'],
                'due_date' => $seed['due_date'],
                'resolution_notes' => $seed['resolution_notes'],
                'created_by' => $user->id,
                'updated_by' => $user->id,
                'resolved_by' => $seed['resolved_at'] ? $user->id : null,
                'resolved_at' => $seed['resolved_at'],
            ]);
        }
    }
}
