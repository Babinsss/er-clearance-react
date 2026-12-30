<?php

namespace App\Http\Controllers;

use App\Models\ClearanceTransaction;
use App\Models\ClearancePendingRemark;
use App\Models\ClearanceRerouteHistory;
use App\Models\Department;
use App\Services\DepartmentOperatingHours;
use App\Services\DepartmentRoleResolver;
use App\Services\IctDemoService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use App\Models\ClearanceLog;

class ClearanceController extends Controller
{
    public function tvQueue()
    {
        $baseQuery = ClearanceTransaction::where('overall_status', 'Cleared')
            ->where('room_ward', 'Emergency Room');

        $totalReadyCount = (clone $baseQuery)->count();
        $readyForBilling = $baseQuery
            ->orderBy('updated_at', 'desc')
            ->take(8)
            ->get();

        return Inertia::render('Dashboard/TvDisplay', [
            'patients' => $readyForBilling,
            'totalReadyCount' => $totalReadyCount,
        ]);
    }

    public function archiveTransaction(Request $request)
    {
        if (!BillingController::isBillingAccess($request->user())) {
            abort(403, 'Unauthorized action.');
        }

        $validated = $request->validate([
            'enccode' => 'required|string|exists:clearance_transactions,enccode',
        ]);

        $tx = ClearanceTransaction::where('enccode', $validated['enccode'])->firstOrFail();
        if ($tx->overall_status === 'Cancelled') {
            return back()->withErrors([
                'archive' => 'Cancelled transactions cannot be archived.',
            ]);
        }

        $now = now();
        $clearedAt = $tx->cleared_at
            ?? ClearanceLog::where('enccode', $tx->enccode)->max('created_at')
            ?? $tx->updated_at
            ?? $now;

        $tx->update([
            'overall_status' => 'Archived',
            'cleared_at' => $clearedAt,
            'billing_received_at' => $now,
            'billing_received_by' => $request->user()?->name,
        ]);

        return back();
    }

    public function fetchSafe(Request $request)
    {
        return $this->show($request, $request->query('enccode'));
    }

    public function printDocument(Request $request)
    {
        $enccode = $request->query('enccode');
        $transaction = ClearanceTransaction::where('enccode', $enccode)->firstOrFail();

        $logs = ClearanceLog::where('enccode', $enccode)
            ->join('users', 'clearance_logs.user_id', '=', 'users.id')
            ->select('clearance_logs.department', 'users.name', 'clearance_logs.created_at')
            ->get();

        $isPhilHealth = null;
        if (DepartmentRoleResolver::isAdmittedWard((string) $transaction->room_ward)) {
            $philHealthMap = IctDemoService::isActive()
                ? IctDemoService::demoPhilHealthMap([(string) $transaction->enccode])
                : self::fetchEncounterPhilHealthMap(DB::connection('ihomis'), [(string) $transaction->enccode]);
            $isPhilHealth = $philHealthMap[(string) $transaction->enccode] ?? null;
        }

        return Inertia::render('Clearance/PrintF07', [
            'transaction' => $transaction,
            'logs' => $logs,
            'isPhilHealth' => $isPhilHealth,
        ]);
    }

    public function show(\Illuminate\Http\Request $request, $enccode)
    {
        $transaction = \App\Models\ClearanceTransaction::where('enccode', $enccode)->first();

        if (\App\Services\IctDemoService::isActive()) {
            $orders = [
                'labOrders' => [],
                'radOrders' => [],
                'pharmaOrders' => [],
                'csrOrders' => [],
                'cardioOrders' => [],
                'orOrders' => [],
                'lrdrOrders' => [],
                'nicuOrders' => [],
                'hduOrders' => [],
            ];
        } else {
            $db = \Illuminate\Support\Facades\DB::connection('ihomis');
            $orders = $this->collectDepartmentOrders($db, (string) $enccode, $transaction);
        }

        $clearedDepartments = \App\Models\ClearanceLog::where('enccode', $enccode)
            ->pluck('department')
            ->toArray();

        $payload = array_merge([
            'enccode' => $enccode,
            'transaction' => $transaction,
            'creditOrders' => [],
            'clearedDepartments' => $clearedDepartments,
        ], $orders);

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json($payload);
        }

