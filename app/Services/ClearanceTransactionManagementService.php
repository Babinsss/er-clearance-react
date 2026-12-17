<?php

namespace App\Services;

use App\Http\Controllers\ClearanceController;
use App\Models\ClearanceLog;
use App\Models\ClearancePendingRemark;
use App\Models\ClearanceRerouteHistory;
use App\Models\ClearanceTransaction;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ClearanceTransactionManagementService
{
    public function listTransactions(
        ?string $search,
        int $defaultLimit,
        string $orderColumn = 'created_at',
        bool $includeEncodedBySearch = false
    ): Collection {
        $txQuery = ClearanceTransaction::orderBy($orderColumn, 'desc');

        $cleanSearch = trim((string) ($search ?? ''));
        if ($cleanSearch !== '') {
            $txQuery->where(function ($q) use ($cleanSearch, $includeEncodedBySearch) {
                $q->where('patient_name', 'like', "%{$cleanSearch}%")
                    ->orWhere('hospital_number', 'like', "%{$cleanSearch}%")
                    ->orWhere('enccode', 'like', "%{$cleanSearch}%")
                    ->orWhere('room_ward', 'like', "%{$cleanSearch}%");

                if ($includeEncodedBySearch) {
                    $q->orWhere('encoded_by', 'like', "%{$cleanSearch}%");
                }
            });
            $transactions = $txQuery->take(150)->get();
        } else {
            $transactions = $txQuery->take($defaultLimit)->get();
        }

        $enccodes = $transactions->pluck('enccode')->toArray();
        $allLogs = ClearanceLog::whereIn('enccode', $enccodes)
            ->orderBy('created_at', 'asc')
            ->get()
            ->groupBy('enccode');

        $transactions->transform(function ($tx) use ($allLogs) {
            $tx->cleared_departments = isset($allLogs[$tx->enccode])
                ? $allLogs[$tx->enccode]->pluck('department')->toArray()
                : [];

            return $tx;
        });

        return $transactions;
    }

    public function validateUpdatePayload(Request $request): array
    {
        return $request->validate([
            'hospital_number' => 'required|string|max:255',
            'patient_name' => 'required|string|max:255',
            'room_ward' => 'required|string|max:255',
            'arrival_datetime' => 'nullable|string',
            'disposition' => 'nullable|string|max:255',
            'overall_status' => 'required|string|in:Routing in Progress,Cleared,Cancelled,Archived',
            'is_oecb' => 'nullable|boolean',
            'has_oxygen' => 'nullable|boolean',
            'oxygen_remarks' => 'nullable|string',
            'requires_or' => 'nullable|boolean',
            'requires_nicu' => 'nullable|boolean',
            'requires_hdu' => 'nullable|boolean',
        ]);
    }

    public function updateTransaction(ClearanceTransaction $tx, array $validated): void
    {
        $arrivalTimestamp = !empty($validated['arrival_datetime'])
            ? strtotime($validated['arrival_datetime'])
            : false;
        $arrival = $arrivalTimestamp !== false ? date('Y-m-d H:i:s', $arrivalTimestamp) : null;

        $newStatus = $validated['overall_status'];

        $wardDept = strtolower(trim($validated['room_ward']));
        $isErWard = $wardDept === 'emergency room' || $wardDept === 'er' || str_contains($wardDept, 'emergency');
        $isOutpatientWard = str_contains($wardDept, 'outpatient')
            || str_contains($wardDept, 'opd')
            || str_contains($wardDept, 'hemodialysis')
            || str_contains($wardDept, 'dialysis')
            || str_contains($wardDept, 'hdu');
        $allowsAdditionalClearance = !$isErWard && !$isOutpatientWard;

        DB::transaction(function () use ($tx, $validated, $arrival, $newStatus, $allowsAdditionalClearance) {
            $tx->update([
                'hospital_number' => $validated['hospital_number'],
                'patient_name' => $validated['patient_name'],
                'room_ward' => $validated['room_ward'],
                'arrival_datetime' => $arrival,
                'disposition' => $validated['disposition'],
                'overall_status' => $newStatus,
                'is_oecb' => (bool) ($validated['is_oecb'] ?? false),
                'has_oxygen' => (bool) ($validated['has_oxygen'] ?? false),
                'oxygen_remarks' => ($validated['has_oxygen'] ?? false) ? $validated['oxygen_remarks'] : null,
                'requires_or' => $allowsAdditionalClearance && (bool) ($validated['requires_or'] ?? false),
                'requires_nicu' => $allowsAdditionalClearance && (DepartmentRoleResolver::isNicu((string) $validated['room_ward']) || (bool) ($validated['requires_nicu'] ?? false)),
                'requires_hdu' => $allowsAdditionalClearance && (bool) ($validated['requires_hdu'] ?? false),
            ]);

            if ($newStatus === 'Cancelled') {
                ClearanceLog::where('enccode', $tx->enccode)->delete();
                ClearancePendingRemark::where('enccode', $tx->enccode)->delete();
            } elseif ($newStatus !== 'Archived') {
                ClearanceController::recalculateStatus($tx->enccode);
            }
        });
    }

    public function cancelTransaction(ClearanceTransaction $tx): void
    {
        DB::transaction(function () use ($tx) {
            $tx->update(['overall_status' => 'Cancelled']);
            ClearanceLog::where('enccode', $tx->enccode)->delete();
            ClearancePendingRemark::where('enccode', $tx->enccode)->delete();
        });
    }

    public function reactivateTransaction(ClearanceTransaction $tx): void
    {
        DB::transaction(function () use ($tx) {
            $tx->update(['overall_status' => 'Routing in Progress']);
            ClearanceController::recalculateStatus($tx->enccode);
        });
    }

    public function deleteTransaction(ClearanceTransaction $tx): void
    {
        DB::transaction(function () use ($tx) {
            ClearanceLog::where('enccode', $tx->enccode)->delete();
            ClearancePendingRemark::where('enccode', $tx->enccode)->delete();
            ClearanceRerouteHistory::where('enccode', $tx->enccode)->delete();
            $tx->delete();
        });
    }
}
