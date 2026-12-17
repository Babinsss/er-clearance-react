<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\Department;
use App\Models\Holiday;
use App\Models\ClearanceLog;
use App\Models\ClearanceTransaction;
use App\Services\ClearanceTransactionManagementService;
use App\Services\DepartmentRoleResolver;
use App\Services\IctDemoService;
use App\Services\TurnaroundAnalyticsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class AdminController extends Controller
{
    public function __construct(
        private ClearanceTransactionManagementService $transactionService,
        private TurnaroundAnalyticsService $analyticsService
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

        return Inertia::render('Admin/Index', [
            'staff' => $staff,
            'departments' => $departments,
            'ihomisWards' => $ihomisWards,
            'holidays' => $holidays,
            'transactions' => $transactions,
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

        User::create([
            'name' => $request->name,
            'email' => $request->email,
            'password' => \Illuminate\Support\Facades\Hash::make($request->password),
            'department' => $request->department,
        ]);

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
        ]);

        $user = User::findOrFail($id);
        $data = $request->only('name', 'email', 'department');

        if ($request->filled('password')) {
            $data['password'] = \Illuminate\Support\Facades\Hash::make($request->password);
        }

        $user->update($data);
        return back();
    }

    public function deleteUser(Request $request, $id)
    {
        if ($request->user()->department !== 'ICT / Admin') abort(403);
        if (IctDemoService::isActive() && (int) $id === (int) $request->user()->id) {
            return back()->withErrors(['user' => 'Cannot delete your active demo session account.']);
        }
        User::findOrFail($id)->delete();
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
        ]);

        $wardCodes = $validated['category'] === 'Ward'
            ? DepartmentRoleResolver::normalizeIhomisWardCodes($validated['ihomis_ward_codes'] ?? [])
            : [];

        Department::create([
            'name' => $validated['name'],
            'category' => $validated['category'],
            'ihomis_ward_codes' => !empty($wardCodes) ? $wardCodes : null,
        ]);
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
        ]);

        $wardCodes = $validated['category'] === 'Ward'
            ? DepartmentRoleResolver::normalizeIhomisWardCodes($validated['ihomis_ward_codes'] ?? [])
            : [];

        Department::findOrFail($id)->update([
            'name' => $validated['name'],
            'category' => $validated['category'],
            'ihomis_ward_codes' => !empty($wardCodes) ? $wardCodes : null,
        ]);
        return back();
    }

    public function deleteDepartment(Request $request, $id)
    {
        if ($request->user()->department !== 'ICT / Admin') abort(403);
        Department::findOrFail($id)->delete();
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

        Holiday::create([
            'holiday_date' => $validated['holiday_date'],
            'name' => trim($validated['name']),
            'created_by' => $request->user()->name,
        ]);

        return back();
    }

    public function deleteHoliday(Request $request, $id)
    {
        if ($request->user()->department !== 'ICT / Admin') abort(403);
        Holiday::findOrFail($id)->delete();
        return back();
    }

    // --- ROUTED PATIENT MANAGEMENT ---
    public function updateTransaction(Request $request, $id)
    {
        if ($request->user()->department !== 'ICT / Admin') abort(403);

        $validated = $this->transactionService->validateUpdatePayload($request);
        $tx = ClearanceTransaction::findOrFail($id);
        $this->transactionService->updateTransaction($tx, $validated);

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

        return back();
    }

    public function cancelTransaction(Request $request, $id)
    {
        if ($request->user()->department !== 'ICT / Admin') abort(403);

        $tx = ClearanceTransaction::findOrFail($id);
        $this->transactionService->cancelTransaction($tx);

        return back();
    }

    public function reactivateTransaction(Request $request, $id)
    {
        if ($request->user()->department !== 'ICT / Admin') abort(403);

        $tx = ClearanceTransaction::findOrFail($id);
        $this->transactionService->reactivateTransaction($tx);

        return back();
    }

    public function deleteTransaction(Request $request, $id)
    {
        if ($request->user()->department !== 'ICT / Admin') abort(403);

        $tx = ClearanceTransaction::findOrFail($id);
        $this->transactionService->deleteTransaction($tx);

        return back();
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

        $request->session()->forget(IctDemoService::SESSION_KEY);

        return back();
    }

    public function resetDemo(Request $request)
    {
        if (! DepartmentRoleResolver::isAdmin($request->user()?->department)) {
            abort(403, 'Unauthorized action.');
        }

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
}
