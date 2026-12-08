<?php

namespace App\Http\Controllers;

use App\Models\ClearanceTransaction;
use App\Models\DischargeSlip;
use App\Models\DischargeSlipLog;
use App\Models\User;
use App\Services\DepartmentRoleResolver;
use App\Services\DischargeExcelExporter;
use App\Services\DischargeFormatters;
use App\Services\DischargeIhomisService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class DischargeSlipController extends Controller
{
    public function __construct(
        private readonly DischargeIhomisService $ihomisService,
        private readonly DischargeExcelExporter $excelExporter,
    ) {
    }

    /**
     * Enabled for Billing & Claims staff, Head of Billing & Claims, and ICT / Admin.
     */
    public static function canAccess(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        return DepartmentRoleResolver::isBillingDepartment($user->department)
            || DepartmentRoleResolver::isAdmin($user->department);
    }

    private function authorizeAccess(Request $request): User
    {
        $user = $request->user();
        if (! self::canAccess($user)) {
            abort(403, 'Unauthorized access to Discharge Slip.');
        }

        return $user;
    }

    public function index(Request $request): JsonResponse
    {
        $this->authorizeAccess($request);

        $status = (string) $request->query('status', 'all');
        if (! in_array($status, [
            'all',
            DischargeSlip::STATUS_DRAFT,
            DischargeSlip::STATUS_PENDING_WARD,
            DischargeSlip::STATUS_DISCHARGED,
            DischargeSlip::STATUS_CANCELLED,
        ], true)) {
            $status = 'all';
        }

        $search = trim((string) $request->query('search', ''));
        $philhealth = (string) $request->query('philhealth', 'all');
        $disposition = (string) $request->query('disposition', 'all');
        $ward = trim((string) $request->query('ward', 'all'));
        $period = (string) $request->query('period', 'all');
        $month = (string) $request->query('month', now('Asia/Manila')->format('Y-m'));
        $perPage = (int) $request->query('per_page', 50);
        if (! in_array($perPage, [25, 50, 100], true)) {
            $perPage = 50;
        }

        $query = DischargeSlip::query()
            ->with(['billingUser:id,name', 'nurseUser:id,name', 'logs.user:id,name'])
            ->orderByDesc('id');

        if ($status === DischargeSlip::STATUS_DISCHARGED) {
            $query->whereIn('status', [DischargeSlip::STATUS_DISCHARGED, DischargeSlip::STATUS_PENDING_WARD]);
        } elseif ($status !== 'all') {
            $query->where('status', $status);
        }

        if (in_array($period, ['today', '7days', 'monthly'], true)) {
            [$startDate, $endDate] = $this->resolvePeriodRange($period, $month);
            $query->whereDate('slip_date', '>=', $startDate)
                ->whereDate('slip_date', '<=', $endDate);
        }

        $this->applySharedFilters($query, $philhealth, $disposition, $ward, $search);

        $paginator = $query->paginate($perPage);

        $stats = [
            'issued_today' => DischargeSlip::whereNotIn('status', [DischargeSlip::STATUS_DRAFT, DischargeSlip::STATUS_CANCELLED])
                ->whereDate('created_at', now('Asia/Manila')->toDateString())
                ->count(),
            'discharged' => DischargeSlip::whereIn('status', [DischargeSlip::STATUS_DISCHARGED, DischargeSlip::STATUS_PENDING_WARD])->count(),
            'draft' => DischargeSlip::where('status', DischargeSlip::STATUS_DRAFT)->count(),
            'total' => DischargeSlip::where('status', '!=', DischargeSlip::STATUS_CANCELLED)->count(),
        ];

        return response()->json([
            'slips' => $paginator->items(),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem() ?? 0,
                'to' => $paginator->lastItem() ?? 0,
            ],
            'stats' => $stats,
            'dispositions' => DischargeSlip::DISPOSITIONS,
            'wards' => $this->distinctWards(),
        ]);
    }

    public function quickPicks(Request $request): JsonResponse
    {
        $this->authorizeAccess($request);

        return response()->json($this->ihomisService->getQuickPicks());
    }

    public function lookup(Request $request): JsonResponse
    {
        $this->authorizeAccess($request);

        $query = trim((string) ($request->query('query', $request->query('hospital_number', ''))));
        $enccode = $request->query('enccode');

        if ($query === '' && (! is_string($enccode) || trim($enccode) === '')) {
            return response()->json([
                'detail' => 'Enter a Hospital Number or Encounter Code before searching.',
            ], 422);
        }

        $patient = $this->ihomisService->lookupPatient(
            $query,
            is_string($enccode) ? $enccode : null,
        );

        if ($patient === null) {
            $label = $query !== '' ? $query : (string) $enccode;

            return response()->json([
                'detail' => "No patient found for '{$label}'.",
            ], 404);
        }

        return response()->json($patient);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $this->authorizeAccess($request);

        $data = $this->validateSlipPayload($request, true);
        $requestedStatus = $data['status'] ?? DischargeSlip::STATUS_DISCHARGED;
        $targetStatus = $requestedStatus === DischargeSlip::STATUS_DRAFT
            ? DischargeSlip::STATUS_DRAFT
            : DischargeSlip::STATUS_DISCHARGED;

        if ($targetStatus === DischargeSlip::STATUS_DISCHARGED && ! ($data['is_philhealth'] ?? false) && ! ($data['is_non_philhealth'] ?? false)) {
            return response()->json([
                'message' => 'Select PhilHealth or Non-PhilHealth before issuing.',
                'errors' => ['membership' => ['Select PhilHealth or Non-PhilHealth before issuing.']],
            ], 422);
        }

        $slip = DB::transaction(function () use ($data, $user, $targetStatus) {
            [, $paddedHosp] = DischargeFormatters::normalizeHospitalNumber($data['hospital_number'], 15);
            $hospNumber = $paddedHosp !== '' ? $paddedHosp : trim($data['hospital_number']);

            $billingDischargeDate = filled($data['billing_discharge_date'] ?? null)
                ? $data['billing_discharge_date']
                : null;
            $billingDischargeTime = filled($data['billing_discharge_time'] ?? null)
                ? trim((string) $data['billing_discharge_time'])
                : null;
            $billingDischargeStaff = filled($data['billing_discharge_staff_name'] ?? null)
                ? mb_strtoupper(trim((string) $data['billing_discharge_staff_name']))
                : null;

            $slip = DischargeSlip::create([
                'slip_number' => DischargeSlip::nextSlipNumber(),
                'hospital_number' => $hospNumber,
                'enccode' => filled($data['enccode'] ?? null) ? trim((string) $data['enccode']) : null,
                'patient_name' => mb_strtoupper(trim($data['patient_name'])),
                'ward_room' => filled($data['ward_room'] ?? null) ? mb_strtoupper(trim((string) $data['ward_room'])) : null,
                'slip_date' => $data['slip_date'],
                'is_philhealth' => (bool) ($data['is_philhealth'] ?? false),
                'is_non_philhealth' => (bool) ($data['is_non_philhealth'] ?? false),
                'is_member_dependent' => (bool) ($data['is_member_dependent'] ?? false),
                'is_indigent' => (bool) ($data['is_indigent'] ?? false),
                'billing_user_id' => $user->id,
                'billing_staff_name' => mb_strtoupper(trim($data['billing_staff_name'])),
                'billing_discharge_staff_name' => $billingDischargeStaff,
                'billing_discharge_date' => $billingDischargeDate,
                'billing_discharge_time' => $billingDischargeTime,
                'billing_cleared_at' => $targetStatus === DischargeSlip::STATUS_DISCHARGED ? now() : null,
                'disposition' => filled($data['disposition'] ?? null) ? $data['disposition'] : null,
                'status' => $targetStatus,
                'ihomis_source' => $data['ihomis_source'] ?? 'manual',
                'remarks' => filled($data['remarks'] ?? null) ? trim((string) $data['remarks']) : null,
            ]);

            DischargeSlipLog::create([
                'discharge_slip_id' => $slip->id,
                'user_id' => $user->id,
                'action' => $targetStatus === DischargeSlip::STATUS_DRAFT ? 'draft_created' : 'issued',
                'payload' => [
                    'slip_number' => $slip->slip_number,
                    'hospital_number' => $slip->hospital_number,
                    'status' => $slip->status,
                ],
                'created_at' => now(),
            ]);

            return $slip->load(['billingUser:id,name', 'nurseUser:id,name', 'logs.user:id,name']);
        });

        $statusLabel = $slip->status === DischargeSlip::STATUS_DRAFT ? 'Draft' : 'Discharged';

        return response()->json([
            'slip' => $slip,
            'message' => "Discharge Slip {$slip->slip_number} saved ({$statusLabel}).",
        ], 201);
    }

    public function updateBilling(Request $request, DischargeSlip $dischargeSlip): JsonResponse
    {
        $user = $this->authorizeAccess($request);

        if ($dischargeSlip->status === DischargeSlip::STATUS_CANCELLED) {
            return response()->json([
                'message' => 'Voided slips cannot be edited.',
            ], 422);
        }

        $data = $this->validateSlipPayload($request, false);
        $requestedStatus = $data['status'] ?? $dischargeSlip->status;
        $nextStatus = $requestedStatus === DischargeSlip::STATUS_DRAFT
            ? DischargeSlip::STATUS_DRAFT
            : DischargeSlip::STATUS_DISCHARGED;

        if ($nextStatus === DischargeSlip::STATUS_DISCHARGED && ! ($data['is_philhealth'] ?? false) && ! ($data['is_non_philhealth'] ?? false)) {
            return response()->json([
                'message' => 'Select PhilHealth or Non-PhilHealth before issuing.',
                'errors' => ['membership' => ['Select PhilHealth or Non-PhilHealth before issuing.']],
            ], 422);
        }

        DB::transaction(function () use ($dischargeSlip, $data, $user, $nextStatus) {
            $dischargeSlip->update([
                'enccode' => filled($data['enccode'] ?? null) ? trim((string) $data['enccode']) : $dischargeSlip->enccode,
                'patient_name' => mb_strtoupper(trim($data['patient_name'])),
                'ward_room' => filled($data['ward_room'] ?? null) ? mb_strtoupper(trim((string) $data['ward_room'])) : null,
                'slip_date' => $data['slip_date'],
                'is_philhealth' => (bool) ($data['is_philhealth'] ?? false),
                'is_non_philhealth' => (bool) ($data['is_non_philhealth'] ?? false),
                'is_member_dependent' => (bool) ($data['is_member_dependent'] ?? false),
                'is_indigent' => (bool) ($data['is_indigent'] ?? false),
                'billing_staff_name' => mb_strtoupper(trim($data['billing_staff_name'])),
                'billing_discharge_staff_name' => filled($data['billing_discharge_staff_name'] ?? null)
                    ? mb_strtoupper(trim((string) $data['billing_discharge_staff_name']))
                    : null,
                'billing_discharge_date' => filled($data['billing_discharge_date'] ?? null)
                    ? $data['billing_discharge_date']
                    : null,
                'billing_discharge_time' => filled($data['billing_discharge_time'] ?? null)
                    ? trim((string) $data['billing_discharge_time'])
                    : null,
                'billing_cleared_at' => $nextStatus === DischargeSlip::STATUS_DISCHARGED
                    ? ($dischargeSlip->billing_cleared_at ?? now())
                    : $dischargeSlip->billing_cleared_at,
                'disposition' => filled($data['disposition'] ?? null) ? $data['disposition'] : null,
                'status' => $nextStatus,
                'remarks' => filled($data['remarks'] ?? null) ? trim((string) $data['remarks']) : null,
            ]);

            DischargeSlipLog::create([
                'discharge_slip_id' => $dischargeSlip->id,
                'user_id' => $user->id,
                'action' => 'billing_updated',
                'payload' => ['status' => $nextStatus],
                'created_at' => now(),
            ]);
        });

        $dischargeSlip->load(['billingUser:id,name', 'nurseUser:id,name', 'logs.user:id,name']);

        return response()->json([
            'slip' => $dischargeSlip,
            'message' => "Updated Billing details for {$dischargeSlip->slip_number}.",
        ]);
    }

    public function wardRelease(Request $request, DischargeSlip $dischargeSlip): JsonResponse
    {
        $user = $this->authorizeAccess($request);

        if ($dischargeSlip->status !== DischargeSlip::STATUS_PENDING_WARD) {
            return response()->json([
                'message' => 'Only In Ward slips can be marked as Discharged.',
            ], 422);
        }

        $validated = $request->validate([
            'nurse_staff_name' => ['required', 'string', 'max:255'],
            'ward_discharge_date' => ['required', 'date'],
            'ward_discharge_time' => ['required', 'string', 'max:20'],
            'disposition' => ['nullable', Rule::in(DischargeSlip::DISPOSITIONS)],
        ]);

        DB::transaction(function () use ($dischargeSlip, $validated, $user) {
            $dischargeSlip->update([
                'nurse_user_id' => $user->id,
                'nurse_staff_name' => mb_strtoupper(trim($validated['nurse_staff_name'])),
                'ward_discharge_date' => $validated['ward_discharge_date'],
                'ward_discharge_time' => trim($validated['ward_discharge_time']),
                'ward_released_at' => now(),
                'disposition' => filled($validated['disposition'] ?? null)
                    ? $validated['disposition']
                    : $dischargeSlip->disposition,
                'status' => DischargeSlip::STATUS_DISCHARGED,
            ]);

            DischargeSlipLog::create([
                'discharge_slip_id' => $dischargeSlip->id,
                'user_id' => $user->id,
                'action' => 'ward_released',
                'payload' => [
                    'nurse_staff_name' => $dischargeSlip->nurse_staff_name,
                    'ward_discharge_date' => $validated['ward_discharge_date'],
                    'ward_discharge_time' => $validated['ward_discharge_time'],
                ],
                'created_at' => now(),
            ]);
        });

        $dischargeSlip->load(['billingUser:id,name', 'nurseUser:id,name', 'logs.user:id,name']);

        return response()->json([
            'slip' => $dischargeSlip,
            'message' => "{$dischargeSlip->slip_number} marked as Discharged (Ward Released).",
        ]);
    }

    public function cancel(Request $request, DischargeSlip $dischargeSlip): JsonResponse
    {
        $user = $this->authorizeAccess($request);

        if ($dischargeSlip->status === DischargeSlip::STATUS_CANCELLED) {
            return response()->json([
                'message' => 'This slip is already voided.',
            ], 422);
        }

        $validated = $request->validate([
            'cancelled_reason' => ['required', 'string', 'max:500'],
        ]);

        DB::transaction(function () use ($dischargeSlip, $validated, $user) {
            $dischargeSlip->update([
                'status' => DischargeSlip::STATUS_CANCELLED,
                'cancelled_reason' => trim($validated['cancelled_reason']),
                'cancelled_by' => $user->id,
                'cancelled_at' => now(),
            ]);

            DischargeSlipLog::create([
                'discharge_slip_id' => $dischargeSlip->id,
                'user_id' => $user->id,
                'action' => 'cancelled',
                'payload' => ['reason' => $validated['cancelled_reason']],
                'created_at' => now(),
            ]);
        });

        $dischargeSlip->load(['billingUser:id,name', 'nurseUser:id,name', 'logs.user:id,name']);

        return response()->json([
            'slip' => $dischargeSlip,
            'message' => "Discharge Slip {$dischargeSlip->slip_number} voided.",
        ]);
    }

    public function destroy(Request $request, DischargeSlip $dischargeSlip): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        if (! $user || ! DepartmentRoleResolver::isAdmin($user->department)) {
            abort(403, 'Only ICT / Admin can delete discharge slip entries.');
        }

        $slipNumber = $dischargeSlip->slip_number;
        $patientName = $dischargeSlip->patient_name;

        DB::transaction(function () use ($dischargeSlip) {
            $dischargeSlip->logs()->delete();
            $dischargeSlip->delete();
        });

        $message = "Discharge Slip {$slipNumber} for {$patientName} deleted.";

        if ($request->expectsJson()) {
            return response()->json([
                'message' => $message,
            ]);
        }

        return back()->with('success', $message);
    }

    public function print(Request $request, DischargeSlip $dischargeSlip): InertiaResponse
    {
        $this->authorizeAccess($request);
        $layout = $request->query('layout', '2up') === 'half' ? 'half' : '2up';

        return Inertia::render('Billing/PrintDischargeSlip', [
            'slip' => $dischargeSlip,
            'layout' => $layout,
        ]);
    }

    /**
     * Direct 2-up print from Billing queues without archiving the ClearanceTransaction.
     */
    public function quickPrint(Request $request): InertiaResponse
    {
        $user = $this->authorizeAccess($request);

        $enccode = trim((string) $request->query('enccode', ''));
        $hospitalNumber = trim((string) $request->query('hospital_number', ''));

        if ($enccode === '' && $hospitalNumber === '') {
            abort(404, 'Patient encounter not specified.');
        }

        $slip = $enccode !== ''
            ? DischargeSlip::query()
                ->where('enccode', $enccode)
                ->where('status', '!=', DischargeSlip::STATUS_CANCELLED)
                ->latest('id')
                ->first()
            : null;

        if (! $slip) {
            $lookup = $this->ihomisService->lookupPatient($hospitalNumber, $enccode !== '' ? $enccode : null);
            $tx = $enccode !== '' ? ClearanceTransaction::where('enccode', $enccode)->first() : null;

            if (! $lookup && ! $tx) {
                abort(404, 'Patient record not found.');
            }

            $selected = $lookup['selected_encounter'] ?? null;
            $resolvedHosp = (string) ($lookup['hospital_number'] ?? $tx?->hospital_number ?? $hospitalNumber);
            [, $paddedHosp] = DischargeFormatters::normalizeHospitalNumber($resolvedHosp, 15);
            $finalHosp = $paddedHosp !== '' ? $paddedHosp : trim($resolvedHosp);

            $wardRoom = trim((string) ($selected['ward_room'] ?? $tx?->room_ward ?? ''));
            $isEr = $selected !== null
                ? (bool) ($selected['is_er'] ?? false)
                : DepartmentRoleResolver::isErWard($wardRoom);

            $disposition = (string) ($selected['disposition'] ?? '');
            if ($disposition === '' && $tx) {
                $disposition = DischargeFormatters::mapDisposition($tx->disposition);
            }

            $nowManila = now('Asia/Manila');
            $staffName = mb_strtoupper(trim((string) $user->name));

            $slip = DB::transaction(function () use (
                $user,
                $finalHosp,
                $enccode,
                $lookup,
                $tx,
                $wardRoom,
                $selected,
                $isEr,
                $disposition,
                $nowManila,
                $staffName
            ) {
                $created = DischargeSlip::create([
                    'slip_number' => DischargeSlip::nextSlipNumber(),
                    'hospital_number' => $finalHosp,
                    'enccode' => $enccode !== '' ? $enccode : ($selected['enccode'] ?? null),
                    'patient_name' => mb_strtoupper(trim((string) ($lookup['full_name_inline'] ?? $tx?->patient_name ?? ''))),
                    'ward_room' => $wardRoom !== '' ? mb_strtoupper($wardRoom) : null,
                    'slip_date' => $nowManila->toDateString(),
                    'is_philhealth' => (bool) ($selected['is_philhealth'] ?? false),
                    'is_non_philhealth' => (bool) ($selected['is_non_philhealth'] ?? false),
                    'is_member_dependent' => (bool) ($selected['is_member_dependent'] ?? false),
                    'is_indigent' => (bool) ($selected['is_indigent'] ?? false),
                    'billing_user_id' => $user->id,
                    'billing_staff_name' => $staffName,
                    'billing_discharge_staff_name' => $isEr ? $staffName : null,
                    'billing_discharge_date' => $isEr ? $nowManila->toDateString() : null,
                    'billing_discharge_time' => $isEr ? $nowManila->format('H:i') : null,
                    'billing_cleared_at' => now(),
                    'disposition' => $disposition !== '' ? $disposition : null,
                    'status' => DischargeSlip::STATUS_DISCHARGED,
                    'ihomis_source' => $lookup['source'] ?? 'clearance',
                ]);

                DischargeSlipLog::create([
                    'discharge_slip_id' => $created->id,
                    'user_id' => $user->id,
                    'action' => 'issued',
                    'payload' => [
                        'slip_number' => $created->slip_number,
                        'hospital_number' => $created->hospital_number,
                        'status' => $created->status,
                        'quick_print' => true,
                    ],
                    'created_at' => now(),
                ]);

                return $created;
            });
        }

        return Inertia::render('Billing/PrintDischargeSlip', [
            'slip' => $slip,
        ]);
    }

    /**
     * Printable summary report of printed/issued discharge slips for Today, Last 7 Days, or Monthly.
     */
    public function report(Request $request): InertiaResponse
    {
        $this->authorizeAccess($request);

        $period = (string) $request->query('period', 'today');
        if (! in_array($period, ['today', '7days', 'monthly'], true)) {
            $period = 'today';
        }

        [$startDate, $endDate, $periodLabel, $rangeLabel, $monthParam] = $this->resolvePeriodRange(
            $period,
            (string) $request->query('month', '')
        );

        $philhealth = (string) $request->query('philhealth', 'all');
        if (! in_array($philhealth, ['all', 'philhealth', 'non_philhealth'], true)) {
            $philhealth = 'all';
        }

        $disposition = (string) $request->query('disposition', 'all');
        if ($disposition !== 'all' && ! in_array($disposition, DischargeSlip::DISPOSITIONS, true)) {
            $disposition = 'all';
        }

        $ward = trim((string) $request->query('ward', 'all'));
        if ($ward === '') {
            $ward = 'all';
        }

        $search = trim((string) $request->query('search', ''));

        $query = DischargeSlip::query()
            ->whereIn('status', [DischargeSlip::STATUS_PENDING_WARD, DischargeSlip::STATUS_DISCHARGED])
            ->whereDate('slip_date', '>=', $startDate)
            ->whereDate('slip_date', '<=', $endDate)
            ->orderByDesc('slip_date')
            ->orderByDesc('id');

        $this->applySharedFilters($query, $philhealth, $disposition, $ward, $search);

        $slips = $query->get();

        $dispositionCounts = [];
        foreach (DischargeSlip::DISPOSITIONS as $disp) {
            $dispositionCounts[$disp] = $slips->where('disposition', $disp)->count();
        }

        $erCount = $slips->filter(fn ($s) => DepartmentRoleResolver::isErWard($s->ward_room))->count();

        return Inertia::render('Billing/PrintDischargeReport', [
            'slips' => $slips,
            'dispositions' => DischargeSlip::DISPOSITIONS,
            'wards' => $this->distinctWards(),
            'meta' => [
                'period' => $period,
                'period_label' => $periodLabel,
                'month' => $monthParam,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'range_label' => $rangeLabel,
                'philhealth' => $philhealth,
                'disposition' => $disposition,
                'ward' => $ward,
                'search' => $search,
                'generated_at' => now('Asia/Manila')->format('M. d, Y h:i A'),
                'summary' => [
                    'total' => $slips->count(),
                    'philhealth' => $slips->where('is_philhealth', true)->count(),
                    'non_philhealth' => $slips->where('is_non_philhealth', true)->count(),
                    'member_dependent' => $slips->where('is_member_dependent', true)->count(),
                    'indigent' => $slips->where('is_indigent', true)->count(),
                    'er_count' => $erCount,
                    'admitted_count' => $slips->count() - $erCount,
                    'dispositions' => $dispositionCounts,
                ],
            ],
        ]);
    }

    private function applySharedFilters(
        Builder $query,
        string $philhealth,
        string $disposition,
        string $ward,
        string $search
    ): void {
        if ($philhealth === 'philhealth') {
            $query->where('is_philhealth', true);
        } elseif ($philhealth === 'non_philhealth') {
            $query->where('is_non_philhealth', true);
        }

        if ($disposition !== 'all' && in_array($disposition, DischargeSlip::DISPOSITIONS, true)) {
            $query->where('disposition', $disposition);
        }

        if ($ward !== '' && $ward !== 'all') {
            $escapedWard = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $ward);
            $query->where(function (Builder $q) use ($ward, $escapedWard) {
                $q->where('ward_room', $ward)
                    ->orWhere('ward_room', 'like', "{$escapedWard} / %");
            });
        }

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('slip_number', 'like', "%{$search}%")
                    ->orWhere('hospital_number', 'like', "%{$search}%")
                    ->orWhere('enccode', 'like', "%{$search}%")
                    ->orWhere('patient_name', 'like', "%{$search}%")
                    ->orWhere('ward_room', 'like', "%{$search}%");
            });
        }
    }

    /**
     * @return list<string>
     */
    private function distinctWards(): array
    {
        $wards = DischargeSlip::query()
            ->whereNotNull('ward_room')
            ->where('ward_room', '!=', '')
            ->pluck('ward_room')
            ->map(fn ($value) => trim(explode(' / ', trim((string) $value), 2)[0]))
            ->filter(fn ($value) => $value !== '')
            ->unique()
            ->values()
            ->all();

        natcasesort($wards);

        return array_values($wards);
    }

    /**
     * Resolve [start_date, end_date, period_label, range_label, month_ym] in Asia/Manila timezone.
     *
     * @return array{0: string, 1: string, 2: string, 3: string, 4: string}
     */
    private function resolvePeriodRange(string $period, string $monthInput = ''): array
    {
        $today = now('Asia/Manila');
        $monthParam = preg_match('/^\d{4}-\d{2}$/', $monthInput) === 1
            ? $monthInput
            : $today->format('Y-m');

        if ($period === 'today') {
            return [
                $today->toDateString(),
                $today->toDateString(),
                'Today',
                $today->format('M. d, Y'),
                $monthParam,
            ];
        }

        if ($period === '7days') {
            $start = $today->copy()->subDays(6);

            return [
                $start->toDateString(),
                $today->toDateString(),
                'Last 7 Days',
                $start->format('M. d, Y') . ' – ' . $today->format('M. d, Y'),
                $monthParam,
            ];
        }

        $monthDate = Carbon::createFromFormat('Y-m-d', "{$monthParam}-01", 'Asia/Manila')
            ?: $today->copy()->startOfMonth();

        return [
            $monthDate->copy()->startOfMonth()->toDateString(),
            $monthDate->copy()->endOfMonth()->toDateString(),
            'Monthly',
            $monthDate->format('F Y'),
            $monthDate->format('Y-m'),
        ];
    }

    public function exportXlsx(Request $request, DischargeSlip $dischargeSlip): Response
    {
        $this->authorizeAccess($request);

        return $this->streamWorkbook($dischargeSlip->toArray());
    }

    public function exportPreviewXlsx(Request $request): Response
    {
        $this->authorizeAccess($request);

        $validated = $request->validate([
            'slip_number' => ['nullable', 'string', 'max:32'],
            'hospital_number' => ['nullable', 'string', 'max:32'],
            'patient_name' => ['nullable', 'string', 'max:255'],
            'ward_room' => ['nullable', 'string', 'max:120'],
            'slip_date' => ['nullable', 'string', 'max:32'],
            'is_philhealth' => ['boolean'],
            'is_non_philhealth' => ['boolean'],
            'is_member_dependent' => ['boolean'],
            'is_indigent' => ['boolean'],
            'billing_staff_name' => ['nullable', 'string', 'max:255'],
            'billing_discharge_staff_name' => ['nullable', 'string', 'max:255'],
            'billing_discharge_date' => ['nullable', 'string', 'max:32'],
            'billing_discharge_time' => ['nullable', 'string', 'max:20'],
            'disposition' => ['nullable', Rule::in(DischargeSlip::DISPOSITIONS)],
            'nurse_staff_name' => ['nullable', 'string', 'max:255'],
            'ward_discharge_date' => ['nullable', 'string', 'max:32'],
            'ward_discharge_time' => ['nullable', 'string', 'max:20'],
        ]);

        return $this->streamWorkbook($validated);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateSlipPayload(Request $request, bool $isCreate): array
    {
        return $request->validate([
            'hospital_number' => [$isCreate ? 'required' : 'nullable', 'string', 'max:32'],
            'enccode' => ['nullable', 'string', 'max:64'],
            'patient_name' => ['required', 'string', 'max:255'],
            'ward_room' => ['nullable', 'string', 'max:120'],
            'slip_date' => ['required', 'date'],
            'is_philhealth' => ['boolean'],
            'is_non_philhealth' => ['boolean'],
            'is_member_dependent' => ['boolean'],
            'is_indigent' => ['boolean'],
            'billing_staff_name' => ['required', 'string', 'max:255'],
            'billing_discharge_staff_name' => ['nullable', 'string', 'max:255'],
            'billing_discharge_date' => ['nullable', 'date'],
            'billing_discharge_time' => ['nullable', 'string', 'max:20'],
            'disposition' => ['nullable', Rule::in(DischargeSlip::DISPOSITIONS)],
            'ihomis_source' => ['nullable', 'string', 'in:mysql,clearance,manual'],
            'remarks' => ['nullable', 'string', 'max:1000'],
            'status' => ['nullable', 'string', Rule::in([DischargeSlip::STATUS_DRAFT, DischargeSlip::STATUS_DISCHARGED, DischargeSlip::STATUS_PENDING_WARD])],
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function streamWorkbook(array $payload): Response
    {
        $bytes = $this->excelExporter->buildWorkbook($payload, public_path('images'));

        $safeHosp = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($payload['hospital_number'] ?? 'patient')) ?: 'patient';
        $filename = "RMH_BCS_F01_{$safeHosp}.xlsx";

        return response($bytes, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }
}
