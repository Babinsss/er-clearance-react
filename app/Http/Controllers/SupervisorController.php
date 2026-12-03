<?php

namespace App\Http\Controllers;

use App\Models\ClearanceTransaction;
use App\Models\Department;
use App\Services\ClearanceTransactionManagementService;
use Illuminate\Http\Request;
use Inertia\Inertia;

class SupervisorController extends Controller
{
    public function __construct(
        private ClearanceTransactionManagementService $transactionService
    ) {}
    /**
     * Check if the authenticated user has Supervisor or Admin privileges.
     */
    private function authorizeSupervisor(Request $request)
    {
        $dept = strtolower(trim($request->user()->department ?? ''));
        $isAuthorized = $dept === 'supervisor' || 
                        str_contains($dept, 'supervisor') || 
                        $dept === 'ict / admin';

        if (!$isAuthorized) {
            abort(403, 'Unauthorized access to the Supervisor portal.');
        }
    }

    /**
     * Display the Supervisor Dashboard with all routed patients.
     */
    public function index(Request $request)
    {
        $this->authorizeSupervisor($request);

        $transactions = $this->transactionService->listTransactions(
            $request->input('search'),
            300,
            'updated_at',
            true
        );

        // Wards available in the hospital for routing & assignment
        $wards = Department::where('category', 'Ward')
            ->orderBy('name')
            ->pluck('name')
            ->toArray();

        if (empty($wards)) {
            $wards = ['Emergency Room', 'Surgical Ward', 'Ortho Ward', 'OB Ward', 'Outpatient'];
        }

        return Inertia::render('Dashboard/Supervisor', [
            'transactions' => $transactions,
            'wards' => $wards,
        ]);
    }

    /**
     * Update details of a specific routed patient.
     */
    public function updateTransaction(Request $request, $id)
    {
        $this->authorizeSupervisor($request);

        $validated = $this->transactionService->validateUpdatePayload($request);
        $tx = ClearanceTransaction::findOrFail($id);
        $this->transactionService->updateTransaction($tx, $validated);

        return back()->with('success', "Patient record for {$tx->patient_name} updated successfully.");
    }

    /**
     * Cancel clearance routing for a patient.
     */
    public function cancelTransaction(Request $request, $id)
    {
        $this->authorizeSupervisor($request);

        $tx = ClearanceTransaction::findOrFail($id);
        $this->transactionService->cancelTransaction($tx);

        return back()->with('success', "Clearance routing for {$tx->patient_name} has been cancelled.");
    }

    /**
     * Re-activate clearance routing for a previously cancelled patient.
     */
    public function reactivateTransaction(Request $request, $id)
    {
        $this->authorizeSupervisor($request);

        $tx = ClearanceTransaction::findOrFail($id);
        $this->transactionService->reactivateTransaction($tx);

        return back()->with('success', "Clearance routing for {$tx->patient_name} has been re-activated.");
    }
}