        return inertia('Clearance/Index', $payload);
    }

    /**
     * Resolve all iHOMIS encounter codes, their types, and the active date window for a routed encounter.
     */
    private function resolveEncounterScope($db, string $enccode, ?ClearanceTransaction $transaction = null): array
    {
        $currentEncounter = $db->table('henctr')->where('enccode', $enccode)->first();
        $hpercode = $transaction ? $transaction->hospital_number : ($currentEncounter->hpercode ?? null);

        if (!$hpercode && preg_match('/(000000\d{9})/', str_replace('/', '', $enccode), $matches)) {
            $hpercode = $matches[1];
        }

        $encounterCodes = [$enccode];
        $encounterTypes = [];
        if ($currentEncounter && isset($currentEncounter->toecode)) {
            $encounterTypes[$enccode] = strtoupper(trim((string) $currentEncounter->toecode));
        }

        $wardName = strtolower(trim($transaction->room_ward ?? ''));
        $toecode = strtoupper(trim($currentEncounter->toecode ?? ''));

        $isErPatient = $wardName !== ''
            ? ($wardName === 'emergency room' || $wardName === 'er')
            : ($toecode === 'ER');

        if ($isErPatient) {
            // ER PATIENTS: Only refer to the encounter date with a limit of 2 days
            $baseEncDate = $currentEncounter->encdate ?? ($transaction->arrival_datetime ?? now());
            $startDate = date('Y-m-d 00:00:00', strtotime($baseEncDate));
            $endDate = date('Y-m-d 23:59:59', strtotime($baseEncDate . ' +2 days'));
        } else {
            // WARD PATIENTS: Pull all charges from the date admitted up until the day of discharge
            $admLog = $db->table('hadmlog')->where('enccode', $enccode)->first();

            if (!$admLog && $hpercode) {
                $admQuery = $db->table('hadmlog')->where('hpercode', $hpercode);
                if ($currentEncounter && isset($currentEncounter->encdate)) {
                    $admQuery->where('admdate', '>=', date('Y-m-d 00:00:00', strtotime($currentEncounter->encdate . ' -2 days')));
                }
                $admLog = $admQuery->orderBy('admdate', 'desc')->first();
            }

            $admDate = $admLog->admdate
                ?? ($currentEncounter->encdate ?? ($transaction->arrival_datetime ?? now()));

            // If ERADM encounter timestamp was slightly earlier than admdate, use the earlier date as admission start
            if ($currentEncounter && isset($currentEncounter->encdate) && strtotime($currentEncounter->encdate) < strtotime($admDate)) {
                $admDate = $currentEncounter->encdate;
            }

            $disDate = (!empty($admLog->disdate)) ? $admLog->disdate : now();

            $startDate = date('Y-m-d 00:00:00', strtotime($admDate));
            $endDate = date('Y-m-d 23:59:59', strtotime($disDate));

            if (strtotime($endDate) < strtotime($startDate)) {
                $endDate = date('Y-m-d 23:59:59');
            }

            if ($hpercode) {
                $wardEncounters = $db->table('henctr')
                    ->where('hpercode', $hpercode)
                    ->whereBetween('encdate', [$startDate, $endDate])
                    ->select('enccode', 'toecode')
                    ->get();

                foreach ($wardEncounters as $we) {
                    $encounterCodes[] = $we->enccode;
                    $encounterTypes[$we->enccode] = strtoupper(trim((string) ($we->toecode ?? '')));
                }
                $encounterCodes = array_values(array_unique($encounterCodes));
            }
        }

        return [$encounterCodes, $encounterTypes, $startDate, $endDate, $isErPatient];
    }

    /**
     * Fetch and classify all iHOMIS orders and patient charges per cost center.
     */
    private function collectDepartmentOrders($db, string $enccode, ?ClearanceTransaction $transaction = null): array
    {
        [$encounterCodes, $encounterTypes, $startDate, $endDate, $isErPatient] = $this->resolveEncounterScope($db, $enccode, $transaction);

        // 3. SOURCE A: Doctor's Orders
        $docOrders = $db->table('hdocord as d')
            ->leftJoin('hprocm as p', function($join) {
                $join->whereRaw('TRIM(d.proccode) = TRIM(p.proccode)');
            })
            ->leftJoin('hcharge as c', function($join) {
                $join->whereRaw('TRIM(d.pcchrgcod) = TRIM(c.chrgcode)');
            })
            ->leftJoin('hdmhdr as m', function($join) {
                $join->whereRaw('TRIM(d.orcode) = TRIM(m.dmdcomb)');
            })
            ->leftJoin('hdruggrp as dg', function($join) {
                $join->whereRaw('TRIM(m.grpcode) = TRIM(dg.grpcode)');
            })
            ->leftJoin('hgen as gen', function($join) {
                $join->whereRaw('TRIM(dg.gencode) = TRIM(gen.gencode)');
            })
            ->leftJoin('hclass2 as cl2', function($join) {
                $join->whereRaw("TRIM(d.orcode) = REPLACE(cl2.cl2comb, ' ', '')");
            })
            ->whereIn('d.enccode', $encounterCodes)
            ->whereBetween('d.dodate', [$startDate, $endDate])
            ->orderBy('d.dodate', 'desc')
            ->select([
                'd.enccode as source_enccode',
                'd.dodate as datelog',
                'd.orcode as order_code',
                'd.pcchrgcod as charge_slip',
                \Illuminate\Support\Facades\DB::raw("TRIM(cl2.cl1comb) as major_category"),
                \Illuminate\Support\Facades\DB::raw("cl2.pharmaceutical as is_pharma"),
                \Illuminate\Support\Facades\DB::raw("COALESCE(
                    NULLIF(TRIM(m.brandname), ''), 
                    NULLIF(TRIM(gen.gendesc), ''), 
                    NULLIF(TRIM(cl2.cl2desc), ''), 
                    NULLIF(TRIM(p.procdesc), ''), 
                    NULLIF(TRIM(c.chrgdesc), ''), 
                    TRIM(d.orcode), 
                    TRIM(d.pcchrgcod), 
                    'Unknown'
                ) as item_description"),
                'd.estatus as status',
                'd.ordcon',
                'd.orderupd'
            ])
            ->get()->toArray();

        // 4. SOURCE B: Pharmacy Orders
        $rxOrders = $db->table('hrxo as r')
            ->leftJoin('hdmhdr as m', function($join) {
                $join->whereRaw('TRIM(r.dmdcomb) = TRIM(m.dmdcomb)');
            })
            ->leftJoin('hdruggrp as dg', function($join) {
                $join->whereRaw('TRIM(m.grpcode) = TRIM(dg.grpcode)');
            })
            ->leftJoin('hgen as gen', function($join) {
                $join->whereRaw('TRIM(dg.gencode) = TRIM(gen.gencode)');
            })
            ->leftJoin('hclass2 as cl2', function($join) {
                $join->whereRaw("TRIM(r.dmdcomb) = REPLACE(cl2.cl2comb, ' ', '')");
            })
            ->whereIn('r.enccode', $encounterCodes)
            ->whereBetween('r.dodate', [$startDate, $endDate])
            ->orderBy('r.dodate', 'desc')
            ->select([
                'r.dodate as datelog',
                'r.dmdcomb as order_code',
                'm.dmdcomb as matched_dmdcomb',
                \Illuminate\Support\Facades\DB::raw("TRIM(cl2.cl1comb) as major_category"),
                \Illuminate\Support\Facades\DB::raw("cl2.pharmaceutical as is_pharma"),
                \Illuminate\Support\Facades\DB::raw("COALESCE(
                    NULLIF(TRIM(m.brandname), ''), 
                    NULLIF(TRIM(gen.gendesc), ''), 
                    NULLIF(TRIM(cl2.cl2desc), ''), 
                    TRIM(r.dmdcomb)
                ) as item_description"),
                'r.estatus as status',
                'r.rxostatus', 
                'r.qtybal as balance',
                'r.qtyissued',
                'r.ordcon',
                'r.orderupd'
            ])
            ->get()->toArray();

        // 5. SOURCE C: Patient Charges
        $chargeOrders = $db->table('hpatchrg as pc')
            ->leftJoin('hcharge as c', function($join) {
                $join->whereRaw('TRIM(pc.chargcode) = TRIM(c.chrgcode)');
            })
            ->leftJoin('hdmhdr as m', function($join) {
                $join->whereRaw('TRIM(pc.itemcode) = TRIM(m.dmdcomb)')
                     ->orWhereRaw('TRIM(pc.itemcode) = CONCAT(TRIM(m.dmdcomb), m.dmdctr)');
            })
            ->leftJoin('hdruggrp as dg', function($join) {
                $join->whereRaw('TRIM(m.grpcode) = TRIM(dg.grpcode)');
            })
            ->leftJoin('hgen as gen', function($join) {
                $join->whereRaw('TRIM(dg.gencode) = TRIM(gen.gencode)');
            })
            ->leftJoin('hprocm as p', function($join) {
                $join->whereRaw('TRIM(pc.itemcode) = TRIM(p.proccode)');
            })
            ->leftJoin('hclass2 as cl2', function($join) {
                $join->whereRaw("TRIM(pc.itemcode) = REPLACE(cl2.cl2comb, ' ', '')");
            })
            ->leftJoin('hproc as pr', function($join) {
                $join->whereRaw('TRIM(pc.itemcode) = TRIM(pr.prikey)');
            })
            ->leftJoin('hprocm as p_trans', function($join) {
                $join->whereRaw('TRIM(pr.proccode) = TRIM(p_trans.proccode)');
            })
            ->whereIn('pc.enccode', $encounterCodes)
            ->whereBetween('pc.pcchrgdte', [$startDate, $endDate])
            ->whereNull('pc.deleted_at')
            ->where(function($query) {
                $query->whereNotIn('pc.pcstat', ['V', 'C', 'D'])->orWhereNull('pc.pcstat');
            })
            ->orderBy('pc.pcchrgdte', 'desc')
            ->select([
                'pc.pcchrgdte as datelog',
                'pc.chargcode as chargcode',
                'pc.srcchrg as srcchrg',
                'c.chrgdesc as category',
                'm.dmdcomb as matched_dmdcomb',
                \Illuminate\Support\Facades\DB::raw("TRIM(pc.itemcode) as itemcode"),
                \Illuminate\Support\Facades\DB::raw("TRIM(cl2.cl1comb) as major_category"), 
                \Illuminate\Support\Facades\DB::raw("cl2.pharmaceutical as is_pharma"),
                \Illuminate\Support\Facades\DB::raw("COALESCE(
                    NULLIF(TRIM(m.brandname), ''), 
                    NULLIF(TRIM(gen.gendesc), ''),
                    NULLIF(TRIM(cl2.cl2desc), ''), 
                    NULLIF(TRIM(p.procdesc), ''), 
                    NULLIF(TRIM(p_trans.procdesc), ''), 
                    NULLIF(TRIM(pc.itemcode), ''), 
                    TRIM(pc.chargcode), 
                    'Unknown Charge'
                ) as item_description"),
                \Illuminate\Support\Facades\DB::raw("'S' as status")
            ])
            ->get()->toArray();

        // 6. THE SORTER
        $labOrders = [];
        $radioOrders = [];
        $cardioOrders = [];
        $csrOrders = [];
        $pharmacyOrders = [];
        $orOrders = [];
        $lrDrOrders = [];
        $hduOrders = [];
        $nicuOrders = [];

        $csrRegex = '/(SYRINGE|MACROSET|MICROSET|CANNULA|VENFLON|GAUZE|GLOVE|TUBE|PACK|NEEDLE|CATH|PLASTER|COTTON|TAPE|CHERRY|BALL|BANDAGE|DRAPE|LANCET|BLADE|SUTURE|DIAPER|UNDERPAD|MASK|GOWN|WATER|STERILE|POVIDONE|ALCOHOL|DRESSING|NSS|SALINE|D5|LR|RINGER|SET|KIT|SWAB|GEL|PUMP|CAP|LINEN|EUROMED)/';

        $hasAdmEncounter = in_array('ADM', $encounterTypes, true);

        foreach ($docOrders as $item) {
            $computedStatus = trim(strtoupper($item->status ?? 'U'));
            $ordcon = trim(strtoupper($item->ordcon ?? ''));
            $orderupd = trim(strtoupper($item->orderupd ?? ''));
            
            if ($computedStatus === 'C' || $computedStatus === 'D' || str_contains($ordcon, 'CAN') || str_contains($orderupd, 'CAN') || $orderupd === 'INACT' || str_contains(strtoupper($item->item_description), 'CANCEL')) {
                continue;
            }

            // Skip uncharged, unserved ERADM orders when reviewing an admitted Ward encounter
            // so abandoned ER orders do not shadow charged/served Ward orders or block clearance.
            $sourceEnccode = trim((string) ($item->source_enccode ?? ''));
            $sourceToecode = $encounterTypes[$sourceEnccode] ?? '';
            $chargeSlip = trim((string) ($item->charge_slip ?? ''));
            if (!$isErPatient && $sourceEnccode !== '' && ($sourceEnccode !== $enccode || $hasAdmEncounter) && $sourceToecode === 'ERADM' && $computedStatus !== 'S' && $chargeSlip === '') {
                continue;
            }

            $code = strtoupper($item->order_code ?? '');
            $desc = strtoupper($item->item_description ?? '');
            $majorCategory = trim($item->major_category ?? '');
            $isPharma = strtoupper(trim($item->is_pharma ?? ''));
            
            $cleanItem = [
                'datelog' => $item->datelog, 
                'item_description' => $desc, 
                'status' => $computedStatus
            ];

            $baseName = trim(preg_replace('/\s*\([^)]*\)$/', '', $desc));
            $forcePharma = str_contains($desc, 'PHILRX') || str_contains($desc, 'SODIUM CHLORIDE');
            
            $isRadio = str_starts_with($code, 'RAD')
                || (!str_starts_with($code, 'LAB')
                    && !preg_match('/\b(DIFF\.?\s*CT|CT\/BT)\b/', $desc)
                    && preg_match('/(\bX-?RAY\b|\bUTZ\b|\bULTRASOUND\b|\bCT\b|\bMRI\b|\bSCAN\b|\bSONOGRAM\b|\bRADIOGRAPH\b|\bMAMMO\b|ABDOMEN, WHOLE)/', $desc));
            $isCardio = str_starts_with($code, 'CAR') || $code === 'ECG' || str_contains($desc, 'ECG');
            $isOR = preg_match('/\b(OR|OPERATING ROOM|SURG|SURGERY)\b/', $desc) || preg_match('/\b(OR FEE|SURGERY|MAJOR OP|MINOR OP|ANESTHESIA)\b/', $desc);
            $isLRDR = preg_match('/\b(DR|LR|DELIVERY ROOM|LABOR ROOM|OB-GYN)\b/', $desc) || preg_match('/\b(DELIVERY|NSD|CESAREAN|EPISIOTOMY|NEWBORN)\b/', $desc);
            $isHDU = preg_match('/\b(HDU|CKD|DIALYSIS|HEMODIALYSIS)\b/', $desc);
            $isNICU = preg_match('/\b(NICU|NEONATAL)\b/', $desc);

            if ($forcePharma) {
                $pharmacyOrders[] = $cleanItem;
            } elseif (str_starts_with($code, 'LAB')) {
                $labOrders[] = $cleanItem;
            } elseif ($isCardio) { 
                $cardioOrders[] = $cleanItem;
            } elseif ($isRadio) {
                $radioOrders[] = $cleanItem;
            } elseif ($isOR) {
                $orOrders[] = $cleanItem;
            } elseif ($isLRDR) {
                $lrDrOrders[] = $cleanItem;
            } elseif ($isHDU) {
                $hduOrders[] = $cleanItem;
            } elseif ($isNICU) {
                $nicuOrders[] = $cleanItem;
            } elseif ($isPharma === 'N' || str_starts_with($majorCategory, '018') || preg_match($csrRegex, $baseName) || str_contains($desc, 'CSR')) {
                $csrOrders[] = $cleanItem;
            } 
        }

        foreach ($rxOrders as $item) {
            $computedStatus = trim(strtoupper($item->status ?? 'U'));
            $rxostatus = trim(strtoupper($item->rxostatus ?? '')); 
            $ordcon = trim(strtoupper($item->ordcon ?? ''));
            $orderupd = trim(strtoupper($item->orderupd ?? ''));
            $desc = strtoupper($item->item_description ?? '');
            $code = strtoupper(trim($item->order_code ?? ''));
            
            if (str_starts_with($code, 'CBROS') || str_contains($desc, 'CBROS')) {
                continue;
            }

            if ($computedStatus === 'C' || $rxostatus === 'C' || $rxostatus === 'I' || $computedStatus === 'D' || str_contains($ordcon, 'CAN') || str_contains($orderupd, 'CAN') || $orderupd === 'INACT' || str_contains($desc, 'CANCEL')) {
                continue;
            }

            $balance = isset($item->balance) ? (float)$item->balance : 0;
            $issued = isset($item->qtyissued) ? (float)$item->qtyissued : 0;
            $majorCategory = trim($item->major_category ?? '');
            $isPharma = strtoupper(trim($item->is_pharma ?? ''));

            if ($computedStatus === 'R') {
                // Prescription orders are fulfilled externally and do not block clearance.
            } elseif ($balance <= 0 && $computedStatus !== 'P') {
                $computedStatus = 'S';
            } elseif ($issued > 0 || $computedStatus === 'P') {
                if ($balance > 0) {
                    $computedStatus = 'P';
                    if (!str_contains($desc, '(PARTIAL)')) {
                        $desc .= ' (PARTIAL)';
                    }
                } else {
                    $computedStatus = 'S';
                }
            }
            
            $cleanItem = [
                'datelog' => $item->datelog, 
                'item_description' => $desc, 
                'status' => $computedStatus,
                'balance' => $balance
            ];

            $baseName = trim(preg_replace('/\s*\([^)]*\)$/', '', $desc));
            $isBarcode = preg_match('/^\d{13}$/', $baseName); 

            $forcePharma = str_contains($desc, 'PHILRX') || str_contains($desc, 'SODIUM CHLORIDE');
            $hasDrugMaster = !empty($item->matched_dmdcomb);
            $isNonPharmaClass = $isPharma === 'N' || str_starts_with($majorCategory, '018');

            if ($forcePharma || ($hasDrugMaster && !$isNonPharmaClass)) {
                $pharmacyOrders[] = $cleanItem;
            } elseif ($isBarcode || $isNonPharmaClass || preg_match($csrRegex, $baseName) || str_contains($desc, 'CSR')) {
                $csrOrders[] = $cleanItem;
            } else {
                $pharmacyOrders[] = $cleanItem;
            }
        }

        foreach ($chargeOrders as $item) {
            $category = trim($item->category ?? '');
            $chargCode = strtoupper(trim((string) ($item->chargcode ?? '')));
            $srcChrg = strtoupper(trim((string) ($item->srcchrg ?? '')));
            $upperCategory = strtoupper($category);
            $majorCategory = trim($item->major_category ?? '');
            $isPharma = strtoupper(trim($item->is_pharma ?? ''));
            $code = strtoupper(trim($item->itemcode ?? ''));
            $desc = strtoupper($category !== '' ? $item->item_description . ' (' . $category . ')' : $item->item_description);
            
            if (str_starts_with($code, 'CBROS') || str_contains($desc, 'CBROS') || str_contains($desc, 'CANCEL')) {
                continue;
            }

            $cleanItem = [
                'datelog' => $item->datelog,
                'item_description' => $desc,
                'status' => 'S'
            ];

            $baseName = trim(preg_replace('/\s*\([^)]*\)$/', '', $desc));
            $isBarcode = preg_match('/^\d{13}$/', $baseName); 
            
            $forcePharma = str_contains($desc, 'PHILRX') || str_contains($desc, 'SODIUM CHLORIDE');
            $isOxygen = in_array($chargCode, ['DRUM1', 'DRUMO', 'OXY-X'], true) || str_contains($upperCategory, 'OXYGEN') || str_contains($desc, 'OXYGEN');
            $isRadio = preg_match('/\bRAD|X-?RAY/', $upperCategory)
                || (!preg_match('/\bLAB(ORATORY|S)?\b/', $upperCategory)
                    && !preg_match('/\b(DIFF\.?\s*CT|CT\/BT)\b/', $desc)
                    && preg_match('/(\bX-?RAY\b|\bUTZ\b|\bULTRASOUND\b|\bCT\b|\bMRI\b|\bSCAN\b|\bSONOGRAM\b|\bRADIOGRAPH\b|\bMAMMO\b|ABDOMEN, WHOLE)/', $desc));
            $isCardio = preg_match('/\bCARD|\bECG\b/', $upperCategory) || str_contains($desc, 'ECG') || $isOxygen;
            $isSupplies = in_array($chargCode, ['DRUMF', 'DRUMN', 'SURGS', 'SPRIV', '4SUPP'], true)
                || $srcChrg === 'CSR'
                || (str_contains($upperCategory, 'SUPPLIES') && !str_contains($upperCategory, 'PHARMACY'));
            $isOR = !$isSupplies && (preg_match('/\b(OR|OPERATING ROOM|SURG|SURGERY)\b/', $upperCategory) || preg_match('/\b(OR FEE|SURGERY|MAJOR OP|MINOR OP|ANESTHESIA)\b/', $desc));
            $isLRDR = preg_match('/\b(DR|LR|DELIVERY ROOM|LABOR ROOM|OB-GYN)\b/', $upperCategory) || preg_match('/\b(DELIVERY|NSD|CESAREAN|EPISIOTOMY|NEWBORN)\b/', $desc);
            $isHDU = preg_match('/\b(HDU|CKD|DIALYSIS|HEMODIALYSIS)\b/', $upperCategory) || preg_match('/\b(HEMODIALYSIS|DIALYSIS)\b/', $desc);
            $isNICU = preg_match('/\b(NICU|NEONATAL)\b/', $upperCategory) || preg_match('/\b(NICU|NEONATAL)\b/', $desc);
            $isExplicitPharma = preg_match('/PHARM|DRUG|MEDICINE/', $upperCategory) || $isPharma === 'Y' || !empty($item->matched_dmdcomb);

            $isNonPharmaClass = $isPharma === 'N' || str_starts_with($majorCategory, '018');
            $isPurePharmaCharge = $isExplicitPharma
                && !$isNonPharmaClass
                && !$isSupplies
                && !preg_match('/\bCSR\b/', $upperCategory);

            if ($forcePharma || (!$isCardio && !$isRadio && !$isOR && !$isLRDR && !$isHDU && !$isNICU && $isPurePharmaCharge)) {
                $pharmacyOrders[] = $cleanItem;
            } elseif ($isCardio) { 
                $cardioOrders[] = $cleanItem;
            } elseif ($isRadio) {
                $radioOrders[] = $cleanItem;
            } elseif ($isOR) {
                $orOrders[] = $cleanItem;
            } elseif ($isLRDR) {
                $lrDrOrders[] = $cleanItem;
            } elseif ($isHDU) {
                $hduOrders[] = $cleanItem;
            } elseif ($isNICU) {
                $nicuOrders[] = $cleanItem;
            } elseif ($isBarcode || $isNonPharmaClass || preg_match($csrRegex, strtoupper($baseName)) || preg_match('/\bCSR\b/', $upperCategory) || preg_match('/\bSUPPLIES CSR\b/', $upperCategory) || $isSupplies) {
                $csrOrders[] = $cleanItem;
            } elseif (preg_match('/\bLAB(ORATORY|S)?\b/', $upperCategory)) { 
                $labOrders[] = $cleanItem; 
            } elseif ($isExplicitPharma) { 
                $pharmacyOrders[] = $cleanItem; 
            }
        }

        return [
            'labOrders' => $this->deduplicateDepartmentOrders($labOrders),
            'radioOrders' => $this->deduplicateDepartmentOrders($radioOrders),
            'cardioOrders' => $this->deduplicateDepartmentOrders($cardioOrders),
            'pharmacyOrders' => collect($pharmacyOrders)->values()->all(),
            'csrOrders' => collect($csrOrders)->values()->all(),
            'orOrders' => $this->deduplicateDepartmentOrders($orOrders),
            'lrDrOrders' => $this->deduplicateDepartmentOrders($lrDrOrders),
            'hduOrders' => $this->deduplicateDepartmentOrders($hduOrders),
            'nicuOrders' => $this->deduplicateDepartmentOrders($nicuOrders),
        ];
    }

    /**
     * Deduplicate department orders while ensuring unserved/partial items are never shadowed by served ones.
     */
    private function deduplicateDepartmentOrders(array $orders): array
    {
        return collect($orders)
            ->sort(function ($a, $b) {
                $rank = fn ($item) => match ($item['status'] ?? 'U') {
                    'S' => 2,
                    'P' => 1,
                    'R' => 3,
                    default => 0,
                };
                $cmp = $rank($a) <=> $rank($b);
                if ($cmp !== 0) {
                    return $cmp;
                }
                return strcmp((string) ($b['datelog'] ?? ''), (string) ($a['datelog'] ?? ''));
            })
            ->unique('item_description')
            ->values()
            ->all();
    }

    /**
     * Re-open a cost center clearance on still-routing patients if new unserved iHOMIS orders were placed after clearing.
     */
    public static function syncStaleClearanceLogsForDepartment(string $department, $clearedLogs)
    {
        $canonicalDept = BillingController::resolveCanonicalCostCenter($department) ?? $department;
        $orderKey = match (strtoupper(trim($canonicalDept))) {
            'LABORATORY' => 'labOrders',
            'RADIOLOGY' => 'radioOrders',
            'PHARMACY' => 'pharmacyOrders',
            'CARDIO PULMO' => 'cardioOrders',
            'CSR' => 'csrOrders',
            'OR' => 'orOrders',
            'LR/DR' => 'lrDrOrders',
            'HDU' => 'hduOrders',
            'NICU' => 'nicuOrders',
            default => null,
        };

        if ($orderKey === null || $clearedLogs->isEmpty()) {
            return $clearedLogs;
        }

        $routingCleared = ClearanceTransaction::where('overall_status', 'Routing in Progress')
            ->whereIn('enccode', $clearedLogs->keys()->toArray())
            ->get();

        if ($routingCleared->isEmpty()) {
            return $clearedLogs;
        }

        try {
            $db = DB::connection('ihomis');
            $controller = app(self::class);
            $staleEnccodes = [];

            $minClearedAt = $routingCleared
                ->map(fn ($txn) => $clearedLogs[$txn->enccode]->created_at?->timezone('Asia/Manila')->format('Y-m-d H:i:s'))
                ->filter()
                ->min();

            if (!$minClearedAt) {
                return $clearedLogs;
            }

            $hpercodes = $routingCleared->pluck('hospital_number')->filter()->unique()->values()->all();
            $encountersByHpercode = [];
            $candidateEncounters = $routingCleared->pluck('enccode')->all();
            if (!empty($hpercodes)) {
                $extraEncounters = $db->table('henctr')
                    ->whereIn('hpercode', $hpercodes)
                    ->where('encdate', '>=', date('Y-m-d 00:00:00', strtotime($minClearedAt . ' -30 days')))
                    ->select('enccode', 'hpercode')
                    ->get();
                foreach ($extraEncounters as $encRow) {
                    $encountersByHpercode[$encRow->hpercode][] = $encRow->enccode;
                    $candidateEncounters[] = $encRow->enccode;
                }
                $candidateEncounters = array_values(array_unique($candidateEncounters));
            }

            $maxDodateByEncounter = $db->table('hdocord')
                ->whereIn('enccode', $candidateEncounters)
                ->where('dodate', '>', $minClearedAt)
                ->select('enccode', DB::raw('MAX(dodate) as max_dodate'))
                ->groupBy('enccode')
                ->pluck('max_dodate', 'enccode')
                ->all();

            if ($orderKey === 'pharmacyOrders' || $orderKey === 'csrOrders') {
                $rxMaxByEncounter = $db->table('hrxo')
                    ->whereIn('enccode', $candidateEncounters)
                    ->where('dodate', '>', $minClearedAt)
                    ->select('enccode', DB::raw('MAX(dodate) as max_dodate'))
                    ->groupBy('enccode')
                    ->pluck('max_dodate', 'enccode')
                    ->all();

                foreach ($rxMaxByEncounter as $enc => $rxMax) {
                    if (!isset($maxDodateByEncounter[$enc]) || $rxMax > $maxDodateByEncounter[$enc]) {
                        $maxDodateByEncounter[$enc] = $rxMax;
                    }
                }
            }

            if (empty($maxDodateByEncounter)) {
                return $clearedLogs;
            }

            foreach ($routingCleared as $txn) {
                $log = $clearedLogs->get($txn->enccode);
                if (!$log || !$log->created_at) {
                    continue;
                }
                $clearedAtStr = $log->created_at->timezone('Asia/Manila')->format('Y-m-d H:i:s');
                $txnEncounters = array_unique(array_merge(
                    [(string) $txn->enccode],
                    $encountersByHpercode[$txn->hospital_number] ?? []
                ));
                $hasNewerOrder = false;
                foreach ($txnEncounters as $enc) {
                    if (isset($maxDodateByEncounter[$enc]) && (string) $maxDodateByEncounter[$enc] > $clearedAtStr) {
                        $hasNewerOrder = true;
                        break;
                    }
                }
                if (!$hasNewerOrder) {
                    continue;
                }

                $orders = $controller->collectDepartmentOrders($db, (string) $txn->enccode, $txn);
                $deptItems = $orders[$orderKey] ?? [];

                $hasNewUnserved = collect($deptItems)->contains(function ($item) use ($clearedAtStr) {
                    $status = $item['status'] ?? 'U';
                    $datelog = (string) ($item['datelog'] ?? '');
                    return !in_array($status, ['S', 'P', 'R'], true) && $datelog !== '' && $datelog > $clearedAtStr;
                });

                if ($hasNewUnserved) {
                    $staleEnccodes[] = $txn->enccode;
                }
            }

            if (!empty($staleEnccodes)) {
                ClearanceLog::whereIn('enccode', $staleEnccodes)
                    ->where('department', $department)
                    ->delete();

                foreach ($staleEnccodes as $staleEnc) {
                    $clearedLogs->forget($staleEnc);
                    self::recalculateStatus($staleEnc);
                }
            }
        } catch (\Throwable $e) {
            // Do not interrupt dashboard rendering if iHOMIS is temporarily unreachable.
        }

        return $clearedLogs;
    }

    public function store(Request $request)
    {
        if (BillingController::isQualityManagement($request->user())) {
            abort(403, 'Quality Management Office access is strictly read-only.');
        }

        $validated = $request->validate([
            'enccode' => 'required|string|exists:clearance_transactions,enccode',
            'department' => 'required|string',
            'remarks' => 'nullable|string|max:500',
        ]);

        $userDept = trim((string) ($request->user()->department ?? ''));
        $isAuthorizedClearer = $userDept === 'ICT / Admin'
            || ($this->isCostCenterDepartment($userDept) && BillingController::departmentsMatch($validated['department'], $userDept));

        if (!$isAuthorizedClearer) {
            abort(403, 'You are not authorized to clear this department.');
        }

        $tx = ClearanceTransaction::where('enccode', $validated['enccode'])->firstOrFail();
        if (in_array($tx->overall_status, ['Cancelled', 'Archived'], true)) {
            return back()->withErrors([
                'clearance' => 'Cannot clear a cancelled or archived transaction.',
            ]);
        }

        $matchingPendingRemarks = ClearancePendingRemark::where('enccode', $validated['enccode'])
            ->get()
            ->filter(fn ($remark) => BillingController::departmentsMatch($validated['department'], (string) $remark->department));

        $explicitRemark = filled($validated['remarks'] ?? null) ? trim((string) $validated['remarks']) : null;
        $carriedPendingRemark = $matchingPendingRemarks->first()?->remarks;
        $resolvedRemark = $explicitRemark ?? (filled($carriedPendingRemark) ? trim((string) $carriedPendingRemark) : null);

        $log = ClearanceLog::firstOrCreate([
            'enccode' => $validated['enccode'],
            'department' => $validated['department'],
        ], [
            'user_id' => $request->user()->id,
            'remarks' => $resolvedRemark,
        ]);

        if ($resolvedRemark !== null && $log->remarks !== $resolvedRemark) {
            $log->update(['remarks' => $resolvedRemark]);
        }

        // Clear any pending remarks for this department once it signs off (now preserved on ClearanceLog)
        $matchingPendingRemarks->each->delete();

        self::recalculateStatus($validated['enccode']);

        return back();
    }

    /**
     * Save or clear a pending remark explaining why a routed patient is still pending at a cost center.
     */
    public function storePendingRemark(Request $request)
    {
        $validated = $request->validate([
            'enccode' => 'required|string|exists:clearance_transactions,enccode',
            'department' => 'nullable|string|max:120',
            'remarks' => 'nullable|string|max:500',
        ]);

        $user = $request->user();
        $userDept = trim((string) ($user->department ?? ''));

        if (IctDemoService::isActive() && DepartmentRoleResolver::isAdmin($userDept)) {
            $userDept = IctDemoService::resolveDemoWard($request);
        }
        $isNicuWard = strtoupper($userDept) === 'NICU' || str_contains(strtolower($userDept), 'neonatal');
        $isCostCenter = $this->isCostCenterDepartment($userDept);

        if (!$isCostCenter && !$isNicuWard) {
            abort(403, 'Only cost center stations can record pending clearance remarks.');
        }

        // NICU ward acts as a cost center only for incoming NICU clearances; otherwise lock to the user's cost center.
        $targetDept = $isNicuWard && strtoupper(trim((string) ($validated['department'] ?? ''))) === 'NICU'
            ? 'NICU'
            : (BillingController::resolveCanonicalCostCenter($userDept) ?? $userDept);

        $remarksText = trim((string) ($validated['remarks'] ?? ''));

        $existingMatches = ClearancePendingRemark::where('enccode', $validated['enccode'])
            ->get()
            ->filter(fn ($r) => BillingController::departmentsMatch($targetDept, (string) $r->department));

        if ($remarksText === '') {
            $existingMatches->each->delete();
            return back();
        }

        // Remove any legacy alias rows before upserting under the canonical department name
        $existingMatches
            ->filter(fn ($r) => $r->department !== $targetDept)
            ->each->delete();

        ClearancePendingRemark::updateOrCreate(
            [
                'enccode' => $validated['enccode'],
                'department' => $targetDept,
            ],
            [
                'user_id' => $user->id,
                'remarks' => $remarksText,
            ]
        );

        return back();
    }

    /**
     * Render a printable daily completed history report for the logged-in cost center.
     */
    public function printCostCenterDailyReport(Request $request)
    {
        $user = $request->user();
        $userDept = trim((string) ($user->department ?? ''));

        if (IctDemoService::isActive() && DepartmentRoleResolver::isAdmin($userDept)) {
            $userDept = IctDemoService::resolveDemoWard($request);
        }

        if (!$this->isCostCenterDepartment($userDept)) {
            abort(403, 'Unauthorized access to cost center daily reports.');
        }

        $todayManila = now('Asia/Manila')->toDateString();
        $rawDate = trim((string) $request->query('date', $todayManila));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawDate)) {
            $rawDate = $todayManila;
        }

        try {
            $selectedDate = Carbon::createFromFormat('Y-m-d', $rawDate, 'Asia/Manila');
        } catch (\Throwable $e) {
            $rawDate = $todayManila;
            $selectedDate = Carbon::createFromFormat('Y-m-d', $rawDate, 'Asia/Manila');
        }

        $startOfDay = $selectedDate->copy()->startOfDay();
        $endOfDay = $selectedDate->copy()->endOfDay();
        $canonicalDept = BillingController::resolveCanonicalCostCenter($userDept) ?? $userDept;

        $logs = ClearanceLog::whereBetween('created_at', [$startOfDay, $endOfDay])
            ->with(['transaction', 'user:id,name'])
            ->orderBy('created_at', 'desc')
            ->get()
            ->filter(function ($log) use ($canonicalDept, $userDept) {
                if (!$log->transaction || $log->transaction->overall_status === 'Cancelled') {
                    return false;
                }
                return strcasecmp(trim((string) $log->department), $userDept) === 0
                    || BillingController::departmentsMatch($canonicalDept, (string) $log->department);
            })
            ->unique('enccode')
            ->values();

        $operatingHours = new DepartmentOperatingHours();
        $departmentSchedule = $operatingHours->getStatusAt($canonicalDept);

        $records = $logs->map(function ($log) use ($canonicalDept, $operatingHours) {
            $txn = $log->transaction;
            $metrics = ($txn && $txn->created_at)
                ? $operatingHours->calculateMetrics($canonicalDept, $txn->created_at, $log->created_at)
                : null;
            $turnaroundSec = $metrics ? $metrics['effective_seconds'] : null;
            $wallTurnaroundSec = $metrics ? $metrics['wall_seconds'] : null;

            return [
                'enccode' => $txn->enccode,
                'hospital_number' => $txn->hospital_number ?: '—',
                'patient_name' => $txn->patient_name,
                'room_ward' => $txn->room_ward ?: 'Unspecified',
                'disposition' => $txn->disposition ?: '—',
                'diagnosis' => $txn->diagnosis ?: '—',
                'overall_status' => $txn->overall_status,
                'cleared_by' => $log->user->name ?? 'Staff',
                'remarks' => $log->remarks,
                'cleared_time' => $log->created_at->timezone('Asia/Manila')->format('h:i A'),
                'routed_time' => $txn->created_at ? $txn->created_at->timezone('Asia/Manila')->format('h:i A') : '—',
                'turnaround_formatted' => $turnaroundSec !== null ? BillingController::formatDuration($turnaroundSec) : '—',
                'wall_turnaround_formatted' => $wallTurnaroundSec !== null ? BillingController::formatDuration($wallTurnaroundSec) : '—',
                'off_hours_cleared' => $metrics ? $metrics['off_hours_cleared'] : false,
            ];
        })->values()->all();

        return Inertia::render('Dashboard/PrintCostCenterReport', [
            'department' => $userDept,
            'departmentSchedule' => $departmentSchedule,
            'reportDate' => $rawDate,
            'reportDateFormatted' => $selectedDate->format('F d, Y'),
            'generatedAt' => now('Asia/Manila')->format('F d, Y h:i A'),
            'total' => count($records),
            'records' => $records,
        ]);
    }

    /**
     * Re-route a patient from an admitted ward (including stalled pending or cleared/archived cycles)
     * back to pending clearance with a fresh clock while preserving the previous cycle snapshot.
     * Excluded for ER, Outpatient/HDU, Billing, Supervisor, Cost Centers, and ICT/Admin.
     */
    public function rerouteTransaction(Request $request)
    {
        $validated = $request->validate([
            'enccode' => 'required|string|exists:clearance_transactions,enccode',
            'reason' => 'nullable|string|max:500',
        ]);

        $user = $request->user();
        $userDept = trim((string) ($user->department ?? ''));

        if (IctDemoService::isActive() && DepartmentRoleResolver::isAdmin($userDept)) {
            $userDept = IctDemoService::resolveDemoWard($request);
        }

        if (!$this->isAdmittedWardDepartment($userDept)) {
            abort(403, 'Re-route clearance is only available to admitted ward stations.');
        }

        $tx = ClearanceTransaction::where('enccode', $validated['enccode'])->firstOrFail();

        if (strcasecmp(trim((string) $tx->room_ward), $userDept) !== 0) {
            abort(403, 'You can only re-route patients belonging to your own ward.');
        }

        if (!in_array($tx->overall_status, ['Routing in Progress', 'Cleared', 'Archived'], true)) {
            return back()->withErrors([
                'reroute' => 'Cancelled transactions cannot be re-routed.',
            ]);
        }

        $reason = filled($validated['reason'] ?? null) ? trim((string) $validated['reason']) : null;
        $now = now();

        DB::transaction(function () use ($tx, $user, $reason, $now) {
            $existingLogs = ClearanceLog::where('enccode', $tx->enccode)
                ->with('user:id,name')
                ->orderBy('created_at', 'asc')
                ->get();

            $previousLogs = $existingLogs->map(fn ($log) => [
                'department' => $log->department,
                'cleared_by' => $log->user->name ?? 'Staff',
                'cleared_at' => $log->created_at?->toIso8601String(),
                'remarks' => $log->remarks,
            ])->values()->all();

            $existingPendingRemarks = ClearancePendingRemark::where('enccode', $tx->enccode)
                ->with('user:id,name')
                ->orderBy('updated_at', 'asc')
                ->get();

            $previousPendingRemarks = $existingPendingRemarks->map(fn ($rem) => [
                'department' => $rem->department,
                'remarks' => $rem->remarks,
                'updated_by' => $rem->user->name ?? 'Staff',
                'updated_at' => $rem->updated_at?->toIso8601String(),
            ])->values()->all();

            $nextCycle = ((int) $tx->reroute_count) + 1;

            ClearanceRerouteHistory::create([
                'enccode' => $tx->enccode,
                'cycle_number' => $nextCycle,
                'previous_status' => $tx->overall_status,
                'previous_routed_at' => $tx->created_at,
                'previous_cleared_at' => $tx->cleared_at ?? $tx->updated_at,
                'previous_logs' => $previousLogs,
                'previous_pending_remarks' => $previousPendingRemarks,
                'reroute_reason' => $reason,
                'rerouted_by' => $user->name,
                'rerouted_by_user_id' => $user->id,
            ]);

            ClearanceLog::where('enccode', $tx->enccode)->delete();
            ClearancePendingRemark::where('enccode', $tx->enccode)->delete();

            $tx->overall_status = 'Routing in Progress';
            $tx->cleared_at = null;
            $tx->billing_received_at = null;
            $tx->billing_received_by = null;
            $tx->reroute_count = $nextCycle;
            $tx->reroute_reason = $reason;
            $tx->rerouted_by = $user->name;
            $tx->rerouted_at = $now;
            // Reset active routing clock so Day 2 turnaround / SLA timers start fresh
            $tx->created_at = $now;
            $tx->updated_at = $now;
            $tx->save();
        });

        return back();
    }

    private function isAdmittedWardDepartment(string $deptName): bool
    {
        return DepartmentRoleResolver::isAdmittedWard($deptName);
    }

    private function isCostCenterDepartment(string $deptName): bool
    {
        return DepartmentRoleResolver::isCostCenter($deptName, true);
    }
    
    public function storeTransaction(Request $request)
    {
        if (
            DepartmentRoleResolver::isChiefOfHospital($request->user()->department)
            || BillingController::isQualityManagement($request->user())
        ) {
            abort(403, 'Unauthorized action.');
        }

        $userDeptUpper = strtoupper(trim((string) ($request->user()->department ?? '')));
        $isOrUser = $userDeptUpper === 'OR' || $userDeptUpper === 'OPERATING ROOM';
        $isHduUser = $userDeptUpper === 'HDU' || $userDeptUpper === 'CKD' || str_contains($userDeptUpper, 'DIALYSIS');
        if (IctDemoService::isActive() && DepartmentRoleResolver::isAdmin($request->user()->department)) {
            $targetWard = IctDemoService::resolveDemoRoutingTargetWard(IctDemoService::resolveDemoWard($request));
        } else {
            $targetWard = $isOrUser
                ? 'Emergency Room'
                : ($isHduUser ? 'Outpatient' : $request->user()->department);
        }

        $wardDept = strtolower(trim($targetWard ?? ''));
        $isErWard = $wardDept === 'emergency room' || $wardDept === 'er' || str_contains($wardDept, 'emergency');
        $isOutpatientWard = str_contains($wardDept, 'outpatient') || str_contains($wardDept, 'opd') || str_contains($wardDept, 'hemodialysis') || str_contains($wardDept, 'dialysis') || str_contains($wardDept, 'hdu');
        $allowsAdditionalClearance = !$isErWard && !$isOutpatientWard;

        $request->validate([
            'enccode' => 'required|string',
            'hospital_number' => 'required|string',
            'patient_name' => 'required|string',
            'arrival_datetime' => 'nullable|date',
            'disposition' => 'nullable|string',
            'diagnosis' => 'nullable|string|max:1000',
            'is_oecb' => 'nullable|boolean',
            'is_for_procedure' => 'nullable|boolean',
            'procedure_type' => [
                Rule::requiredIf(fn () => $isErWard && !$request->boolean('is_oecb') && $request->boolean('is_for_procedure')),
                'nullable',
                'string',
                'max:255',
            ],
            'has_oxygen' => 'nullable|boolean',
            'oxygen_remarks' => 'nullable|string',
            'requires_or' => 'nullable|boolean',
            'requires_nicu' => 'nullable|boolean',
            'requires_hdu' => 'nullable|boolean',
        ]);

        $existing = ClearanceTransaction::where('enccode', $request->enccode)->first();
        $alreadyRoutedHere = $existing
            && $existing->overall_status !== 'Cancelled'
            && strcasecmp(trim((string) $existing->room_ward), trim((string) $targetWard)) === 0;

        if ($existing && $existing->overall_status !== 'Cancelled' && !$alreadyRoutedHere) {
            throw ValidationException::withMessages([
                'enccode' => "This encounter is already routed under {$existing->room_ward}.",
            ]);
        }

        if (!$alreadyRoutedHere) {
            $wardAccessError = self::validateEncounterWardAccess($request->enccode, (string) $targetWard);
            if ($wardAccessError !== null) {
                throw ValidationException::withMessages([
                    'enccode' => $wardAccessError,
                ]);
            }
        }

        $initialStatus = ($existing && $existing->overall_status !== 'Cancelled') ? $existing->overall_status : 'Routing in Progress';

        $isOecb = (bool) ($request->is_oecb ?? false);
        $isForProcedure = $isErWard && !$isOecb && (bool) ($request->is_for_procedure ?? false);
        $procedureType = $isForProcedure && filled($request->procedure_type)
            ? trim((string) $request->procedure_type)
            : null;

        $arrivalDatetime = null;
        if (filled($request->arrival_datetime)) {
            $parsedTs = strtotime((string) $request->arrival_datetime);
            if ($parsedTs !== false) {
                $arrivalDatetime = $isErWard
                    ? date('Y-m-d H:i:s', $parsedTs)
                    : date('Y-m-d 00:00:00', $parsedTs);
            }
        }

        ClearanceTransaction::updateOrCreate(
            ['enccode' => $request->enccode],
            [
                'hospital_number' => $request->hospital_number,
                'patient_name' => $request->patient_name,
                'arrival_datetime' => $arrivalDatetime,
                'disposition' => $request->disposition,
                'diagnosis' => $allowsAdditionalClearance && filled($request->diagnosis)
                    ? trim((string) $request->diagnosis)
                    : null,
                'room_ward' => $targetWard, 
                'overall_status' => $initialStatus,
                'is_oecb' => $isOecb,
                'is_for_procedure' => $isForProcedure,
                'procedure_type' => $procedureType,
                'has_oxygen' => $request->has_oxygen ?? false,
                'oxygen_remarks' => $request->oxygen_remarks,
                'requires_or' => $allowsAdditionalClearance && (bool) ($request->requires_or ?? false),
                'requires_nicu' => $allowsAdditionalClearance && (DepartmentRoleResolver::isNicu((string) $targetWard) || (bool) ($request->requires_nicu ?? false)),
                'requires_hdu' => $allowsAdditionalClearance && (bool) ($request->requires_hdu ?? false),
                'encoded_by' => $request->user()->name,
            ]
        );

        self::recalculateStatus($request->enccode);

        return back();
    }

    /**
     * Pull all currently admitted patients in a specific ward (excluding ER and Outpatient)
     * with their PhilHealth / Non-PhilHealth status and local routing state.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function getAdmittedPatientsForWard(string $wardName): array
    {
        if (!DepartmentRoleResolver::isAdmittedWard($wardName)) {
            return [];
        }

        if (IctDemoService::isActive()) {
            return IctDemoService::demoAdmittedPatientsForWard($wardName);
        }

        $allowedCodes = DepartmentRoleResolver::getAllowedIhomisWardCodes($wardName);
        $isCriticalOpenWard = DepartmentRoleResolver::isIcu($wardName) || DepartmentRoleResolver::isNicu($wardName);
        if (empty($allowedCodes) && !$isCriticalOpenWard) {
            return [];
        }

        try {
            $ihomis = DB::connection('ihomis');

            $query = $ihomis->table('hadmlog as a')
                ->join('henctr as e', 'a.enccode', '=', 'e.enccode')
                ->join('hperson as p', 'a.hpercode', '=', 'p.hpercode')
                ->where('a.admstat', 'A')
                ->where('e.toecode', 'ADM');

            if (!empty($allowedCodes)) {
                $query->whereExists(function ($sub) use ($allowedCodes) {
                    $sub->select(DB::raw(1))
                        ->from('hpatroom as pr')
                        ->whereColumn('pr.enccode', 'a.enccode')
                        ->whereIn('pr.wardcode', $allowedCodes);
                });
            }

            $rows = $query->orderBy('a.admdate', 'desc')
                ->limit(500)
                ->select([
                    'a.enccode',
                    'a.hpercode',
                    'a.admdate',
                    'p.patlast',
                    'p.patfirst',
                ])
                ->get();

            if ($rows->isEmpty()) {
                return [];
            }

            $enccodes = $rows->pluck('enccode')->map(fn ($e) => (string) $e)->all();

            $roomByEnccode = $ihomis->table('hpatroom as pr')
                ->leftJoin('hward as w', 'pr.wardcode', '=', 'w.wardcode')
                ->whereIn('pr.enccode', $enccodes)
                ->orderByRaw("CASE WHEN pr.patrmstat = 'A' THEN 0 ELSE 1 END ASC")
                ->orderByDesc('pr.hprdate')
                ->orderByDesc('pr.hprtime')
                ->select(['pr.enccode', 'pr.wardcode', 'w.wardname'])
                ->get()
                ->unique('enccode')
                ->keyBy('enccode');

            if (!empty($allowedCodes)) {
                $rows = $rows->filter(function ($row) use ($roomByEnccode, $allowedCodes) {
                    $room = $roomByEnccode->get($row->enccode);
                    $currentCode = $room?->wardcode ? strtoupper(trim((string) $room->wardcode)) : '';

                    return $currentCode !== '' && in_array($currentCode, $allowedCodes, true);
                })->values();

                if ($rows->isEmpty()) {
                    return [];
                }

                $enccodes = $rows->pluck('enccode')->map(fn ($e) => (string) $e)->all();
            }

            $philHealthMap = self::fetchEncounterPhilHealthMap($ihomis, $enccodes);
            $mghSet = [];
            try {
                $mghRows = $ihomis->table('hadmlog')
                    ->whereIn('enccode', $enccodes)
                    ->select(['enccode', 'disnotice'])
                    ->get();
                foreach ($mghRows as $mr) {
                    if (strtoupper(trim((string) ($mr->disnotice ?? ''))) === 'Y') {
                        $mghSet[(string) $mr->enccode] = true;
                    }
                }
            } catch (\Throwable) {
                $mghSet = [];
            }

            $transactionsByEnccode = ClearanceTransaction::whereIn('enccode', $enccodes)
                ->where('overall_status', '!=', 'Cancelled')
                ->get()
                ->keyBy('enccode');

            return $rows->map(function ($row) use ($roomByEnccode, $philHealthMap, $mghSet, $transactionsByEnccode) {
                $enc = (string) $row->enccode;
                $room = $roomByEnccode->get($enc);
                $tx = $transactionsByEnccode->get($enc);
                $fullName = trim((string) $row->patlast) . ', ' . trim((string) $row->patfirst);

                return [
                    'enccode' => $enc,
                    'hpercode' => (string) $row->hpercode,
                    'name' => trim($fullName, ' ,'),
                    'ihomis_ward_code' => $room?->wardcode ? strtoupper(trim((string) $room->wardcode)) : null,
                    'ihomis_ward_name' => $room?->wardname ? trim((string) $room->wardname) : null,
                    'date_admitted' => !empty($row->admdate) ? date('Y-m-d', strtotime((string) $row->admdate)) : '',
                    'is_philhealth' => array_key_exists($enc, $philHealthMap) ? $philHealthMap[$enc] : null,
                    'has_mgh' => isset($mghSet[$enc]),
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
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Build active and cleared tracker queues for an originating ward.
     */
    public static function getWardTrackerQueues(string $wardName): array
    {
        $wardTransactions = ClearanceTransaction::where('room_ward', $wardName)
            ->orderBy('updated_at', 'desc')
            ->get();

        $enccodes = $wardTransactions->pluck('enccode')->toArray();
        $allLogs = ClearanceLog::whereIn('enccode', $enccodes)
            ->with('user:id,name')
            ->get()
            ->groupBy('enccode');

        foreach ($wardTransactions->where('overall_status', 'Routing in Progress') as $tx) {
            self::recalculateStatus($tx->enccode, $tx, $allLogs->get($tx->enccode, collect()));
        }
        $allPendingRemarks = ClearancePendingRemark::whereIn('enccode', $enccodes)
            ->with('user:id,name')
            ->orderBy('updated_at', 'desc')
            ->get()
            ->groupBy('enccode');

        $isAdmittedWard = DepartmentRoleResolver::isAdmittedWard($wardName);
        $philHealthMap = [];
        if ($isAdmittedWard && !empty($enccodes)) {
            $philHealthMap = IctDemoService::isActive()
                ? IctDemoService::demoPhilHealthMap($enccodes)
                : self::fetchEncounterPhilHealthMap(DB::connection('ihomis'), $enccodes);
        }

        $wardTransactions->transform(function ($tx) use ($allLogs, $allPendingRemarks, $isAdmittedWard, $philHealthMap) {
            $logsForTx = $allLogs[$tx->enccode] ?? collect();
            $tx->is_philhealth = $isAdmittedWard && array_key_exists($tx->enccode, $philHealthMap)
                ? $philHealthMap[$tx->enccode]
                : null;
            $tx->cleared_departments = $logsForTx->pluck('department')->toArray();
            $tx->cleared_remarks = $logsForTx
                ->filter(fn ($log) => filled($log->remarks))
                ->map(fn ($log) => [
                    'department' => $log->department,
                    'remarks' => $log->remarks,
                    'cleared_by' => $log->user->name ?? 'Staff',
                    'cleared_at' => $log->created_at?->toIso8601String(),
                ])
                ->values()
                ->toArray();
            $tx->pending_remarks = isset($allPendingRemarks[$tx->enccode])
                ? $allPendingRemarks[$tx->enccode]->map(fn ($r) => [
                    'department' => $r->department,
                    'remarks' => $r->remarks,
                    'updated_by' => $r->user->name ?? 'Staff',
                    'updated_at' => $r->updated_at?->toIso8601String(),
                ])->values()->toArray()
                : [];
            return $tx;
        });

        return [
            $wardTransactions->where('overall_status', 'Routing in Progress')->values(),
            $wardTransactions->where('overall_status', 'Cleared')->values(),
        ];
    }

    /**
     * Look up an iHOMIS patient encounter and existing routing state for a ward routing form.
     */
    public static function lookupPatientForRouting(?string $search, string $stationDepartment): array
    {
        if (!$search) {
            return ['patient' => null, 'clearances' => []];
        }

        if (IctDemoService::isActive()) {
            return IctDemoService::lookupDemoPatientForRouting($search, $stationDepartment);
        }

        $ihomis = DB::connection('ihomis');

        $encounter = $ihomis->table('henctr')
            ->join('hperson', 'henctr.hpercode', '=', 'hperson.hpercode')
            ->where('henctr.enccode', $search)
            ->select([
                'henctr.enccode',
                'henctr.hpercode',
                'henctr.toecode',
                'henctr.encdate',
                DB::raw("CONCAT(hperson.patlast, ', ', hperson.patfirst) as full_name"),
            ])
            ->first();

        if (!$encounter) {
            $candidates = $ihomis->table('henctr')
                ->join('hperson', 'henctr.hpercode', '=', 'hperson.hpercode')
                ->where('henctr.hpercode', $search)
                ->orderBy('henctr.encdate', 'desc')
                ->limit(10)
                ->select([
                    'henctr.enccode',
                    'henctr.hpercode',
                    'henctr.toecode',
                    'henctr.encdate',
                    DB::raw("CONCAT(hperson.patlast, ', ', hperson.patfirst) as full_name"),
                ])
                ->get();

            if ($candidates->isEmpty()) {
                return ['patient' => null, 'clearances' => []];
            }

            $encounter = DepartmentRoleResolver::isAdmittedWard($stationDepartment)
                ? self::resolvePreferredAdmittedEncounter($ihomis, (string) $search, $candidates)
                : $candidates->first();
        }

        $transaction = ClearanceTransaction::where('enccode', $encounter->enccode)->first();
        $alreadyRoutedHere = $transaction
            && $transaction->overall_status !== 'Cancelled'
            && strcasecmp(trim((string) $transaction->room_ward), trim($stationDepartment)) === 0;

        $wardInfo = self::fetchEncounterWardInfo($ihomis, (string) $encounter->enccode);
        $admInfo = self::fetchEncounterAdmissionInfo($ihomis, (string) $encounter->enccode);
        $admStatus = $admInfo['admstat'];
        $wardAccessError = $alreadyRoutedHere
            ? null
            : DepartmentRoleResolver::evaluateWardAccess(
                $stationDepartment,
                $encounter->toecode ?? null,
                $wardInfo['ward_code'],
                $wardInfo['ward_name'],
                $wardInfo['has_schema'],
                $admStatus
            );

        $stationDeptLower = strtolower(trim($stationDepartment));
        $isErStation = $stationDeptLower === 'emergency room'
            || $stationDeptLower === 'er'
            || str_contains($stationDeptLower, 'emergency');

        $isAdmittedStation = DepartmentRoleResolver::isAdmittedWard($stationDepartment);
        $isPhilHealth = null;
        if ($isAdmittedStation) {
            $philHealthMap = self::fetchEncounterPhilHealthMap($ihomis, [(string) $encounter->enccode]);
            $isPhilHealth = $philHealthMap[(string) $encounter->enccode] ?? null;
        }

        $defaultArrivalSource = $transaction && $transaction->arrival_datetime
            ? $transaction->arrival_datetime
            : ($isErStation ? ($encounter->encdate ?? null) : ($admInfo['admdate'] ?? ($encounter->encdate ?? null)));
        $arrivalDatetime = '';
        if (!empty($defaultArrivalSource)) {
            $parsedArrivalTs = strtotime((string) $defaultArrivalSource);
            if ($parsedArrivalTs !== false) {
                $arrivalDatetime = date($isErStation ? 'Y-m-d\TH:i' : 'Y-m-d', $parsedArrivalTs);
            }
        }

        $patient = [
            'enccode' => $encounter->enccode,
            'hpercode' => $encounter->hpercode,
            'name' => $encounter->full_name,
            'toecode' => $encounter->toecode ? strtoupper(trim((string) $encounter->toecode)) : null,
            'adm_status' => $admStatus,
            'ihomis_ward_code' => $wardInfo['ward_code'],
            'ihomis_ward_name' => $wardInfo['ward_name'],
            'is_philhealth' => $isPhilHealth,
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
            'arrival_datetime' => $arrivalDatetime,
            'disposition' => $transaction ? $transaction->disposition : '',
            'diagnosis' => $transaction ? ($transaction->diagnosis ?? '') : '',
            'requires_or' => (bool) ($transaction->requires_or ?? false),
            'requires_nicu' => (bool) ($transaction->requires_nicu ?? false),
            'requires_hdu' => (bool) ($transaction->requires_hdu ?? false),
        ];

        $clearances = ClearanceLog::where('enccode', $encounter->enccode)
            ->pluck('department')
            ->toArray();

        return ['patient' => $patient, 'clearances' => $clearances];
    }

    /**
     * Resolve the best encounter for an admitted ward hospital-number lookup, bypassing the 10-row mixed cap
     * so active ADM admissions are never shadowed by newer OPD/ER visits.
     */
    private static function resolvePreferredAdmittedEncounter($ihomis, string $hpercode, $candidates)
    {
        try {
            $activeAdm = $ihomis->table('hadmlog')
                ->join('henctr', 'hadmlog.enccode', '=', 'henctr.enccode')
                ->join('hperson', 'henctr.hpercode', '=', 'hperson.hpercode')
                ->where('henctr.hpercode', $hpercode)
                ->where('henctr.toecode', 'ADM')
                ->where('hadmlog.admstat', 'A')
                ->orderByDesc('hadmlog.admdate')
                ->orderByDesc('henctr.encdate')
                ->select([
                    'henctr.enccode',
                    'henctr.hpercode',
                    'henctr.toecode',
                    'henctr.encdate',
                    DB::raw("CONCAT(hperson.patlast, ', ', hperson.patfirst) as full_name"),
                ])
                ->first();

            if ($activeAdm) {
                return $activeAdm;
            }
        } catch (\Throwable) {
            // Allow minimal test schemas that only stub henctr and hperson.
        }

        $latest = $candidates->first();
        if (!$latest || strtoupper(trim((string) ($latest->toecode ?? ''))) !== 'ERADM' || empty($latest->encdate)) {
            return $latest;
        }

        $latestTs = strtotime((string) $latest->encdate);
        if ($latestTs === false) {
            return $latest;
        }

        try {
            $admRows = $ihomis->table('henctr')
                ->join('hperson', 'henctr.hpercode', '=', 'hperson.hpercode')
                ->leftJoin('hadmlog', 'henctr.enccode', '=', 'hadmlog.enccode')
                ->where('henctr.hpercode', $hpercode)
                ->where('henctr.toecode', 'ADM')
                ->orderByDesc('henctr.encdate')
                ->limit(10)
                ->select([
                    'henctr.enccode',
                    'henctr.hpercode',
                    'henctr.toecode',
                    'henctr.encdate',
                    'hadmlog.disdate',
                    DB::raw("CONCAT(hperson.patlast, ', ', hperson.patfirst) as full_name"),
                ])
                ->get();

            $recentAdm = $admRows->first(function ($row) use ($latestTs) {
                $admDisTs = !empty($row->disdate) ? strtotime((string) $row->disdate) : false;
                if ($admDisTs !== false && $admDisTs >= $latestTs) {
                    return true;
                }
                $admEncTs = !empty($row->encdate) ? strtotime((string) $row->encdate) : false;
                return $admEncTs !== false && $admEncTs >= ($latestTs - 48 * 3600);
            });

            if ($recentAdm) {
                return $recentAdm;
            }
        } catch (\Throwable) {
            $recentAdm = $candidates->first(function ($row) use ($latestTs) {
                if (strtoupper(trim((string) ($row->toecode ?? ''))) !== 'ADM') {
                    return false;
                }
                $admEncTs = !empty($row->encdate) ? strtotime((string) $row->encdate) : false;
                return $admEncTs !== false && $admEncTs >= ($latestTs - 48 * 3600);
            });

            if ($recentAdm) {
                return $recentAdm;
            }
        }

        return $latest;
    }

    /**
     * @return array{has_schema: bool, ward_code: ?string, ward_name: ?string}
     */
    private static function fetchEncounterWardInfo($ihomis, string $enccode): array
    {
        try {
            $row = $ihomis->table('hpatroom as pr')
                ->leftJoin('hward as w', 'pr.wardcode', '=', 'w.wardcode')
                ->where('pr.enccode', $enccode)
                ->orderByRaw("CASE WHEN pr.patrmstat = 'A' THEN 0 ELSE 1 END ASC")
                ->orderByDesc('pr.hprdate')
                ->orderByDesc('pr.hprtime')
                ->select(['pr.wardcode', 'w.wardname'])
                ->first();

            return [
                'has_schema' => true,
                'ward_code' => $row?->wardcode ? strtoupper(trim((string) $row->wardcode)) : null,
                'ward_name' => $row?->wardname ? trim((string) $row->wardname) : null,
            ];
        } catch (\Throwable) {
            return [
                'has_schema' => false,
                'ward_code' => null,
                'ward_name' => null,
            ];
        }
    }

    /**
     * @return array{admstat: ?string, admdate: ?string}
     */
    private static function fetchEncounterAdmissionInfo($ihomis, string $enccode): array
    {
        try {
            $adm = $ihomis->table('hadmlog')
                ->where('enccode', $enccode)
                ->select(['admstat', 'admdate'])
                ->first();

            return [
                'admstat' => ($adm && $adm->admstat !== null)
                    ? strtoupper(trim((string) $adm->admstat))
                    : null,
                'admdate' => ($adm && !empty($adm->admdate))
                    ? (string) $adm->admdate
                    : null,
            ];
        } catch (\Throwable) {
            try {
                $adm = $ihomis->table('hadmlog')
                    ->where('enccode', $enccode)
                    ->select('admstat')
                    ->first();

                return [
                    'admstat' => ($adm && $adm->admstat !== null)
                        ? strtoupper(trim((string) $adm->admstat))
                        : null,
                    'admdate' => null,
                ];
            } catch (\Throwable) {
                return [
                    'admstat' => null,
                    'admdate' => null,
                ];
            }
        }
    }

    private static function fetchEncounterAdmissionStatus($ihomis, string $enccode): ?string
    {
        return self::fetchEncounterAdmissionInfo($ihomis, $enccode)['admstat'];
    }

    /**
     * Resolve PhilHealth membership per encounter from iHOMIS henctr.phicclaim or hpatcon.
     *
     * @param  array<int, string>  $enccodes
     * @return array<string, bool>
     */
    private static function fetchEncounterPhilHealthMap($ihomis, array $enccodes): array
    {
        $cleanCodes = array_values(array_unique(array_filter(array_map(
            fn ($code) => trim((string) $code),
            $enccodes
        ))));

        if (empty($cleanCodes)) {
            return [];
        }

        $henctrRows = null;
        try {
            $henctrRows = $ihomis->table('henctr')
                ->whereIn('enccode', $cleanCodes)
                ->select(['enccode', 'phicclaim'])
                ->get();
        } catch (\Throwable) {
            $henctrRows = null;
        }

        $hpatconSet = null;
        try {
            $hpatconCodes = $ihomis->table('hpatcon')
                ->whereIn('enccode', $cleanCodes)
                ->pluck('enccode')
                ->all();
            $hpatconSet = array_fill_keys(array_map('strval', $hpatconCodes), true);
        } catch (\Throwable) {
            $hpatconSet = null;
        }

        if ($henctrRows === null && $hpatconSet === null) {
            return [];
        }

        $map = [];
        if ($henctrRows !== null) {
            foreach ($henctrRows as $row) {
                $enc = (string) $row->enccode;
                $map[$enc] = strtoupper(trim((string) ($row->phicclaim ?? ''))) === 'Y'
                    || isset($hpatconSet[$enc]);
            }
        }

        if ($hpatconSet !== null) {
            foreach (array_keys($hpatconSet) as $enc) {
                $map[$enc] = true;
            }
        }

        return $map;
    }

    private static function validateEncounterWardAccess(string $enccode, string $targetWard): ?string
    {
        if (IctDemoService::isActive()) {
            return IctDemoService::validateDemoEncounterWardAccess($enccode, $targetWard);
        }

        try {
            $ihomis = DB::connection('ihomis');
            $encRow = $ihomis->table('henctr')
                ->where('enccode', $enccode)
                ->select(['enccode', 'toecode'])
                ->first();

            if (!$encRow) {
                return null;
            }

            $wardInfo = self::fetchEncounterWardInfo($ihomis, $enccode);
            $admStatus = self::fetchEncounterAdmissionStatus($ihomis, $enccode);

            return DepartmentRoleResolver::evaluateWardAccess(
                $targetWard,
                $encRow->toecode ?? null,
                $wardInfo['ward_code'],
                $wardInfo['ward_name'],
                $wardInfo['has_schema'],
                $admStatus
            );
        } catch (\Throwable) {
            return null;
        }
    }

    public static function recalculateStatus($enccode, ?ClearanceTransaction $transaction = null, $patientLogs = null)
    {
        $transaction ??= ClearanceTransaction::where('enccode', $enccode)->first();
        if (!$transaction) {
            return;
        }

        // Do not revert archived or cancelled transactions
        if (in_array($transaction->overall_status, ['Archived', 'Cancelled'])) {
            return;
        }

        $requiredDepartments = BillingController::getRequiredDepartmentsForWard(
            $transaction->room_ward,
            (bool) $transaction->requires_or,
            (bool) $transaction->requires_nicu,
            (bool) $transaction->requires_hdu
        );

        $patientLogs ??= ClearanceLog::where('enccode', $enccode)->get();

        $missing = [];
        foreach ($requiredDepartments as $req) {
            if (!BillingController::matchDepartmentLog($req, $patientLogs)) {
                $missing[] = $req;
            }
        }

        $newStatus = empty($missing) ? 'Cleared' : 'Routing in Progress';
        if ($transaction->overall_status !== $newStatus) {
            $updates = ['overall_status' => $newStatus];
            if ($newStatus === 'Cleared') {
                $updates['cleared_at'] = now();
            } else {
                $updates['cleared_at'] = null;
            }
            $transaction->update($updates);
        } elseif ($newStatus === 'Cleared' && $transaction->cleared_at === null) {
            $latestLogAt = $patientLogs->max('created_at');
            $transaction->update(['cleared_at' => $latestLogAt ?? now()]);
        }
    }
}