<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\Department;
use App\Models\Holiday;
use App\Models\ClearanceLog;
use App\Models\ClearanceTransaction;
use App\Models\IctAuditLog;
use App\Models\SystemAnnouncement;
use App\Services\ClearanceTransactionManagementService;
use App\Services\DepartmentRoleResolver;
use App\Services\IctDemoService;
use App\Services\IctOperationsService;
use App\Services\TurnaroundAnalyticsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Inertia;

class AdminController extends Controller
{
    public function __construct(
        private ClearanceTransactionManagementService $transactionService,
        private TurnaroundAnalyticsService $analyticsService,
        private IctOperationsService $operationsService
    ) {}
    public function index(Request $request)
    {
        if ($request->user()->department !== 'ICT / Admin') {
            abort(403, 'Unauthorized action.');
        }

        $staff = User::orderBy('department')->orderBy('name')->get()->map(function ($u) {
            $isOnline = (bool) ($u->is_online && $u->last_seen_at && $u->last_seen_at->gt(now()->subMinutes(5)));
            return [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'department' => $u->department,
                'is_active' => (bool) ($u->is_active ?? true),
                'is_online' => $isOnline,
                'last_seen_at' => $u->last_seen_at ? $u->last_seen_at->toIso8601String() : null,
                'last_seen_human' => $u->last_seen_at ? $u->last_seen_at->diffForHumans() : 'Never logged in',
                'last_login_at' => $u->last_login_at ? $u->last_login_at->toIso8601String() : null,
                'last_ip_address' => $u->last_ip_address,
            ];
        });
        $departments = Department::orderBy('category')->orderBy('name')->get();
        if (IctDemoService::isActive()) {
            $ihomisWards = IctDemoService::demoIhomisWards();
        } else {
            $ihomisWards = [];
            try {
                $ihomisWards = DB::connection('ihomis')
                    ->table('hward')
                    ->orderBy('wardstat')
                    ->orderBy('wardname')
                    ->select(['wardcode', 'wardname', 'wardstat'])
                    ->get()
                    ->map(fn ($w) => [
                        'wardcode' => strtoupper(trim((string) $w->wardcode)),
                        'wardname' => trim((string) $w->wardname),
                        'wardstat' => strtoupper(trim((string) $w->wardstat)),
                    ])
                    ->values()
                    ->all();
            } catch (\Throwable) {
                $ihomisWards = [];
            }
        }

        $holidays = Holiday::orderBy('holiday_date', 'asc')
            ->get()
            ->map(fn (Holiday $h) => [
                'id' => $h->id,
                'holiday_date' => $h->holiday_date?->format('Y-m-d'),
                'name' => $h->name,
                'created_by' => $h->created_by,
            ]);

        $transactions = $this->transactionService->listTransactions(
            $request->input('search'),
            200,
            'created_at'
        );

        $announcementRecord = Schema::hasTable('system_announcements')
            ? SystemAnnouncement::orderByDesc('id')->first()
            : null;

        return Inertia::render('Admin/Index', [
            'staff' => $staff,
            'departments' => $departments,
            'ihomisWards' => $ihomisWards,
            'holidays' => $holidays,
            'transactions' => $transactions,
            'systemHealth' => $this->operationsService->checkSystemHealth($departments, $ihomisWards),
            'announcement' => $announcementRecord ? [
                'title' => $announcementRecord->title,
                'message' => $announcementRecord->message,
                'tone' => $announcementRecord->tone,
                'is_active' => (bool) $announcementRecord->is_active,
                'expires_at' => $announcementRecord->expires_at?->timezone('Asia/Manila')->format('Y-m-d\TH:i'),
                'updated_by' => $announcementRecord->updated_by,
            ] : [
                'title' => '',
                'message' => '',
                'tone' => 'info',
                'is_active' => false,
                'expires_at' => '',
                'updated_by' => null,
            ],
        ]);
    }

    // --- NEW: ANALYTICS ENGINE ---
    public function getAnalytics(Request $request)
    {
        if ($request->user()->department !== 'ICT / Admin') abort(403);

        return response()->json($this->analyticsService->computeAdminAverages(30));
    }

    // --- STAFF MANAGEMENT ---
    public function storeUser(Request $request)
    {
        if ($request->user()->department !== 'ICT / Admin') abort(403);

        $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users,email',
            'password' => 'required|string|min:8|confirmed',
            'department' => 'required|string',
        ]);

        $created = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'password' => \Illuminate\Support\Facades\Hash::make($request->password),
            'department' => $request->department,
            'is_active' => true,
        ]);

        IctOperationsService::recordAudit(
            $request->user(),
            'user.created',
            "Created staff account {$created->name} ({$created->department})",
            'User',
            (string) $created->id,
            ['email' => $created->email, 'department' => $created->department],
            $request->ip()
        );

        return back();
    }

    public function updateUser(Request $request, $id)
    {
        if ($request->user()->department !== 'ICT / Admin') abort(403);

        $request->validate([
            'department' => 'required|string',
            'name' => 'required|string|max:255',
            'email' => 'required|email|unique:users,email,'.$id,
            'password' => 'nullable|string|min:8',
            'is_active' => 'nullable|boolean',
        ]);

        $user = User::findOrFail($id);
        $data = $request->only('name', 'email', 'department');

        if ($request->has('is_active') && (int) $user->id !== (int) $request->user()->id) {
            $data['is_active'] = $request->boolean('is_active');
        }

        if ($request->filled('password')) {
            $data['password'] = \Illuminate\Support\Facades\Hash::make($request->password);
        }

        $user->update($data);

        IctOperationsService::recordAudit(
            $request->user(),
            'user.updated',
            "Updated staff account {$user->name} ({$user->department})",
            'User',
            (string) $user->id,
            ['password_changed' => $request->filled('password'), 'is_active' => (bool) ($user->is_active ?? true)],
            $request->ip()
        );

        return back();
    }

    public function toggleUserActive(Request $request, $id)
    {
        if ($request->user()->department !== 'ICT / Admin') abort(403);

        $user = User::findOrFail($id);
        if ((int) $user->id === (int) $request->user()->id) {
            return back()->withErrors(['user' => 'You cannot deactivate your own currently signed-in account.']);
        }
        if (DepartmentRoleResolver::isAdmin($user->department)) {
            return back()->withErrors(['user' => 'ICT / Admin accounts cannot be deactivated here.']);
        }

        $nextActive = !((bool) ($user->is_active ?? true));
        $user->update([
            'is_active' => $nextActive,
            'is_online' => $nextActive ? $user->is_online : false,
        ]);

        if (!$nextActive && Schema::hasTable('sessions')) {
            DB::table('sessions')->where('user_id', $user->id)->delete();
        }

        IctOperationsService::recordAudit(
            $request->user(),
            $nextActive ? 'user.activated' : 'user.deactivated',
            ($nextActive ? 'Activated' : 'Deactivated') . " staff account {$user->name} ({$user->department})",
            'User',
            (string) $user->id,
            [],
            $request->ip()
        );

        return back();
    }

    public function revokeUserSession(Request $request, $id)
    {
        if ($request->user()->department !== 'ICT / Admin') abort(403);

        $user = User::findOrFail($id);
        if ((int) $user->id === (int) $request->user()->id) {
            return back()->withErrors(['user' => 'Use Log Out to end your own session.']);
        }

        $revokedCount = 0;
        if (Schema::hasTable('sessions')) {
            $revokedCount = DB::table('sessions')->where('user_id', $user->id)->delete();
        }

        $user->forceFill([
            'is_online' => false,
            'remember_token' => Str::random(60),
        ])->save();

        IctOperationsService::recordAudit(
            $request->user(),
            'user.session_revoked',
            "Forced session logout for {$user->name} ({$user->department})",
            'User',
            (string) $user->id,
            ['sessions_cleared' => $revokedCount],
            $request->ip()
        );

        return back();
    }

    public function deleteUser(Request $request, $id)
    {
        if ($request->user()->department !== 'ICT / Admin') abort(403);
        if (IctDemoService::isActive() && (int) $id === (int) $request->user()->id) {
            return back()->withErrors(['user' => 'Cannot delete your active demo session account.']);
        }
        $user = User::findOrFail($id);
        $name = $user->name;
        $dept = $user->department;
        $user->delete();

        IctOperationsService::recordAudit(
            $request->user(),
            'user.deleted',
            "Deleted staff account {$name} ({$dept})",
            'User',
            (string) $id,
            [],
            $request->ip()
        );

        return back();
    }

    // --- DEPARTMENT MANAGEMENT ---
    public function storeDepartment(Request $request)
    {
        if ($request->user()->department !== 'ICT / Admin') abort(403);

        $validated = $request->validate([
            'name' => 'required|string|unique:departments,name',
            'category' => 'required|string',
            'ihomis_ward_codes' => 'nullable|array',
            'ihomis_ward_codes.*' => 'string|max:30',
            'is_24_7' => 'nullable|boolean',
            'open_time' => 'nullable|date_format:H:i',
            'close_time' => 'nullable|date_format:H:i',
        ]);

        $wardCodes = $validated['category'] === 'Ward'
            ? DepartmentRoleResolver::normalizeIhomisWardCodes($validated['ihomis_ward_codes'] ?? [])
            : [];
        $is247 = array_key_exists('is_24_7', $validated) ? (bool) $validated['is_24_7'] : true;

        $dept = Department::create([
            'name' => $validated['name'],
            'category' => $validated['category'],
            'ihomis_ward_codes' => !empty($wardCodes) ? $wardCodes : null,
            'is_24_7' => $is247,
            'open_time' => $is247 ? null : ($validated['open_time'] ?? null),
            'close_time' => $is247 ? null : ($validated['close_time'] ?? null),
        ]);

        IctOperationsService::recordAudit(
            $request->user(),
            'department.created',
            "Created department {$dept->name} ({$dept->category})",
            'Department',
            (string) $dept->id,
            ['ihomis_ward_codes' => $wardCodes, 'is_24_7' => $is247],
            $request->ip()
        );

        return back();
    }

    public function updateDepartment(Request $request, $id)
    {
        if ($request->user()->department !== 'ICT / Admin') abort(403);

        $validated = $request->validate([
            'name' => 'required|string|unique:departments,name,'.$id,
            'category' => 'required|string',
            'ihomis_ward_codes' => 'nullable|array',
            'ihomis_ward_codes.*' => 'string|max:30',
            'is_24_7' => 'nullable|boolean',
            'open_time' => 'nullable|date_format:H:i',
            'close_time' => 'nullable|date_format:H:i',
        ]);

        $dept = Department::findOrFail($id);
        $wardCodes = $validated['category'] === 'Ward'
            ? DepartmentRoleResolver::normalizeIhomisWardCodes($validated['ihomis_ward_codes'] ?? [])
            : [];
        $is247 = array_key_exists('is_24_7', $validated)
            ? (bool) $validated['is_24_7']
            : (bool) ($dept->is_24_7 ?? true);

        $dept->update([
            'name' => $validated['name'],
            'category' => $validated['category'],
            'ihomis_ward_codes' => !empty($wardCodes) ? $wardCodes : null,
            'is_24_7' => $is247,
            'open_time' => $is247 ? null : ($validated['open_time'] ?? $dept->open_time),
            'close_time' => $is247 ? null : ($validated['close_time'] ?? $dept->close_time),
        ]);

        IctOperationsService::recordAudit(
            $request->user(),
            'department.updated',
            "Updated department {$dept->name} ({$dept->category})",
            'Department',
            (string) $dept->id,
            ['ihomis_ward_codes' => $wardCodes, 'is_24_7' => $is247],
            $request->ip()
        );

        return back();
    }

    public function deleteDepartment(Request $request, $id)
    {
        if ($request->user()->department !== 'ICT / Admin') abort(403);
        $dept = Department::findOrFail($id);
        $name = $dept->name;
        $dept->delete();

        IctOperationsService::recordAudit(
            $request->user(),
            'department.deleted',
            "Deleted department {$name}",
            'Department',
            (string) $id,
            [],
            $request->ip()
        );

        return back();
    }

    // --- HOLIDAY MANAGEMENT ---
    public function storeHoliday(Request $request)
    {
        if ($request->user()->department !== 'ICT / Admin') abort(403);

        $validated = $request->validate([
            'holiday_date' => 'required|date_format:Y-m-d|unique:holidays,holiday_date',
            'name' => 'required|string|max:255',
        ], [
            'holiday_date.unique' => 'A holiday is already configured for this date.',
        ]);

        $holiday = Holiday::create([
            'holiday_date' => $validated['holiday_date'],
            'name' => trim($validated['name']),
            'created_by' => $request->user()->name,
        ]);

        IctOperationsService::recordAudit(
            $request->user(),
            'holiday.created',
            "Added holiday {$holiday->name} ({$holiday->holiday_date?->format('Y-m-d')})",
            'Holiday',
            (string) $holiday->id,
            [],
            $request->ip()
        );

        return back();
    }

    public function deleteHoliday(Request $request, $id)
    {
        if ($request->user()->department !== 'ICT / Admin') abort(403);
        $holiday = Holiday::findOrFail($id);
        $label = "{$holiday->name} ({$holiday->holiday_date?->format('Y-m-d')})";
        $holiday->delete();

        IctOperationsService::recordAudit(
            $request->user(),
            'holiday.deleted',
            "Removed holiday {$label}",
            'Holiday',
            (string) $id,
            [],
            $request->ip()
        );

        return back();
    }

    // --- ROUTED PATIENT MANAGEMENT ---
    public function updateTransaction(Request $request, $id)
    {
        if ($request->user()->department !== 'ICT / Admin') abort(403);

        $validated = $this->transactionService->validateUpdatePayload($request);
        $tx = ClearanceTransaction::findOrFail($id);
        $this->transactionService->updateTransaction($tx, $validated);

        IctOperationsService::recordAudit(
            $request->user(),
            'transaction.updated',
            "Edited transaction {$tx->enccode} ({$tx->patient_name})",
            'ClearanceTransaction',
            $tx->enccode,
            ['overall_status' => $validated['overall_status']],
            $request->ip()
        );

        return back();
    }

    public function clearAllCostCenters(Request $request, $id)
    {
        if ($request->user()->department !== 'ICT / Admin') abort(403);

        $tx = ClearanceTransaction::findOrFail($id);

        if ($tx->overall_status === 'Cancelled' || $tx->overall_status === 'Archived') {
            return back();
        }

        $requiredDepartments = BillingController::getRequiredDepartmentsForWard(
            $tx->room_ward,
            (bool) $tx->requires_or,
            (bool) $tx->requires_nicu,
            (bool) $tx->requires_hdu
        );

        $existingLogs = ClearanceLog::where('enccode', $tx->enccode)->get();

        foreach ($requiredDepartments as $dept) {
            if (!BillingController::matchDepartmentLog($dept, $existingLogs)) {
                ClearanceLog::create([
                    'enccode' => $tx->enccode,
                    'department' => $dept,
                    'user_id' => $request->user()->id,
                ]);
            }
        }

        ClearanceController::recalculateStatus($tx->enccode);

        IctOperationsService::recordAudit(
            $request->user(),
            'transaction.clear_all',
            "Auto-cleared all pending cost centers for {$tx->enccode} ({$tx->patient_name})",
            'ClearanceTransaction',
            $tx->enccode,
            [],
            $request->ip()
        );

        return back();
    }

    /**
     * Undo selected cost center clearances for a routed transaction (ICT / Admin only).
     */
    public function undoClearance(Request $request, $id)
    {
        if ($request->user()->department !== 'ICT / Admin') abort(403);

        $tx = ClearanceTransaction::findOrFail($id);

        if ($tx->overall_status === 'Cancelled') {
            return back()->withErrors(['transaction' => 'Cancelled transactions cannot have clearances undone.']);
        }

        $validated = $request->validate([
            'departments' => 'required|array|min:1',
            'departments.*' => 'required|string|max:100',
        ], [
            'departments.required' => 'Select at least one cleared station to undo.',
            'departments.min' => 'Select at least one cleared station to undo.',
        ]);

        $requestedDepts = array_values(array_unique(array_filter(array_map(
            fn ($d) => trim((string) $d),
            $validated['departments']
        ))));

        $removedDepartments = [];
        $previousStatus = $tx->overall_status;

        DB::transaction(function () use ($tx, $requestedDepts, &$removedDepartments) {
            $existingLogs = ClearanceLog::where('enccode', $tx->enccode)->get();
            $logIdsToDelete = [];

            foreach ($existingLogs as $log) {
                $matched = collect($requestedDepts)->contains(
                    fn ($target) => strcasecmp(trim((string) $log->department), $target) === 0
                        || BillingController::departmentsMatch($target, (string) $log->department)
                );
                if ($matched) {
                    $logIdsToDelete[] = $log->id;
                    $removedDepartments[] = (string) $log->department;
                }
            }

            if (!empty($logIdsToDelete)) {
                ClearanceLog::whereIn('id', $logIdsToDelete)->delete();
            }

            if ($tx->overall_status === 'Archived') {
                $tx->update([
                    'overall_status' => 'Routing in Progress',
                    'cleared_at' => null,
                    'billing_received_at' => null,
                    'billing_received_by' => null,
                ]);
            }

            ClearanceController::recalculateStatus($tx->enccode);
        });

        $tx->refresh();

        IctOperationsService::recordAudit(
            $request->user(),
            'transaction.undo_clearance',
            "Undid clearance for {$tx->enccode} ({$tx->patient_name})",
            'ClearanceTransaction',
            $tx->enccode,
            [
                'removed_departments' => array_values(array_unique($removedDepartments)),
                'previous_status' => $previousStatus,
                'new_status' => $tx->overall_status,
            ],
            $request->ip()
        );

        return back();
    }

    public function cancelTransaction(Request $request, $id)
    {
        if ($request->user()->department !== 'ICT / Admin') abort(403);

        $tx = ClearanceTransaction::findOrFail($id);
        $this->transactionService->cancelTransaction($tx);

        IctOperationsService::recordAudit(
            $request->user(),
            'transaction.cancelled',
            "Cancelled transaction {$tx->enccode} ({$tx->patient_name})",
            'ClearanceTransaction',
            $tx->enccode,
            [],
            $request->ip()
        );

        return back();
    }

    public function reactivateTransaction(Request $request, $id)
    {
        if ($request->user()->department !== 'ICT / Admin') abort(403);

        $tx = ClearanceTransaction::findOrFail($id);
        $this->transactionService->reactivateTransaction($tx);

        IctOperationsService::recordAudit(
            $request->user(),
            'transaction.reactivated',
            "Reactivated transaction {$tx->enccode} ({$tx->patient_name})",
            'ClearanceTransaction',
            $tx->enccode,
            [],
            $request->ip()
        );

        return back();
    }

    public function deleteTransaction(Request $request, $id)
    {
        if ($request->user()->department !== 'ICT / Admin') abort(403);

        $tx = ClearanceTransaction::findOrFail($id);
        $enccode = $tx->enccode;
        $patientName = $tx->patient_name;
        $this->transactionService->deleteTransaction($tx);

        IctOperationsService::recordAudit(
            $request->user(),
            'transaction.deleted',
            "Deleted transaction {$enccode} ({$patientName})",
            'ClearanceTransaction',
            $enccode,
            [],
            $request->ip()
        );

        return back();
    }

    // --- ICT OPERATIONS, HEALTH, AUDIT LOGS, ANNOUNCEMENT & BACKUP ---
    public function systemHealth(Request $request)
    {
        if ($request->user()->department !== 'ICT / Admin') abort(403);

        $departments = Department::orderBy('category')->orderBy('name')->get();
        $ihomisWards = IctDemoService::isActive() ? IctDemoService::demoIhomisWards() : [];
        if (!IctDemoService::isActive()) {
            try {
                $ihomisWards = DB::connection('ihomis')
                    ->table('hward')
                    ->orderBy('wardstat')
                    ->orderBy('wardname')
                    ->select(['wardcode', 'wardname', 'wardstat'])
                    ->get()
                    ->map(fn ($w) => [
                        'wardcode' => strtoupper(trim((string) $w->wardcode)),
                        'wardname' => trim((string) $w->wardname),
                        'wardstat' => strtoupper(trim((string) $w->wardstat)),
                    ])
                    ->values()
                    ->all();
            } catch (\Throwable) {
                $ihomisWards = [];
            }
        }

        return response()->json($this->operationsService->checkSystemHealth($departments, $ihomisWards));
    }

    public function errorLogs(Request $request)
    {
        if ($request->user()->department !== 'ICT / Admin') abort(403);

        $level = trim((string) $request->query('level', 'all'));
        $limit = max(10, min(200, (int) $request->query('limit', 100)));

        return response()->json($this->operationsService->readErrorLogTail($limit, $level));
    }

    public function auditLogs(Request $request)
    {
        if ($request->user()->department !== 'ICT / Admin') abort(403);

        if (!Schema::hasTable('ict_audit_logs')) {
            return response()->json(['logs' => []]);
        }

        $action = trim((string) $request->query('action', 'all'));
        $search = trim((string) $request->query('search', ''));

        $query = IctAuditLog::orderByDesc('id');
        if ($action !== '' && $action !== 'all') {
            $query->where('action', 'like', "{$action}%");
        }
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('actor_name', 'like', "%{$search}%")
                    ->orWhere('summary', 'like', "%{$search}%")
                    ->orWhere('target_id', 'like', "%{$search}%")
                    ->orWhere('ip_address', 'like', "%{$search}%");
            });
        }

        $logs = $query->limit(200)->get()->map(fn (IctAuditLog $log) => [
            'id' => $log->id,
            'actor_name' => $log->actor_name,
            'action' => $log->action,
            'target_type' => $log->target_type,
            'target_id' => $log->target_id,
            'summary' => $log->summary,
            'ip_address' => $log->ip_address,
            'created_at_formatted' => $log->created_at?->timezone('Asia/Manila')->format('M d, Y h:i:s A') ?? '—',
        ]);

        return response()->json(['logs' => $logs]);
    }

    public function updateAnnouncement(Request $request)
    {
        if ($request->user()->department !== 'ICT / Admin') abort(403);

        $validated = $request->validate([
            'is_active' => 'required|boolean',
            'tone' => 'required|string|in:info,warning,alert',
            'title' => 'required_if:is_active,true|nullable|string|max:120',
            'message' => 'required_if:is_active,true|nullable|string|max:500',
            'expires_at' => 'nullable|date',
        ]);

        $record = SystemAnnouncement::orderByDesc('id')->first() ?? new SystemAnnouncement();
        $record->fill([
            'title' => trim((string) ($validated['title'] ?? 'System Notice')),
            'message' => trim((string) ($validated['message'] ?? '')),
            'tone' => $validated['tone'],
            'is_active' => (bool) $validated['is_active'],
            'updated_by' => $request->user()->name,
            'expires_at' => !empty($validated['expires_at'])
                ? \Carbon\Carbon::parse($validated['expires_at'], 'Asia/Manila')
                : null,
        ]);
        $record->save();

        IctOperationsService::recordAudit(
            $request->user(),
            $record->is_active ? 'announcement.enabled' : 'announcement.disabled',
            ($record->is_active ? 'Published' : 'Cleared') . " system banner: {$record->title}",
            'SystemAnnouncement',
            (string) $record->id,
            ['tone' => $record->tone],
            $request->ip()
        );

        return back();
    }

    public function diagnosticsPing(Request $request)
    {
        if ($request->user()->department !== 'ICT / Admin') abort(403);

        $departments = Department::orderBy('category')->orderBy('name')->get();
        $health = $this->operationsService->checkSystemHealth($departments, []);

        IctOperationsService::recordAudit(
            $request->user(),
            'diagnostics.ping',
            'Ran non-disruptive ICT system & iHOMIS diagnostics check',
            'System',
            'health',
            [
                'local_db' => $health['local_db']['status'],
                'ihomis_db' => $health['ihomis_db']['status'],
                'broadcast_driver' => $health['broadcast']['driver'],
            ],
            $request->ip()
        );

        return response()->json([
            'ok' => $health['local_db']['status'] === 'ok',
            'health' => $health,
        ]);
    }

    public function downloadBackup(Request $request)
    {
        if ($request->user()->department !== 'ICT / Admin') abort(403);

        $payload = $this->operationsService->buildReadOnlyBackupPayload();

        IctOperationsService::recordAudit(
            $request->user(),
            'backup.exported',
            'Exported read-only JSON database snapshot',
            'Database',
            (string) config('database.default'),
            ['table_count' => count($payload['tables'])],
            $request->ip()
        );

        $filename = 'rmph-clearance-backup-' . now('Asia/Manila')->format('Y-m-d_Hi') . '.json';

        return response()->streamDownload(function () use ($payload) {
            echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        }, $filename, ['Content-Type' => 'application/json; charset=UTF-8']);
    }

    // --- ICT DEMO MODE ---
    public function enableDemo(Request $request)
    {
        if (! DepartmentRoleResolver::isAdmin($request->user()?->department)) {
            abort(403, 'Unauthorized action.');
        }

        IctDemoService::ensureInitialized($request->user());
        $request->session()->put(IctDemoService::SESSION_KEY, true);
        $request->session()->put(
            IctDemoService::SESSION_VERSION_KEY,
            ((int) $request->session()->get(IctDemoService::SESSION_VERSION_KEY, 0)) + 1
        );

        return back();
    }

    public function disableDemo(Request $request)
    {
        if (! DepartmentRoleResolver::isAdmin($request->user()?->department)) {
            abort(403, 'Unauthorized action.');
        }

        IctDemoService::clearMaintenanceState($request);
        $request->session()->forget([
            IctDemoService::SESSION_KEY,
            IctDemoService::SESSION_WARD_KEY,
        ]);

        return back();
    }

    public function resetDemo(Request $request)
    {
        if (! DepartmentRoleResolver::isAdmin($request->user()?->department)) {
            abort(403, 'Unauthorized action.');
        }

        IctDemoService::clearMaintenanceState($request);
        IctDemoService::resetForUser($request->user());
        $request->session()->put(IctDemoService::SESSION_KEY, true);
        $request->session()->put(
            IctDemoService::SESSION_VERSION_KEY,
            ((int) $request->session()->get(IctDemoService::SESSION_VERSION_KEY, 0)) + 1
        );

        return back();
    }

    public function demoWardRouting(Request $request)
    {
        if (! DepartmentRoleResolver::isAdmin($request->user()?->department)) {
            abort(403, 'Unauthorized action.');
        }

        if (! IctDemoService::isEnabled($request)) {
            return redirect()->route('admin.index');
        }

        $demoWard = IctDemoService::resolveDemoWard($request);
        $routingTargetWard = IctDemoService::resolveDemoRoutingTargetWard($demoWard);
        $search = $request->input('search');
        [$activeQueue, $clearedQueue] = ClearanceController::getWardTrackerQueues($routingTargetWard);
        [$incomingNicuPending, $incomingNicuHistory] = DashboardPortalController::buildIncomingStationClearanceQueues($demoWard);
        $admittedPatients = IctDemoService::demoAdmittedPatientsForWard($routingTargetWard);
        $lookup = ClearanceController::lookupPatientForRouting($search, $routingTargetWard);

        return Inertia::render('Dashboard/Ward', [
            'searchQuery' => $search ?? '',
            'routingTargetWard' => $routingTargetWard,
            'patient' => $lookup['patient'],
            'clearances' => $lookup['clearances'],
            'activeQueue' => $activeQueue,
            'clearedQueue' => $clearedQueue,
            'admittedPatients' => $admittedPatients,
            'incomingClearancePending' => $incomingNicuPending,
            'incomingClearanceHistory' => $incomingNicuHistory,
            'incomingNicuPending' => $incomingNicuPending,
            'incomingNicuHistory' => $incomingNicuHistory,
            'demoWard' => $demoWard,
            'demoWardOptions' => IctDemoService::demoWardOptions(),
            'demoQuickPatients' => IctDemoService::demoPatientsForWard($demoWard),
        ]);
    }

    public function setDemoWard(Request $request)
    {
        if (! DepartmentRoleResolver::isAdmin($request->user()?->department)) {
            abort(403, 'Unauthorized action.');
        }

        if (! IctDemoService::isEnabled($request)) {
            return redirect()->route('admin.index');
        }

        $validated = $request->validate([
            'ward' => 'required|string|in:' . implode(',', IctDemoService::demoWardOptions()),
        ]);

        $request->session()->put(IctDemoService::SESSION_WARD_KEY, $validated['ward']);

        return redirect()->route('admin.demo.ward');
    }

    public function updateDemoMaintenance(Request $request)
    {
        if (! DepartmentRoleResolver::isAdmin($request->user()?->department)) {
            abort(403, 'Unauthorized action.');
        }

        if (! IctDemoService::isEnabled($request)) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Maintenance Mode is only available while Demo Mode is active.',
                ], 422);
            }

            return back()->withErrors([
                'maintenance' => 'Maintenance Mode is only available while Demo Mode is active.',
            ]);
        }

        $validated = $request->validate([
            'active' => 'required|boolean',
            'scope' => 'nullable|string|in:all,selected',
            'departments' => 'nullable|array',
            'departments.*' => 'string|max:120',
            'title' => 'nullable|string|max:120',
            'message' => 'nullable|string|max:500',
            'eta' => 'nullable|string|max:80',
        ]);

        $scope = ($validated['scope'] ?? 'all') === 'selected' ? 'selected' : 'all';
        $departments = $validated['departments'] ?? [];

        if ($validated['active'] && $scope === 'selected' && empty(array_filter(array_map('trim', $departments)))) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Select at least one department or choose All Departments.',
                    'errors' => ['departments' => ['Select at least one department or choose All Departments.']],
                ], 422);
            }

            return back()->withErrors([
                'departments' => 'Select at least one department or choose All Departments.',
            ]);
        }

        $state = IctDemoService::setMaintenanceState($request, $validated);

        $scopeSummary = $state['scope'] === 'selected'
            ? implode(', ', $state['departments'])
            : 'All Departments';

        IctOperationsService::recordAudit(
            $request->user(),
            $state['active'] ? 'demo.maintenance.enabled' : 'demo.maintenance.disabled',
            $state['active']
                ? "Enabled Demo Maintenance Mode ({$scopeSummary})"
                : 'Disabled Demo Maintenance Mode',
            'System',
            'demo-maintenance',
            [
                'active' => $state['active'],
                'scope' => $state['scope'],
                'departments' => $state['departments'],
                'eta' => $state['eta'],
            ],
            $request->ip()
        );

        if ($request->expectsJson()) {
            return response()->json(['maintenance' => $state]);
        }

        return back();
    }

    public function demoMaintenancePreview(Request $request)
    {
        if (! DepartmentRoleResolver::isAdmin($request->user()?->department)) {
            abort(403, 'Unauthorized action.');
        }

        if (! IctDemoService::isEnabled($request)) {
            return redirect()->route('admin.index');
        }

        return Inertia::render('Demo/Maintenance', [
            'maintenance' => IctDemoService::getMaintenanceState($request),
            'attemptedPath' => null,
            'currentDemoWard' => IctDemoService::resolveDemoWard($request),
            'demoWardOptions' => IctDemoService::demoWardOptions(),
            'isPreview' => true,
        ]);
    }
}
