import { useState, useEffect, useRef } from 'react';
import { Head, Link, router, usePage } from '@inertiajs/react';
import PortalLayout from '@/Layouts/PortalLayout';
import Modal from '@/Components/Modal';
import ConfirmDialog from '@/Components/ConfirmDialog';
import OxygenRemarksModal from '@/Components/OxygenRemarksModal';
import WardErFlagsSection from '@/Components/WardErFlagsSection';
import useWardRoutingForm from '@/hooks/useWardRoutingForm';
import axios from 'axios';
import { getRequiredDepartments, isDepartmentCleared, findDepartmentRemark, supportsAdditionalClearance, isAdmittedWard, isErWard } from '@/utils/clearanceRouting';

function PhilHealthBadge({ isPhilHealth }) {
    if (typeof isPhilHealth !== 'boolean') {
        return null;
    }

    return (
        <span
            className={`inline-flex items-center px-2 py-0.5 rounded text-[11px] font-bold border ${
                isPhilHealth
                    ? 'bg-emerald-50 text-emerald-800 border-emerald-200'
                    : 'bg-slate-100 text-slate-700 border-slate-300'
            }`}
        >
            {isPhilHealth ? 'PhilHealth' : 'Non-PhilHealth'}
        </span>
    );
}

export default function Ward({
    searchQuery,
    routingTargetWard = null,
    patient,
    activeQueue = [],
    clearedQueue = [],
    admittedPatients = [],
    incomingClearancePending = null,
    incomingClearanceHistory = null,
    incomingNicuPending = [],
    incomingNicuHistory = [],
    demoWard = null,
    demoWardOptions = [],
    demoQuickPatients = [],
}) {
    const { auth } = usePage().props;
    const isDemoStation = Boolean(demoWard);
    const wardName = demoWard || auth.user.department;
    const effectiveRoutingWard = routingTargetWard || wardName;
    const wardLower = (wardName || '').toLowerCase().trim();
    const isSurgOrthoWard = wardLower.includes('ortho') || wardLower.includes('surg');
    const isNicuStation = wardLower === 'nicu' || wardLower.includes('neonatal');
    const isHduStation = wardLower === 'hdu' || wardLower === 'ckd' || wardLower.includes('dialysis');
    const clearanceStation = isNicuStation
        ? {
            dept: 'NICU',
            tabLabel: 'NICU Clearances',
            ordersKey: 'nicuOrders',
            pendingHeading: 'Pending Babies Requiring NICU Clearance',
            emptyPending: 'No pending NICU clearance requests.',
            historyHeading: 'Recently Cleared by NICU',
            clearedBadge: 'NICU Cleared',
            clearButton: 'Clear NICU',
            modalTitle: 'NICU Clearance Inspection',
            emptyOrders: 'No pending NICU-specific charges found in iHOMIS. Ready to clear if baby has no unsettled NICU items.',
            confirmTitle: 'Confirm NICU Clearance',
            confirmSubject: 'this baby',
            remarkTitle: 'NICU Pending Remark',
            remarkLabel: 'Reason why NICU clearance is pending',
            toastCleared: 'NICU clearance recorded!',
            toastRemarkSaved: 'NICU pending remark updated.',
            inspectError: 'Could not load NICU orders from iHOMIS. Close and try again before clearing.',
            clearError: 'Failed to clear NICU station. Please try again.',
            remarkError: 'Failed to save NICU pending remark.',
        }
        : isHduStation
            ? {
                dept: 'HDU',
                tabLabel: 'HDU Clearances',
                ordersKey: 'hduOrders',
                pendingHeading: 'Pending Patients Requiring HDU Clearance',
                emptyPending: 'No pending HDU clearance requests.',
                historyHeading: 'Recently Cleared by HDU',
                clearedBadge: 'HDU Cleared',
                clearButton: 'Clear HDU',
                modalTitle: 'HDU Clearance Inspection',
                emptyOrders: 'No pending HDU-specific charges found in iHOMIS. Ready to clear if patient has no unsettled HDU items.',
                confirmTitle: 'Confirm HDU Clearance',
                confirmSubject: 'this patient',
                remarkTitle: 'HDU Pending Remark',
                remarkLabel: 'Reason why HDU clearance is pending',
                toastCleared: 'HDU clearance recorded!',
                toastRemarkSaved: 'HDU pending remark updated.',
                inspectError: 'Could not load HDU orders from iHOMIS. Close and try again before clearing.',
                clearError: 'Failed to clear HDU station. Please try again.',
                remarkError: 'Failed to save HDU pending remark.',
            }
            : null;
    const stationPending = incomingClearancePending ?? incomingNicuPending;
    const stationHistory = incomingClearanceHistory ?? incomingNicuHistory;
    const showAdditionalClearance = supportsAdditionalClearance(effectiveRoutingWard);
    const showPhilHealthBadge = isAdmittedWard(effectiveRoutingWard);
    const showAdmittedTab = showPhilHealthBadge;
    const isEr = isErWard(effectiveRoutingWard);

    const [toast, setToast] = useState(null);
    const [admittedSearch, setAdmittedSearch] = useState('');
    const [admittedPhilHealthFilter, setAdmittedPhilHealthFilter] = useState('all');
    const [admittedMghOnly, setAdmittedMghOnly] = useState(false);
    const [admittedPage, setAdmittedPage] = useState(1);
    const ADMITTED_PER_PAGE = 10;
    const [nicuInspectModal, setNicuInspectModal] = useState({ open: false, patient: null, orders: [], loading: false, error: null });
    const [nicuClearTarget, setNicuClearTarget] = useState(null);
    const [isClearingNicu, setIsClearingNicu] = useState(false);
    const [nicuRemarkTarget, setNicuRemarkTarget] = useState(null);
    const [nicuRemarkText, setNicuRemarkText] = useState('');
    const [isSavingNicuRemark, setIsSavingNicuRemark] = useState(false);
    const [rerouteTarget, setRerouteTarget] = useState(null);
    const [rerouteReason, setRerouteReason] = useState('');
    const [isRerouting, setIsRerouting] = useState(false);

    const previousClearedCount = useRef(clearedQueue.length);
    const queueSearchRef = useRef(null);
    const toastTimerRef = useRef(null);

    const showToast = (text, isError = false) => {
        if (toastTimerRef.current) {
            clearTimeout(toastTimerRef.current);
        }
        setToast({ text, isError });
        toastTimerRef.current = setTimeout(() => setToast(null), isError ? 4000 : 3000);
    };

    const {
        activeTab,
        setActiveTab,
        queueSearch,
        setQueueSearch,
        isRouting,
        isSearching,
        showOxygenModal,
        setShowOxygenModal,
        highlightedEnccode,
        setHighlightedEnccode,
        cardRefs,
        form,
        setForm,
        handleOxygenToggle,
        handleRoutePatient,
        trimmedQueueSearch,
        filteredDisplayQueue,
        hasSearchedNoMatch,
        routedInQueue: routedInWardQueue,
        handleViewInQueue,
        suppressNextAutoSearch,
    } = useWardRoutingForm({
        targetWard: effectiveRoutingWard,
        searchUrl: isDemoStation ? '/admin/demo/route-patient' : '/',
        searchQuery,
        patient,
        activeQueue,
        clearedQueue,
        includeRoomWardInPayload: !isHduStation,
        includeAdditionalClearance: showAdditionalClearance,
        includeDiagnosisInSearch: true,
        includeErFlagsInPayload: true,
        onSuccess: () => {
            showToast('Patient successfully routed for clearance!');
        },
        onError: (errors) => {
            const serverMessage = Object.values(errors || {}).flat().find(Boolean);
            showToast(serverMessage || 'Failed to route patient. Check inputs.', true);
        },
    });

    useEffect(() => {
        const handleSlashShortcut = (event) => {
            if (event.key !== '/' || event.ctrlKey || event.metaKey || event.altKey) return;
            if (showOxygenModal || nicuInspectModal.open || nicuClearTarget || nicuRemarkTarget || rerouteTarget) return;
            const target = event.target;
            if (target && (['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName) || target.isContentEditable)) {
                return;
            }
            event.preventDefault();
            queueSearchRef.current?.focus();
        };
        window.addEventListener('keydown', handleSlashShortcut);
        return () => window.removeEventListener('keydown', handleSlashShortcut);
    }, [showOxygenModal, nicuInspectModal.open, nicuClearTarget, nicuRemarkTarget, rerouteTarget]);

    useEffect(() => {
        const reloadKeys = [
            'activeQueue',
            'clearedQueue',
            'patient',
            'clearances',
            ...(showAdmittedTab ? ['admittedPatients'] : []),
            ...(clearanceStation ? ['incomingClearancePending', 'incomingClearanceHistory', 'incomingNicuPending', 'incomingNicuHistory'] : []),
        ];

        if (window.Echo) {
            window.Echo.channel('clearance-updates')
                .listen('PatientRouted', () => { 
                    router.reload({ 
                        only: reloadKeys, 
                        preserveScroll: true, 
                        preserveState: true 
                    });
                });
        }

        const pollInterval = setInterval(() => {
            router.reload({ 
                only: reloadKeys, 
                preserveScroll: true, 
                preserveState: true 
            });
        }, 5000); 

        return () => {
            clearInterval(pollInterval);
            if (window.Echo) window.Echo.leaveChannel('clearance-updates');
        };
    }, [Boolean(clearanceStation), showAdmittedTab]);

    useEffect(() => {
        if (!showAdmittedTab && activeTab === 'admitted') {
            setActiveTab('active');
        }
    }, [showAdmittedTab, activeTab, setActiveTab]);

    useEffect(() => {
        setAdmittedPage(1);
    }, [admittedSearch, admittedPhilHealthFilter, admittedMghOnly, wardName]);

    useEffect(() => {
        if (clearedQueue.length > previousClearedCount.current) {
            new Audio('/sounds/notif.wav').play().catch(() => {});
        }
        previousClearedCount.current = clearedQueue.length;
    }, [clearedQueue.length]);

    const openNicuInspect = async (item) => {
        if (!clearanceStation) return;
        setNicuInspectModal({ open: true, patient: item, orders: [], loading: true, error: null });
        try {
            const res = await axios.get(`/clearance-data/fetch?enccode=${encodeURIComponent(item.enccode)}`, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            });
            const payload = res.data?.props || res.data?.data || res.data || {};
            setNicuInspectModal({ open: true, patient: item, orders: payload[clearanceStation.ordersKey] || [], loading: false, error: null });
        } catch {
            setNicuInspectModal({
                open: true,
                patient: item,
                orders: [],
                loading: false,
                error: clearanceStation.inspectError,
            });
        }
    };

    const executeClearNicu = () => {
        if (!nicuClearTarget || !clearanceStation) return;
        setIsClearingNicu(true);
        router.post('/clearance', {
            enccode: nicuClearTarget.enccode,
            department: clearanceStation.dept,
        }, {
            preserveScroll: true,
            onSuccess: () => {
                setNicuClearTarget(null);
                setNicuInspectModal({ open: false, patient: null, orders: [], loading: false, error: null });
                showToast(clearanceStation.toastCleared);
            },
            onError: (errors) => {
                const msg = Object.values(errors || {}).flat().find(Boolean);
                setNicuClearTarget(null);
                showToast(msg || clearanceStation.clearError, true);
            },
            onFinish: () => setIsClearingNicu(false),
        });
    };

    const handleDemoWardChange = (nextWard) => {
        router.post('/admin/demo/ward', { ward: nextWard }, {
            preserveScroll: true,
        });
    };

    const loadPatientIntoIntake = (hospitalNumber, dateAdmitted = null, enccode = null) => {
        suppressNextAutoSearch(hospitalNumber);
        setForm((prev) => ({
            ...prev,
            hospital_number: hospitalNumber,
            ...(dateAdmitted ? { arrival_datetime: dateAdmitted } : {}),
        }));
        router.get(isDemoStation ? '/admin/demo/route-patient' : '/', { search: enccode || hospitalNumber }, {
            preserveState: true,
            preserveScroll: true,
        });
    };

    const handlePickDemoPatient = (sample) => {
        loadPatientIntoIntake(sample.hpercode);
    };

    return (
        <PortalLayout>
            <Head title={`${wardName} Dashboard`} />

            <div className="flex flex-col w-full bg-slate-100 min-h-[calc(100vh-64px)] font-sans">
                {isDemoStation && (
                    <div className="mx-6 mt-6 bg-white rounded-xl shadow-sm border border-amber-300 px-5 py-4 flex flex-col lg:flex-row lg:items-center justify-between gap-4">
                        <div className="flex flex-wrap items-center gap-3">
                            <div>
                                <div className="text-[11px] font-black uppercase tracking-wider text-amber-800">
                                    Demo Ward Simulator
                                </div>
                                <p className="text-xs text-slate-600">
                                    Pick a sample station and patient below to test routing and F07 printing in your sandbox.
                                </p>
                            </div>
                            <select
                                aria-label="Select simulated ward station"
                                value={wardName}
                                onChange={(e) => handleDemoWardChange(e.target.value)}
                                className="py-1.5 pl-3 pr-8 bg-slate-50 border border-slate-300 rounded-lg text-xs font-bold text-slate-800 focus:ring-2 focus:ring-teal-500 focus:border-teal-500"
                            >
                                {demoWardOptions.map((opt) => (
                                    <option key={opt} value={opt}>{opt}</option>
                                ))}
                            </select>
                        </div>

                        <div className="flex flex-wrap items-center gap-2">
                            {demoQuickPatients.map((sample) => (
                                <button
                                    key={sample.enccode}
                                    type="button"
                                    onClick={() => handlePickDemoPatient(sample)}
                                    title={sample.note}
                                    className="px-2.5 py-1.5 rounded-lg text-xs font-bold bg-teal-50 hover:bg-teal-100 text-teal-900 border border-teal-200 transition-colors text-left"
                                >
                                    <span className="font-mono text-[11px] text-teal-700 mr-1.5">{sample.hpercode}</span>
                                    <span>{sample.name.replace(' [DEMO]', '')}</span>
                                </button>
                            ))}
                            <Link
                                href="/admin"
                                className="px-3 py-1.5 rounded-lg text-xs font-bold bg-slate-900 hover:bg-slate-800 text-white transition-colors"
                            >
                                Back to ICT Portal
                            </Link>
                        </div>
                    </div>
                )}

            <div className="flex flex-col md:flex-row gap-6 w-full p-6 flex-1">
                
                {/* LEFT SIDEBAR: INTAKE FORM */}
                <div className="bg-white rounded-xl shadow-sm border border-slate-200 p-5 flex flex-col shrink-0 w-full md:w-80 h-fit">
                    <div className="mb-6 px-2 pt-2 border-b border-slate-100 pb-4 flex justify-between items-start">
                        <div>
                            <h2 className="text-[11px] font-black text-teal-600 uppercase tracking-widest mb-1">Clinical Station</h2>
                            <div className="text-xl font-bold text-slate-800">{wardName}</div>
                            {effectiveRoutingWard !== wardName && (
                                <p className="text-[11px] font-semibold text-teal-700 mt-1">
                                    Routing under {effectiveRoutingWard}
                                </p>
                            )}
                        </div>
                    </div>

                    <form onSubmit={handleRoutePatient} className="space-y-5 flex-1">
                        <div>
                            <label htmlFor="ward-hospital-number" className="block text-xs font-bold text-slate-500 uppercase tracking-wide mb-1 flex justify-between">
                                <span>Hospital Number</span>
                                {isSearching && <span className="text-teal-600 font-semibold">Searching...</span>}
                            </label>
                            <input 
                                id="ward-hospital-number"
                                type="text" 
                                value={form.hospital_number}
                                onChange={e => setForm({...form, hospital_number: e.target.value})}
                                className="w-full px-3 py-2 bg-slate-50 border border-slate-300 rounded-lg text-sm focus:ring-2 focus:ring-teal-500 font-mono uppercase transition-colors" 
                                placeholder="e.g. 000000128607" 
                                required 
                            />
                        </div>

                        <div className="bg-slate-50 p-3 rounded-lg border border-slate-200">
                            <span className="block text-xs font-bold text-slate-500 uppercase tracking-wide mb-1">Patient Name</span>
                            {isSearching ? (
                                <div className="w-full h-8 bg-slate-200 animate-pulse motion-reduce:animate-none rounded border border-slate-300"></div>
                            ) : (
                                <div>
                                    <input 
                                        type="text" 
                                        aria-label="Patient Name"
                                        value={form.patient_name}
                                        readOnly
                                        className="w-full px-0 py-1 bg-transparent border-transparent text-sm font-bold text-slate-800 focus:ring-0 uppercase cursor-default" 
                                        placeholder="LASTNAME, FIRSTNAME" 
                                    />
                                    {patient?.enccode && (
                                        <p className="text-[11px] font-mono text-slate-400 mt-1 uppercase">ENC: {patient.enccode}</p>
                                    )}
                                    {patient?.ihomis_ward_name && (
                                        <p className="text-[11px] font-semibold text-slate-600 mt-1">
                                            iHOMIS Ward: {patient.ihomis_ward_name} ({patient.ihomis_ward_code})
                                        </p>
                                    )}
                                    {showPhilHealthBadge && typeof patient?.is_philhealth === 'boolean' && (
                                        <div className="mt-2">
                                            <PhilHealthBadge isPhilHealth={patient.is_philhealth} />
                                        </div>
                                    )}
                                    {!patient?.is_routed && patient?.ward_access_error && (
                                        <div role="alert" className="mt-2 rounded-md border border-rose-300 bg-rose-50 px-2.5 py-2 text-xs text-rose-900">
                                            <p className="font-bold">Ward Access Restricted</p>
                                            <p className="text-[11px] text-rose-800 mt-0.5">{patient.ward_access_error}</p>
                                        </div>
                                    )}
                                    {hasSearchedNoMatch && (
                                        <div role="status" className="mt-2 rounded-md border border-amber-300 bg-amber-50 px-2.5 py-2 text-xs text-amber-900">
                                            <p className="font-bold">No iHOMIS encounter found</p>
                                            <p className="text-[11px] text-amber-800 mt-0.5">Verify the hospital number or encounter code and try again.</p>
                                        </div>
                                    )}
                                </div>
                            )}
                        </div>

                        <div>
                            <label htmlFor="ward-arrival-input" className="block text-xs font-bold text-slate-500 uppercase tracking-wide mb-1">
                                {isEr ? 'Arrival Time' : 'Date Admitted'}
                            </label>
                            <input 
                                id="ward-arrival-input"
                                type={isEr ? 'datetime-local' : 'date'} 
                                value={form.arrival_datetime}
                                onChange={e => setForm({...form, arrival_datetime: e.target.value})}
                                className="w-full px-3 py-2 bg-slate-50 border border-slate-300 rounded-lg text-sm focus:ring-2 focus:ring-teal-500" 
                                required 
                            />
                        </div>

                        <div>
                            <label htmlFor="ward-disposition" className="block text-xs font-bold text-slate-500 uppercase tracking-wide mb-1">Disposition</label>
                            <select 
                                id="ward-disposition"
                                value={form.disposition}
                                onChange={e => setForm({...form, disposition: e.target.value})}
                                className="w-full px-3 py-2 bg-slate-50 border border-slate-300 rounded-lg text-sm focus:ring-2 focus:ring-teal-500" 
                                required
                            >
                                <option value="">Select status...</option>
                                <option value="Improved">Improved</option>
                                <option value="HAMA">HAMA</option>
                                <option value="Transferred">Transferred</option>
                                <option value="Absconded">Absconded</option>
                                <option value="Died">Died</option>
                            </select>
                        </div>

                        {/* REQUIRED YES/NO RADIO BUTTONS FOR ER */}
                        {wardName === 'Emergency Room' && (
                            <WardErFlagsSection
                                form={form}
                                setForm={setForm}
                                onOxygenToggle={handleOxygenToggle}
                                procedureInputId="er-procedure-type"
                                containerClassName="bg-slate-50 p-4 rounded-lg border border-slate-200 space-y-4 mt-4"
                            />
                        )}

                        {/* ADDITIONAL CLEARANCE TOGGLES FOR ADMITTED WARDS (EXCLUDES ER & OUTPATIENT) */}
                        {showAdditionalClearance && (
                        <div className="bg-slate-50 p-3.5 rounded-lg border border-slate-200 space-y-2.5">
                            <div className="flex items-center justify-between">
                                <span className="text-[11px] font-bold text-slate-500 uppercase tracking-wider">
                                    Additional Clearance
                                </span>
                                <span className="text-[10px] font-semibold text-slate-400 uppercase">
                                    Optional
                                </span>
                            </div>

                            {/* OR CLEARANCE TOGGLE */}
                            <button
                                type="button"
                                disabled={isSurgOrthoWard}
                                aria-pressed={isSurgOrthoWard ? true : Boolean(form.requires_or)}
                                onClick={() => setForm(prev => ({ ...prev, requires_or: !prev.requires_or }))}
                                className={`w-full flex items-center justify-between gap-3 px-3 py-2.5 rounded-lg border text-left transition-all ${
                                    isSurgOrthoWard
                                        ? 'bg-teal-50/70 border-teal-200 text-teal-800 cursor-default'
                                        : form.requires_or
                                            ? 'bg-teal-50 border-teal-500 text-teal-900 ring-1 ring-teal-500 shadow-sm'
                                            : 'bg-white border-slate-300 text-slate-700 hover:bg-slate-100'
                                }`}
                            >
                                <div className="min-w-0">
                                    <div className="text-xs font-extrabold uppercase tracking-wide flex items-center gap-1.5">
                                        <span>Clear in OR</span>
                                        {isSurgOrthoWard && (
                                            <span className="text-[10px] font-bold px-1.5 py-0.5 rounded bg-teal-100 text-teal-700">Default</span>
                                        )}
                                    </div>
                                    <p className="text-[11px] text-slate-500 leading-tight mt-0.5">
                                        {isSurgOrthoWard ? 'Included automatically for this ward' : 'Operating Room clearance (e.g. C-Section / Surgery)'}
                                    </p>
                                </div>
                                <span
                                    aria-hidden="true"
                                    className={`shrink-0 inline-flex items-center w-10 h-5 rounded-full p-0.5 transition-colors ${
                                        (isSurgOrthoWard || form.requires_or) ? 'bg-teal-600 justify-end' : 'bg-slate-300 justify-start'
                                    }`}
                                >
                                    <span className="w-4 h-4 rounded-full bg-white shadow-sm"></span>
                                </span>
                            </button>

                            {/* BABY / NICU CLEARANCE TOGGLE */}
                            <button
                                type="button"
                                disabled={isNicuStation}
                                aria-pressed={isNicuStation ? true : Boolean(form.requires_nicu)}
                                onClick={() => setForm(prev => ({ ...prev, requires_nicu: !prev.requires_nicu }))}
                                className={`w-full flex items-center justify-between gap-3 px-3 py-2.5 rounded-lg border text-left transition-all ${
                                    isNicuStation
                                        ? 'bg-sky-50/70 border-sky-200 text-sky-800 cursor-default'
                                        : form.requires_nicu
                                            ? 'bg-sky-50 border-sky-500 text-sky-900 ring-1 ring-sky-500 shadow-sm'
                                            : 'bg-white border-slate-300 text-slate-700 hover:bg-slate-100'
                                }`}
                            >
                                <div className="min-w-0">
                                    <div className="text-xs font-extrabold uppercase tracking-wide flex items-center gap-1.5">
                                        <span>Baby / NICU Clearance</span>
                                        {isNicuStation && (
                                            <span className="text-[10px] font-bold px-1.5 py-0.5 rounded bg-sky-100 text-sky-700">Current</span>
                                        )}
                                    </div>
                                    <p className="text-[11px] text-slate-500 leading-tight mt-0.5">
                                        {isNicuStation ? 'Originating from NICU ward' : 'Toggle if patient is a Baby requiring NICU clearance'}
                                    </p>
                                </div>
                                <span
                                    aria-hidden="true"
                                    className={`shrink-0 inline-flex items-center w-10 h-5 rounded-full p-0.5 transition-colors ${
                                        (isNicuStation || form.requires_nicu) ? 'bg-sky-600 justify-end' : 'bg-slate-300 justify-start'
                                    }`}
                                >
                                    <span className="w-4 h-4 rounded-full bg-white shadow-sm"></span>
                                </span>
                            </button>

                            {/* HDU CLEARANCE TOGGLE */}
                            <button
                                type="button"
                                aria-pressed={Boolean(form.requires_hdu)}
                                onClick={() => setForm(prev => ({ ...prev, requires_hdu: !prev.requires_hdu }))}
                                className={`w-full flex items-center justify-between gap-3 px-3 py-2.5 rounded-lg border text-left transition-all ${
                                    form.requires_hdu
                                        ? 'bg-indigo-50 border-indigo-500 text-indigo-900 ring-1 ring-indigo-500 shadow-sm'
                                        : 'bg-white border-slate-300 text-slate-700 hover:bg-slate-100'
                                }`}
                            >
                                <div className="min-w-0">
                                    <div className="text-xs font-extrabold uppercase tracking-wide flex items-center gap-1.5">
                                        <span>Clear in HDU</span>
                                    </div>
                                    <p className="text-[11px] text-slate-500 leading-tight mt-0.5">
                                        Hemodialysis Unit clearance (e.g. Dialysis / CKD)
                                    </p>
                                </div>
                                <span
                                    aria-hidden="true"
                                    className={`shrink-0 inline-flex items-center w-10 h-5 rounded-full p-0.5 transition-colors ${
                                        form.requires_hdu ? 'bg-indigo-600 justify-end' : 'bg-slate-300 justify-start'
                                    }`}
                                >
                                    <span className="w-4 h-4 rounded-full bg-white shadow-sm"></span>
                                </span>
                            </button>
                        </div>
                        )}

                        <div className="pt-2 mt-6 border-t border-slate-100">
                            {patient?.is_routed ? (
                                <div className="space-y-2.5">
                                    <div className="w-full bg-emerald-50 border border-emerald-200 text-emerald-800 font-bold py-2.5 px-3 rounded-lg flex items-center justify-center space-x-2 text-sm">
                                        <svg className="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2.5" d="M5 13l4 4L19 7"></path></svg>
                                        <span>
                                            {patient?.routed_ward && patient.routed_ward.toLowerCase() !== effectiveRoutingWard.toLowerCase()
                                                ? `Already Routed (${patient.routed_ward})`
                                                : 'Already Routed'}
                                        </span>
                                    </div>
                                    <div className="grid grid-cols-1 gap-2">
                                        {routedInWardQueue && (
                                            <button
                                                type="button"
                                                onClick={handleViewInQueue}
                                                className="w-full bg-slate-800 hover:bg-slate-900 text-white font-bold py-2.5 px-3 rounded-lg shadow-sm transition-colors flex items-center justify-center space-x-2 text-xs"
                                            >
                                                <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"></path><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"></path></svg>
                                                <span>View in Queue</span>
                                            </button>
                                        )}
                                        <a
                                            href={`/print-clearance/document?enccode=${encodeURIComponent(patient.enccode)}`}
                                            target="_blank"
                                            rel="noreferrer"
                                            className="w-full bg-teal-600 hover:bg-teal-700 text-white font-bold py-2.5 px-3 rounded-lg shadow-sm transition-colors flex items-center justify-center space-x-2 text-xs"
                                        >
                                            <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"></path></svg>
                                            <span>Print F07</span>
                                        </a>
                                        {showAdditionalClearance && patient?.can_reroute && (
                                            <button
                                                type="button"
                                                onClick={() => {
                                                    setRerouteTarget({
                                                        enccode: patient.enccode,
                                                        patient_name: patient.name,
                                                        hospital_number: form.hospital_number || patient.hpercode,
                                                    });
                                                    setRerouteReason('');
                                                }}
                                                className="w-full bg-amber-600 hover:bg-amber-700 text-white font-bold py-2.5 px-3 rounded-lg shadow-sm transition-colors flex items-center justify-center space-x-2 text-xs"
                                            >
                                                <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"></path></svg>
                                                <span>Re-Route Clearance</span>
                                            </button>
                                        )}
                                    </div>
                                </div>
                            ) : (
                                <button 
                                    type="submit" 
                                    disabled={!patient || patient.can_route === false || isRouting}
                                    className="w-full bg-teal-600 hover:bg-teal-700 disabled:bg-slate-400 text-white font-bold py-3 px-4 rounded-lg shadow-sm transition-colors flex items-center justify-center space-x-2 disabled:cursor-not-allowed"
                                >
                                    {isRouting ? (
                                        <>
                                            <svg className="w-5 h-5 animate-spin" fill="none" viewBox="0 0 24 24"><circle className="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="4"></circle><path className="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path></svg>
                                            <span>Routing...</span>
                                        </>
                                    ) : (
                                        <>
                                            <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M12 6v6m0 0v6m0-6h6m-6 0H6"></path></svg>
                                            <span>Route Clearance</span>
                                        </>
                                    )}
                                </button>
                            )}
                        </div>
                    </form>
                </div>

                {/* MAIN CONTENT: DYNAMIC TRACKING */}
                <div className="flex-1 bg-white rounded-xl shadow-sm border border-slate-200 flex flex-col overflow-hidden">
                    
                    <div className="px-6 py-4 border-b border-slate-200 bg-slate-50 flex flex-col lg:flex-row justify-between items-stretch lg:items-center gap-4 shrink-0">
                        <div className="flex items-center space-x-3">
                            <h3 className="text-lg font-bold text-slate-800">Clearance Tracker</h3>
                            <span className="inline-flex rounded-full h-2 w-2 bg-teal-500" title="Live Sync Active" aria-hidden="true"></span>
                        </div>
                        
                        <div className="flex flex-col sm:flex-row items-stretch sm:items-center gap-3">
                            <div className="relative w-full sm:w-64">
                                <svg className="w-4 h-4 absolute left-3 top-2.5 text-slate-400 pointer-events-none" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                                <input
                                    ref={queueSearchRef}
                                    type="text"
                                    value={queueSearch}
                                    onChange={(e) => setQueueSearch(e.target.value)}
                                    aria-label="Search clearance tracker queue"
                                    placeholder="Search queue (name or #)..."
                                    className="w-full pl-9 pr-8 py-1.5 rounded-lg border-slate-300 shadow-sm focus:ring-2 focus:ring-teal-500 focus:border-teal-500 text-sm transition-all"
                                />
                                {queueSearch ? (
                                    <button
                                        type="button"
                                        onClick={() => setQueueSearch('')}
                                        aria-label="Clear queue search"
                                        className="absolute right-2.5 top-2 text-slate-400 hover:text-slate-600 p-0.5 rounded-full"
                                    >
                                        <svg className="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2.5" d="M6 18L18 6M6 6l12 12"></path></svg>
                                    </button>
                                ) : (
                                    <kbd className="hidden sm:inline-block absolute right-2.5 top-1.5 px-1.5 py-0.5 text-[10px] font-mono font-semibold text-slate-400 bg-slate-100 border border-slate-200 rounded">
                                        /
                                    </kbd>
                                )}
                            </div>

                            <div className="flex p-1 bg-slate-200/60 rounded-lg shadow-inner shrink-0 flex-wrap gap-1">
                                <button 
                                    type="button"
                                    onClick={() => setActiveTab('active')} 
                                    className={`px-4 py-1.5 text-sm font-bold rounded-md transition-all ${activeTab === 'active' ? 'bg-white text-teal-700 shadow-sm' : 'text-slate-500 hover:text-slate-700'}`}
                                >
                                    Active 
                                    {activeQueue.length > 0 && <span className="ml-1 bg-rose-500 text-white text-[11px] px-1.5 py-0.5 rounded-full">{activeQueue.length}</span>}
                                </button>
                                <button 
                                    type="button"
                                    onClick={() => setActiveTab('completed')} 
                                    className={`px-4 py-1.5 text-sm font-bold rounded-md transition-all ${activeTab === 'completed' ? 'bg-white text-teal-700 shadow-sm' : 'text-slate-500 hover:text-slate-700'}`}
                                >
                                    Completed History
                                </button>
                                {showAdmittedTab && (
                                    <button
                                        type="button"
                                        onClick={() => setActiveTab('admitted')}
                                        className={`px-4 py-1.5 text-sm font-bold rounded-md transition-all ${activeTab === 'admitted' ? 'bg-white text-teal-700 shadow-sm' : 'text-slate-500 hover:text-slate-700'}`}
                                    >
                                        Admitted Patients
                                        {admittedPatients.length > 0 && (
                                            <span className="ml-1.5 bg-teal-600 text-white text-[11px] px-1.5 py-0.5 rounded-full">{admittedPatients.length}</span>
                                        )}
                                    </button>
                                )}
                                {clearanceStation && (
                                    <button
                                        type="button"
                                        onClick={() => setActiveTab('station_clearances')}
                                        className={`px-4 py-1.5 text-sm font-bold rounded-md transition-all ${activeTab === 'station_clearances' ? 'bg-white text-sky-700 shadow-sm' : 'text-slate-500 hover:text-slate-700'}`}
                                    >
                                        {clearanceStation.tabLabel}
                                        {stationPending.length > 0 && (
                                            <span className="ml-1.5 bg-sky-600 text-white text-[11px] px-1.5 py-0.5 rounded-full">{stationPending.length}</span>
                                        )}
                                    </button>
                                )}
                            </div>
                        </div>
                    </div>

                    <div className="overflow-y-auto flex-1 p-6 space-y-4 bg-slate-50/50">
                        {activeTab === 'admitted' && showAdmittedTab ? (() => {
                            const normalizedAdmittedSearch = admittedSearch.trim().toLowerCase();
                            const effectiveSearch = normalizedAdmittedSearch || trimmedQueueSearch;
                            const searchMatched = admittedPatients.filter((item) => !effectiveSearch ||
                                (item.name || '').toLowerCase().includes(effectiveSearch) ||
                                (item.hpercode || '').toLowerCase().includes(effectiveSearch) ||
                                (item.enccode || '').toLowerCase().includes(effectiveSearch) ||
                                (item.ihomis_ward_name || '').toLowerCase().includes(effectiveSearch) ||
                                (item.ihomis_ward_code || '').toLowerCase().includes(effectiveSearch)
                            );
                            const philHealthCount = searchMatched.filter((item) => item.is_philhealth === true).length;
                            const nonPhilHealthCount = searchMatched.filter((item) => item.is_philhealth === false).length;
                            const mghCount = searchMatched.filter((item) => item.has_mgh === true).length;
                            const filteredAdmitted = searchMatched.filter((item) => {
                                if (admittedMghOnly && !item.has_mgh) return false;
                                if (admittedPhilHealthFilter === 'philhealth') return item.is_philhealth === true;
                                if (admittedPhilHealthFilter === 'non_philhealth') return item.is_philhealth === false;
                                return true;
                            });
                            const totalPages = Math.max(1, Math.ceil(filteredAdmitted.length / ADMITTED_PER_PAGE));
                            const currentPage = Math.min(admittedPage, totalPages);
                            const startIndex = (currentPage - 1) * ADMITTED_PER_PAGE;
                            const paginatedAdmitted = filteredAdmitted.slice(startIndex, startIndex + ADMITTED_PER_PAGE);

                            return (
                                <div className="space-y-4">
                                    <div className="flex flex-col gap-3">
                                        <div className="flex flex-wrap items-center justify-between gap-3">
                                            <div>
                                                <h4 className="text-xs font-black text-slate-500 uppercase tracking-wider">
                                                    Currently Admitted in {wardName} ({filteredAdmitted.length})
                                                </h4>
                                                <p className="text-xs text-slate-500 mt-0.5">
                                                    All active ward admissions with PhilHealth and May Go Home status. Select a patient to load into routing intake.
                                                </p>
                                            </div>
                                            <div className="flex flex-wrap items-center gap-2">
                                                <button
                                                    type="button"
                                                    onClick={() => setAdmittedMghOnly((prev) => !prev)}
                                                    aria-pressed={admittedMghOnly}
                                                    className={`px-3 py-1.5 rounded-lg text-xs font-bold border transition-colors ${
                                                        admittedMghOnly
                                                            ? 'bg-amber-100 text-amber-900 border-amber-400 shadow-sm'
                                                            : 'bg-white text-slate-600 border-slate-300 hover:bg-slate-50'
                                                    }`}
                                                >
                                                    May Go Home ({mghCount})
                                                </button>
                                                <div className="inline-flex p-1 bg-slate-200/70 rounded-lg border border-slate-200 gap-1">
                                                    {[
                                                        { key: 'all', label: `All (${searchMatched.length})` },
                                                        { key: 'philhealth', label: `PhilHealth (${philHealthCount})` },
                                                        { key: 'non_philhealth', label: `Non-PhilHealth (${nonPhilHealthCount})` },
                                                    ].map((opt) => (
                                                        <button
                                                            key={opt.key}
                                                            type="button"
                                                            onClick={() => setAdmittedPhilHealthFilter(opt.key)}
                                                            className={`px-3 py-1 rounded-md text-xs font-bold transition-colors ${
                                                                admittedPhilHealthFilter === opt.key
                                                                    ? 'bg-white text-teal-700 shadow-sm'
                                                                    : 'text-slate-600 hover:text-slate-900'
                                                            }`}
                                                        >
                                                            {opt.label}
                                                        </button>
                                                    ))}
                                                </div>
                                            </div>
                                        </div>

                                        <div className="relative">
                                            <svg className="w-4 h-4 absolute left-3 top-2.5 text-slate-400 pointer-events-none" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                                            <input
                                                type="text"
                                                value={admittedSearch}
                                                onChange={(e) => setAdmittedSearch(e.target.value)}
                                                aria-label="Search currently admitted patients"
                                                placeholder="Search admitted patients (name, hospital #, encounter, or ward)..."
                                                className="w-full pl-9 pr-8 py-2 bg-white rounded-lg border border-slate-300 shadow-sm focus:ring-2 focus:ring-teal-500 focus:border-teal-500 text-sm transition-all"
                                            />
                                            {admittedSearch && (
                                                <button
                                                    type="button"
                                                    onClick={() => setAdmittedSearch('')}
                                                    aria-label="Clear admitted patient search"
                                                    className="absolute right-2.5 top-2.5 text-slate-400 hover:text-slate-600 p-0.5 rounded-full"
                                                >
                                                    <svg className="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2.5" d="M6 18L18 6M6 6l12 12"></path></svg>
                                                </button>
                                            )}
                                        </div>
                                    </div>

                                    {filteredAdmitted.length === 0 ? (
                                        <div className="bg-white border border-slate-200 rounded-xl p-8 text-center text-sm text-slate-500">
                                            No admitted patients found for {wardName} matching the current filter.
                                        </div>
                                    ) : (
                                        <>
                                            <div className="space-y-3">
                                                {paginatedAdmitted.map((item) => (
                                                    <div key={item.enccode} className="bg-white border border-slate-200 rounded-xl p-4 shadow-sm flex flex-col sm:flex-row sm:items-center justify-between gap-4 hover:shadow-md transition-shadow">
                                                        <div>
                                                            <div className="flex flex-wrap items-center gap-2">
                                                                <span className="font-bold text-slate-800 text-base">{item.name}</span>
                                                                <PhilHealthBadge isPhilHealth={item.is_philhealth} />
                                                                {item.has_mgh && (
                                                                    <span className="inline-flex items-center px-2 py-0.5 rounded text-[11px] font-bold bg-amber-100 text-amber-900 border border-amber-300">
                                                                        May Go Home
                                                                    </span>
                                                                )}
                                                                <span className="text-xs font-mono text-slate-500 bg-slate-50 border border-slate-200 px-2 py-0.5 rounded tabular-nums">
                                                                    {item.hpercode}
                                                                </span>
                                                            </div>
                                                            <p className="text-xs text-slate-500 mt-1">
                                                                <span className="font-semibold text-slate-700">{item.ihomis_ward_name} ({item.ihomis_ward_code})</span>
                                                                {' · '}ENC: <span className="font-mono">{item.enccode}</span>
                                                                {item.date_admitted ? ` · Admitted ${item.date_admitted}` : ''}
                                                            </p>
                                                        </div>
                                                        <div className="flex flex-wrap items-center gap-2 shrink-0">
                                                            {item.is_routed ? (
                                                                <>
                                                                    <span className={`inline-flex items-center px-2.5 py-1 rounded-md text-xs font-bold border ${
                                                                        item.overall_status === 'Cleared' || item.overall_status === 'Archived'
                                                                            ? 'bg-emerald-50 text-emerald-800 border-emerald-200'
                                                                            : 'bg-amber-50 text-amber-800 border-amber-200'
                                                                    }`}>
                                                                        {item.overall_status}
                                                                    </span>
                                                                    <button
                                                                        type="button"
                                                                        onClick={() => loadPatientIntoIntake(item.hpercode, item.date_admitted, item.enccode)}
                                                                        className="px-3 py-1.5 text-xs font-bold bg-white border border-slate-300 text-slate-700 hover:bg-slate-50 rounded-lg transition-colors"
                                                                    >
                                                                        View Details
                                                                    </button>
                                                                </>
                                                            ) : (
                                                                <button
                                                                    type="button"
                                                                    onClick={() => loadPatientIntoIntake(item.hpercode, item.date_admitted, item.enccode)}
                                                                    className="px-3.5 py-2 text-xs font-bold bg-teal-600 hover:bg-teal-700 text-white rounded-lg shadow-sm transition-colors"
                                                                >
                                                                    Select to Route
                                                                </button>
                                                            )}
                                                        </div>
                                                    </div>
                                                ))}
                                            </div>

                                            <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3 pt-2 border-t border-slate-200 text-xs text-slate-600">
                                                <span className="tabular-nums">
                                                    Showing {startIndex + 1}–{Math.min(startIndex + ADMITTED_PER_PAGE, filteredAdmitted.length)} of {filteredAdmitted.length}
                                                </span>
                                                {totalPages > 1 && (
                                                    <div className="flex items-center gap-1 flex-wrap">
                                                        <button
                                                            type="button"
                                                            disabled={currentPage <= 1}
                                                            onClick={() => setAdmittedPage((p) => Math.max(1, p - 1))}
                                                            className="px-2.5 py-1 rounded-md border border-slate-300 bg-white font-bold text-slate-700 hover:bg-slate-50 disabled:opacity-40 disabled:cursor-not-allowed"
                                                        >
                                                            Prev
                                                        </button>
                                                        {Array.from({ length: totalPages }, (_, i) => i + 1)
                                                            .filter((pageNum) => pageNum === 1 || pageNum === totalPages || Math.abs(pageNum - currentPage) <= 1)
                                                            .reduce((acc, pageNum, idx, arr) => {
                                                                if (idx > 0 && pageNum - arr[idx - 1] > 1) {
                                                                    acc.push(`ellipsis-${pageNum}`);
                                                                }
                                                                acc.push(pageNum);
                                                                return acc;
                                                            }, [])
                                                            .map((entry) =>
                                                                typeof entry === 'string' ? (
                                                                    <span key={entry} className="px-1.5 text-slate-400">...</span>
                                                                ) : (
                                                                    <button
                                                                        key={entry}
                                                                        type="button"
                                                                        onClick={() => setAdmittedPage(entry)}
                                                                        className={`px-2.5 py-1 rounded-md border font-bold tabular-nums transition-colors ${
                                                                            entry === currentPage
                                                                                ? 'bg-teal-600 text-white border-teal-600'
                                                                                : 'bg-white text-slate-700 border-slate-300 hover:bg-slate-50'
                                                                        }`}
                                                                    >
                                                                        {entry}
                                                                    </button>
                                                                )
                                                            )}
                                                        <button
                                                            type="button"
                                                            disabled={currentPage >= totalPages}
                                                            onClick={() => setAdmittedPage((p) => Math.min(totalPages, p + 1))}
                                                            className="px-2.5 py-1 rounded-md border border-slate-300 bg-white font-bold text-slate-700 hover:bg-slate-50 disabled:opacity-40 disabled:cursor-not-allowed"
                                                        >
                                                            Next
                                                        </button>
                                                    </div>
                                                )}
                                            </div>
                                        </>
                                    )}
                                </div>
                            );
                        })() : activeTab === 'station_clearances' && clearanceStation ? (
                            <div className="space-y-6">
                                <div>
                                    <div className="flex flex-wrap items-center justify-between gap-2 mb-3">
                                        <h4 className="text-xs font-black text-slate-500 uppercase tracking-wider">
                                            {clearanceStation.pendingHeading} ({stationPending.length})
                                        </h4>
                                        {!isDemoStation && (
                                            <a
                                                href="/reports/cost-center/daily"
                                                target="_blank"
                                                rel="noreferrer"
                                                className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-bold bg-white border border-slate-300 text-slate-700 hover:bg-slate-50 rounded-lg transition-colors"
                                            >
                                                <svg className="w-3.5 h-3.5 text-slate-500" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"></path></svg>
                                                <span>Daily History Report</span>
                                            </a>
                                        )}
                                    </div>
                                    {stationPending.length === 0 ? (
                                        <div className="bg-white border border-slate-200 rounded-xl p-8 text-center text-sm text-slate-500">
                                            {clearanceStation.emptyPending}
                                        </div>
                                    ) : (
                                        <div className="space-y-3">
                                            {stationPending
                                                .filter((item) => !trimmedQueueSearch ||
                                                    (item.name || '').toLowerCase().includes(trimmedQueueSearch) ||
                                                    (item.hospital_number || '').toLowerCase().includes(trimmedQueueSearch) ||
                                                    (item.ward || '').toLowerCase().includes(trimmedQueueSearch))
                                                .map((item) => (
                                                    <div key={item.enccode} className="bg-white border border-sky-200 rounded-xl p-4 shadow-sm flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                                                        <div>
                                                            <div className="flex flex-wrap items-center gap-2">
                                                                <span className="font-bold text-slate-800 text-base">{item.name}</span>
                                                                <span className="text-xs font-mono text-slate-500 bg-slate-50 border border-slate-200 px-2 py-0.5 rounded">{item.hospital_number}</span>
                                                                <span className="text-[11px] font-bold px-2 py-0.5 rounded bg-sky-100 text-sky-800 border border-sky-200">{item.ward}</span>
                                                            </div>
                                                            <p className="text-xs text-slate-500 mt-1">
                                                                Disposition: <span className="font-semibold text-slate-700">{item.disposition || 'N/A'}</span>
                                                                {' · '}Routed {new Date(item.date).toLocaleString()}
                                                            </p>
                                                            {item.diagnosis && (
                                                                <p className="text-xs text-slate-600 mt-1">
                                                                    Diagnosis: <span className="font-semibold text-slate-800">{item.diagnosis}</span>
                                                                </p>
                                                            )}
                                                            {item.pending_remark?.remarks && (
                                                                <div className="mt-2 inline-flex items-start gap-1.5 px-2.5 py-1.5 rounded-lg bg-amber-50 border border-amber-200 text-xs text-amber-900">
                                                                    <span className="font-bold shrink-0">Pending Reason:</span>
                                                                    <span>{item.pending_remark.remarks}</span>
                                                                </div>
                                                            )}
                                                        </div>
                                                        <div className="flex flex-wrap items-center gap-2 shrink-0">
                                                            <button
                                                                type="button"
                                                                onClick={() => {
                                                                    setNicuRemarkTarget(item);
                                                                    setNicuRemarkText(item.pending_remark?.remarks || '');
                                                                }}
                                                                className="px-3 py-2 text-xs font-bold bg-amber-50 border border-amber-300 text-amber-900 hover:bg-amber-100 rounded-lg transition-colors"
                                                            >
                                                                {item.pending_remark?.remarks ? 'Edit Remark' : 'Add Remark'}
                                                            </button>
                                                            <button
                                                                type="button"
                                                                onClick={() => openNicuInspect(item)}
                                                                className="px-3.5 py-2 text-xs font-bold bg-white border border-slate-300 text-slate-700 hover:bg-slate-50 rounded-lg transition-colors"
                                                            >
                                                                Inspect Orders
                                                            </button>
                                                            <button
                                                                type="button"
                                                                onClick={() => setNicuClearTarget(item)}
                                                                className="px-4 py-2 text-xs font-bold bg-sky-600 hover:bg-sky-700 text-white rounded-lg shadow-sm transition-colors"
                                                            >
                                                                {clearanceStation.clearButton}
                                                            </button>
                                                        </div>
                                                    </div>
                                                ))}
                                        </div>
                                    )}
                                </div>

                                {stationHistory.length > 0 && (
                                    <div>
                                        <h4 className="text-xs font-black text-slate-400 uppercase tracking-wider mb-3">
                                            {clearanceStation.historyHeading} ({stationHistory.length})
                                        </h4>
                                        <div className="space-y-2">
                                            {stationHistory.slice(0, 15).map((item) => (
                                                <div key={item.enccode} className="bg-white border border-emerald-200/80 rounded-xl px-4 py-3 flex items-center justify-between gap-3">
                                                    <div>
                                                        <div className="flex items-center gap-2">
                                                            <span className="font-bold text-slate-700 text-sm">{item.name}</span>
                                                            <span className="text-[11px] font-mono text-slate-400">{item.hospital_number}</span>
                                                            <span className="text-[11px] font-semibold px-2 py-0.5 rounded bg-slate-100 text-slate-600">{item.ward}</span>
                                                        </div>
                                                        <div className="text-[11px] text-slate-400 mt-0.5">
                                                            Cleared {new Date(item.cleared_date).toLocaleString()}
                                                        </div>
                                                    </div>
                                                    <span className="inline-flex items-center gap-1 text-xs font-bold text-emerald-700 bg-emerald-50 border border-emerald-200 px-2.5 py-1 rounded-md">
                                                        <svg className="w-3.5 h-3.5 text-emerald-600 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2.5" d="M5 13l4 4L19 7"></path></svg>
                                                        <span>{clearanceStation.clearedBadge}</span>
                                                    </span>
                                                </div>
                                            ))}
                                        </div>
                                    </div>
                                )}
                            </div>
                        ) : filteredDisplayQueue.length === 0 ? (
                            <div className="text-center py-12">
                                <svg className="w-12 h-12 text-slate-200 mx-auto mb-3" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="1.5" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4"></path></svg>
                                {trimmedQueueSearch ? (
                                    <div className="space-y-2">
                                        <p className="text-sm font-medium text-slate-600">
                                            No {activeTab} clearances matching &ldquo;{queueSearch}&rdquo;.
                                        </p>
                                        <button
                                            type="button"
                                            onClick={() => setQueueSearch('')}
                                            className="text-xs font-bold text-teal-700 hover:text-teal-900 underline"
                                        >
                                            Clear queue search
                                        </button>
                                    </div>
                                ) : (
                                    <p className="text-sm font-medium text-slate-500">No {activeTab} clearances for {wardName}.</p>
                                )}
                            </div>
                        ) : (
                            filteredDisplayQueue.map((tx, idx) => {
                                const requiredDepts = getRequiredDepartments(tx.room_ward, Boolean(tx.requires_or), Boolean(tx.requires_nicu), Boolean(tx.requires_hdu));
                                const gridColsClass = requiredDepts.length >= 8
                                    ? 'md:grid-cols-4 lg:grid-cols-4 xl:grid-cols-8'
                                    : requiredDepts.length === 7
                                        ? 'md:grid-cols-4 lg:grid-cols-7'
                                        : requiredDepts.length === 6
                                            ? 'md:grid-cols-3 lg:grid-cols-6'
                                            : 'md:grid-cols-5';

                                return (
                                    <div
                                        key={tx.enccode || idx}
                                        ref={(el) => { if (tx.enccode) cardRefs.current[tx.enccode] = el; }}
                                        className={`bg-white border border-slate-200 rounded-xl p-4 shadow-sm select-none transition-all duration-300 ${highlightedEnccode === tx.enccode ? 'ring-2 ring-teal-500 border-teal-500 bg-teal-50/30' : ''} ${activeTab === 'completed' ? 'opacity-90 border-emerald-200' : 'border-slate-200 hover:shadow-md'}`}
                                    >
                                        <div className="flex justify-between items-center mb-4 border-b border-slate-100 pb-3">
                                            <div>
                                                <h4 className="font-bold text-slate-800 text-lg flex flex-wrap items-center gap-2">
                                                    {tx.patient_name}
                                                    {showPhilHealthBadge && <PhilHealthBadge isPhilHealth={tx.is_philhealth} />}
                                                    {tx.is_oecb && (
                                                        <span className="bg-amber-100 text-amber-800 text-[11px] font-bold px-2 py-0.5 rounded border border-amber-300">OECB</span>
                                                    )}
                                                    {!tx.is_oecb && tx.is_for_procedure && (
                                                        <span className="bg-sky-100 text-sky-800 text-[11px] font-bold px-2 py-0.5 rounded border border-sky-300">Procedure</span>
                                                    )}
                                                    {tx.requires_or && (
                                                        <span className="bg-teal-100 text-teal-800 text-[11px] font-bold px-2 py-0.5 rounded border border-teal-300">+ OR</span>
                                                    )}
                                                    {tx.requires_nicu && (
                                                        <span className="bg-sky-100 text-sky-800 text-[11px] font-bold px-2 py-0.5 rounded border border-sky-300">Baby / NICU</span>
                                                    )}
                                                    {tx.requires_hdu && (
                                                        <span className="bg-indigo-100 text-indigo-800 text-[11px] font-bold px-2 py-0.5 rounded border border-indigo-300">+ HDU</span>
                                                    )}
                                                    {Number(tx.reroute_count) > 0 && (
                                                        <span className="bg-amber-100 text-amber-900 text-[11px] font-bold px-2 py-0.5 rounded border border-amber-300">
                                                            Re-routed{Number(tx.reroute_count) > 1 ? ` x${tx.reroute_count}` : ''}
                                                        </span>
                                                    )}
                                                    <span className="text-xs text-slate-400 font-mono tabular-nums border border-slate-200 px-2 py-0.5 rounded bg-slate-50">{tx.hospital_number}</span>
                                                </h4>
                                                <p className="text-xs font-bold text-slate-500 uppercase tracking-wide mt-1">Disposition: {tx.disposition}</p>
                                                {!tx.is_oecb && tx.is_for_procedure && tx.procedure_type && (
                                                    <p className="text-xs text-sky-900 mt-1">
                                                        <span className="font-bold text-sky-700 uppercase tracking-wide">Procedure:</span>{' '}
                                                        <span className="font-semibold">{tx.procedure_type}</span>
                                                    </p>
                                                )}
                                                {tx.diagnosis && (
                                                    <p className="text-xs text-slate-700 mt-1">
                                                        <span className="font-bold text-slate-500 uppercase tracking-wide">Diagnosis:</span>{' '}
                                                        <span className="font-semibold text-slate-800">{tx.diagnosis}</span>
                                                    </p>
                                                )}
                                                {Number(tx.reroute_count) > 0 && tx.reroute_reason && (
                                                    <p className="text-xs text-amber-900 mt-1">
                                                        <span className="font-bold uppercase tracking-wide">Re-route Reason:</span>{' '}
                                                        <span className="font-medium">{tx.reroute_reason}</span>
                                                    </p>
                                                )}
                                            </div>
                                            <div className="text-right">
                                                {tx.overall_status === 'Cleared' || tx.overall_status === 'Archived' ? (
                                                    <div className="flex flex-wrap items-center justify-end gap-2">
                                                        <span className="inline-flex items-center px-3 py-1.5 rounded-md text-xs font-bold bg-emerald-100 text-emerald-800 border border-emerald-200">
                                                            <svg className="w-3.5 h-3.5 mr-1" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="3" d="M5 13l4 4L19 7"></path></svg>
                                                            Fully Cleared
                                                        </span>
                                                        {showAdditionalClearance && (
                                                            <button
                                                                type="button"
                                                                onClick={() => {
                                                                    setRerouteTarget(tx);
                                                                    setRerouteReason('');
                                                                }}
                                                                className="inline-flex items-center px-3 py-1.5 rounded-md text-xs font-bold bg-amber-600 text-white hover:bg-amber-700 transition-colors shadow-sm"
                                                            >
                                                                <svg className="w-3.5 h-3.5 mr-1.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"></path></svg>
                                                                Re-Route Clearance
                                                            </button>
                                                        )}
                                                        <a href={`/print-clearance/document?enccode=${encodeURIComponent(tx.enccode)}`} target="_blank" rel="noreferrer" className="inline-flex items-center px-3 py-1.5 rounded-md text-xs font-bold bg-teal-600 text-white hover:bg-teal-700 transition-colors shadow-sm">
                                                            <svg className="w-3.5 h-3.5 mr-1.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"></path></svg>
                                                            Print F07
                                                        </a>
                                                    </div>
                                                ) : (
                                                    <div className="flex flex-wrap items-center justify-end gap-2">
                                                        {showAdditionalClearance && (
                                                            <button
                                                                type="button"
                                                                onClick={() => {
                                                                    setRerouteTarget(tx);
                                                                    setRerouteReason('');
                                                                }}
                                                                className="inline-flex items-center px-3 py-1.5 rounded-md text-xs font-bold bg-amber-600 text-white hover:bg-amber-700 transition-colors shadow-sm"
                                                            >
                                                                <svg className="w-3.5 h-3.5 mr-1.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"></path></svg>
                                                                Re-Route Clearance
                                                            </button>
                                                        )}
                                                        {isDemoStation && (
                                                            <a
                                                                href={`/print-clearance/document?enccode=${encodeURIComponent(tx.enccode)}`}
                                                                target="_blank"
                                                                rel="noreferrer"
                                                                className="inline-flex items-center px-3 py-1.5 rounded-md text-xs font-bold bg-teal-600 text-white hover:bg-teal-700 transition-colors shadow-sm"
                                                            >
                                                                <svg className="w-3.5 h-3.5 mr-1.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"></path></svg>
                                                                Print F07
                                                            </a>
                                                        )}
                                                        <span className="inline-flex items-center px-3 py-1.5 rounded-md text-xs font-bold bg-amber-100 text-amber-800 border border-amber-200">
                                                            <svg className="w-3 h-3 mr-1.5 animate-spin" fill="none" viewBox="0 0 24 24"><circle className="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="4"></circle><path className="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path></svg>
                                                            Routing in Progress
                                                        </span>
                                                    </div>
                                                )}
                                            </div>
                                        </div>

                                        <div className={`grid grid-cols-2 ${gridColsClass} gap-2`}>
                                            {requiredDepts.map((dept, i) => {
                                                const isApproved = isDepartmentCleared(tx.cleared_departments, dept);
                                                const deptRemark = !isApproved ? findDepartmentRemark(tx.pending_remarks, dept) : null;
                                                
                                                return (
                                                    <div
                                                        key={i}
                                                        title={deptRemark ? `${dept}: ${deptRemark.remarks}` : undefined}
                                                        className={`border rounded-lg p-2.5 text-center cursor-default transition-all duration-500 ${isApproved ? 'bg-emerald-50 border-emerald-300 shadow-sm' : (deptRemark ? 'bg-amber-50 border-amber-300' : 'bg-slate-50 border-slate-200')}`}
                                                    >
                                                        <div className={`text-[11px] font-black uppercase mb-1 truncate transition-colors ${isApproved ? 'text-emerald-700' : (deptRemark ? 'text-amber-900' : 'text-slate-500')}`}>
                                                            {dept}
                                                        </div>
                                                        
                                                        {isApproved ? (
                                                            <span className="text-emerald-600 text-xs font-bold flex items-center justify-center space-x-1">
                                                                <svg className="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="3" d="M5 13l4 4L19 7"></path></svg>
                                                                <span>Cleared</span>
                                                            </span>
                                                        ) : (
                                                            <div className="space-y-1">
                                                                <span className="text-amber-600 text-xs font-bold flex items-center justify-center space-x-1">
                                                                    <svg className="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                                                                    <span>Pending</span>
                                                                </span>
                                                                {deptRemark && (
                                                                    <p className="text-[10px] font-semibold text-amber-900 bg-white/80 border border-amber-200 rounded px-1.5 py-0.5 line-clamp-2 leading-snug">
                                                                        {deptRemark.remarks}
                                                                    </p>
                                                                )}
                                                            </div>
                                                        )}
                                                    </div>
                                                )
                                            })}
                                        </div>

                                        {(() => {
                                            const activeRemarks = requiredDepts
                                                .filter((dept) => !isDepartmentCleared(tx.cleared_departments, dept))
                                                .map((dept) => {
                                                    const found = findDepartmentRemark(tx.pending_remarks, dept);
                                                    return found ? { dept, ...found } : null;
                                                })
                                                .filter(Boolean);

                                            const clearedRemarks = requiredDepts
                                                .filter((dept) => isDepartmentCleared(tx.cleared_departments, dept))
                                                .map((dept) => {
                                                    const found = findDepartmentRemark(tx.cleared_remarks, dept);
                                                    return found ? { dept, ...found } : null;
                                                })
                                                .filter(Boolean);

                                            if (activeRemarks.length === 0 && clearedRemarks.length === 0) return null;

                                            return (
                                                <div className="mt-3 space-y-2">
                                                    {activeRemarks.length > 0 && (
                                                        <div className="rounded-lg border border-amber-200 bg-amber-50/70 px-3 py-2.5 space-y-1.5">
                                                            <div className="text-[11px] font-bold uppercase tracking-wider text-amber-900">
                                                                Pending Cost Center Remarks
                                                            </div>
                                                            <div className="space-y-1">
                                                                {activeRemarks.map((rem) => (
                                                                    <div key={rem.dept} className="text-xs text-amber-950 flex flex-wrap items-baseline gap-x-2 gap-y-0.5">
                                                                        <span className="font-bold text-amber-900">{rem.dept}:</span>
                                                                        <span className="font-medium">{rem.remarks}</span>
                                                                        {rem.updated_by && (
                                                                            <span className="text-[11px] text-amber-800/80">
                                                                                ({rem.updated_by}{rem.updated_at ? ` · ${new Date(rem.updated_at).toLocaleTimeString('en-US', { timeZone: 'Asia/Manila', hour: '2-digit', minute: '2-digit' })}` : ''})
                                                                            </span>
                                                                        )}
                                                                    </div>
                                                                ))}
                                                            </div>
                                                        </div>
                                                    )}

                                                    {clearedRemarks.length > 0 && (
                                                        <div className="rounded-lg border border-emerald-200 bg-emerald-50/70 px-3 py-2.5 space-y-1.5">
                                                            <div className="text-[11px] font-bold uppercase tracking-wider text-emerald-900">
                                                                Cleared Station Remarks
                                                            </div>
                                                            <div className="space-y-1">
                                                                {clearedRemarks.map((rem) => (
                                                                    <div key={rem.dept} className="text-xs text-emerald-950 flex flex-wrap items-baseline gap-x-2 gap-y-0.5">
                                                                        <span className="font-bold text-emerald-900">{rem.dept}:</span>
                                                                        <span className="font-medium">{rem.remarks}</span>
                                                                        {rem.cleared_by && (
                                                                            <span className="text-[11px] text-emerald-800/80">
                                                                                ({rem.cleared_by}{rem.cleared_at ? ` · ${new Date(rem.cleared_at).toLocaleTimeString('en-US', { timeZone: 'Asia/Manila', hour: '2-digit', minute: '2-digit' })}` : ''})
                                                                            </span>
                                                                        )}
                                                                    </div>
                                                                ))}
                                                            </div>
                                                        </div>
                                                    )}
                                                </div>
                                            );
                                        })()}
                                    </div>
                                )
                            })
                        )}
                    </div>
                </div>
            </div>
            </div>

            <OxygenRemarksModal
                show={showOxygenModal}
                oxygenRemarks={form.oxygen_remarks}
                onChangeRemarks={(remarks) => setForm({ ...form, oxygen_remarks: remarks })}
                onCancel={() => {
                    setForm({ ...form, has_oxygen: 'No', oxygen_remarks: '' });
                    setShowOxygenModal(false);
                }}
                onSave={() => setShowOxygenModal(false)}
            />

            {/* NICU ORDER INSPECTION MODAL */}
            <Modal
                show={nicuInspectModal.open}
                onClose={() => {
                    if (!isClearingNicu) setNicuInspectModal({ open: false, patient: null, orders: [], loading: false, error: null });
                }}
                closeable={!isClearingNicu}
                maxWidth="lg"
                zIndexClass="z-[350]"
            >
                <div className="px-6 py-4 border-b border-slate-200 bg-slate-50 flex items-center justify-between">
                    <div>
                        <h3 className="text-base font-bold text-slate-800">
                            {clearanceStation?.modalTitle || 'Clearance Inspection'}: {nicuInspectModal.patient?.name}
                        </h3>
                        <p className="text-xs text-slate-500">
                            From {nicuInspectModal.patient?.ward} | Hosp #: <span className="font-mono tabular-nums">{nicuInspectModal.patient?.hospital_number}</span>
                        </p>
                    </div>
                    <button
                        type="button"
                        aria-label="Close modal"
                        disabled={isClearingNicu}
                        onClick={() => setNicuInspectModal({ open: false, patient: null, orders: [], loading: false, error: null })}
                        className="text-slate-400 hover:text-slate-600 p-1 rounded-lg transition-colors disabled:opacity-50"
                    >
                        <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M6 18L18 6M6 6l12 12"></path></svg>
                    </button>
                </div>
                <div className="p-6 space-y-4">
                    {nicuInspectModal.loading ? (
                        <div className="text-sm text-slate-500 py-6 text-center">Loading iHOMIS records...</div>
                    ) : nicuInspectModal.error ? (
                        <div role="alert" className="bg-rose-50 border border-rose-200 rounded-lg p-4 text-sm text-rose-800 font-medium">
                            {nicuInspectModal.error}
                        </div>
                    ) : nicuInspectModal.orders.length === 0 ? (
                        <div className="bg-emerald-50 border border-emerald-200 rounded-lg p-4 text-sm text-emerald-800 font-medium">
                            {clearanceStation?.emptyOrders}
                        </div>
                    ) : (
                        <div className="max-h-64 overflow-y-auto border border-slate-200 rounded-lg divide-y divide-slate-100">
                            {nicuInspectModal.orders.map((ord, idx) => (
                                <div key={idx} className="p-3 flex items-center justify-between text-xs">
                                    <span className="font-semibold text-slate-700">{ord.item_description}</span>
                                    <span className={`px-2 py-0.5 rounded font-bold ${ord.status === 'S' ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-800'}`}>
                                        {ord.status === 'S' ? 'Served' : ord.status}
                                    </span>
                                </div>
                            ))}
                        </div>
                    )}
                    <div className="flex justify-end gap-3 pt-2 border-t border-slate-100">
                        <button
                            type="button"
                            onClick={() => setNicuInspectModal({ open: false, patient: null, orders: [], loading: false, error: null })}
                            className="px-4 py-2 text-sm font-bold text-slate-600 hover:bg-slate-100 rounded-lg"
                        >
                            Close
                        </button>
                        <button
                            type="button"
                            disabled={nicuInspectModal.loading || Boolean(nicuInspectModal.error)}
                            onClick={() => setNicuClearTarget(nicuInspectModal.patient)}
                            className="px-4 py-2 text-sm font-bold bg-sky-600 hover:bg-sky-700 disabled:bg-slate-300 disabled:cursor-not-allowed text-white rounded-lg shadow-sm"
                        >
                            {clearanceStation?.clearButton || 'Clear'}
                        </button>
                    </div>
                </div>
            </Modal>

            <ConfirmDialog
                show={Boolean(nicuClearTarget)}
                onClose={() => { if (!isClearingNicu) setNicuClearTarget(null); }}
                onConfirm={executeClearNicu}
                title={clearanceStation?.confirmTitle || 'Confirm Clearance'}
                message={`Mark ${clearanceStation?.dept || ''} clearance as CLEARED for ${nicuClearTarget?.name || clearanceStation?.confirmSubject || 'this patient'} (from ${nicuClearTarget?.ward || 'ward'})?`}
                confirmLabel={`Yes, ${clearanceStation?.clearButton || 'Clear'}`}
                tone="teal"
                loading={isClearingNicu}
            />

            <Modal
                show={Boolean(nicuRemarkTarget)}
                onClose={() => { if (!isSavingNicuRemark) setNicuRemarkTarget(null); }}
                closeable={!isSavingNicuRemark}
                maxWidth="md"
                zIndexClass="z-[400]"
            >
                <div className="px-6 py-4 border-b border-slate-200 bg-slate-50 flex items-center justify-between">
                    <div>
                        <h3 className="text-base font-bold text-slate-800">{clearanceStation?.remarkTitle || 'Pending Remark'}</h3>
                        <p className="text-xs text-slate-500 mt-0.5">{nicuRemarkTarget?.name}</p>
                    </div>
                    <button
                        type="button"
                        aria-label="Close modal"
                        disabled={isSavingNicuRemark}
                        onClick={() => { if (!isSavingNicuRemark) setNicuRemarkTarget(null); }}
                        className="text-slate-400 hover:text-slate-600 p-1 rounded-lg transition-colors disabled:opacity-50"
                    >
                        <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M6 18L18 6M6 6l12 12"></path></svg>
                    </button>
                </div>
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        if (!nicuRemarkTarget || !clearanceStation) return;
                        setIsSavingNicuRemark(true);
                        router.post('/clearance/pending-remarks', {
                            enccode: nicuRemarkTarget.enccode,
                            department: clearanceStation.dept,
                            remarks: nicuRemarkText,
                        }, {
                            preserveScroll: true,
                            onSuccess: () => {
                                setNicuRemarkTarget(null);
                                showToast(clearanceStation.toastRemarkSaved);
                            },
                            onError: (errors) => {
                                const msg = Object.values(errors || {}).flat().find(Boolean);
                                showToast(msg || clearanceStation.remarkError, true);
                            },
                            onFinish: () => setIsSavingNicuRemark(false),
                        });
                    }}
                    className="p-6 space-y-4"
                >
                    <div>
                        <label htmlFor="nicu-pending-remark" className="block text-xs font-bold text-slate-600 uppercase tracking-wide mb-1.5">
                            {clearanceStation?.remarkLabel || 'Reason why clearance is pending'}
                        </label>
                        <textarea
                            id="nicu-pending-remark"
                            rows="3"
                            maxLength={500}
                            value={nicuRemarkText}
                            onChange={(e) => setNicuRemarkText(e.target.value)}
                            placeholder="Leave blank to clear existing remark..."
                            className="w-full px-3 py-2 bg-slate-50 border border-slate-300 rounded-lg text-sm focus:ring-2 focus:ring-teal-500 resize-y"
                            autoFocus
                        />
                    </div>
                    <div className="flex justify-end gap-2.5">
                        <button
                            type="button"
                            disabled={isSavingNicuRemark}
                            onClick={() => setNicuRemarkTarget(null)}
                            className="px-4 py-2 text-xs font-bold text-slate-600 hover:bg-slate-100 rounded-lg border border-slate-200"
                        >
                            Cancel
                        </button>
                        <button
                            type="submit"
                            disabled={isSavingNicuRemark}
                            className="px-4 py-2 text-xs font-bold bg-teal-600 hover:bg-teal-700 text-white rounded-lg shadow-sm disabled:opacity-50"
                        >
                            {isSavingNicuRemark ? 'Saving...' : 'Save Remark'}
                        </button>
                    </div>
                </form>
            </Modal>

            <Modal
                show={Boolean(rerouteTarget)}
                onClose={() => { if (!isRerouting) setRerouteTarget(null); }}
                closeable={!isRerouting}
                maxWidth="md"
                zIndexClass="z-[400]"
            >
                <div className="px-6 py-4 border-b border-slate-200 bg-slate-50 flex items-center justify-between">
                    <div>
                        <h3 className="text-base font-bold text-slate-800">Re-Route Patient Clearance</h3>
                        <p className="text-xs text-slate-500 mt-0.5">
                            {rerouteTarget?.patient_name}
                            {rerouteTarget?.hospital_number ? ` · ${rerouteTarget.hospital_number}` : ''}
                        </p>
                    </div>
                    <button
                        type="button"
                        aria-label="Close modal"
                        onClick={() => { if (!isRerouting) setRerouteTarget(null); }}
                        className="text-slate-400 hover:text-slate-600 p-1 rounded-lg transition-colors"
                    >
                        <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M6 18L18 6M6 6l12 12"></path></svg>
                    </button>
                </div>
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        if (!rerouteTarget) return;
                        const targetEnccode = rerouteTarget.enccode;
                        setIsRerouting(true);
                        router.post('/clearance/reroute', {
                            enccode: targetEnccode,
                            reason: rerouteReason,
                        }, {
                            preserveScroll: true,
                            onSuccess: () => {
                                setRerouteTarget(null);
                                setRerouteReason('');
                                setActiveTab('active');
                                setHighlightedEnccode(targetEnccode);
                                showToast('Patient re-routed! All cost centers are pending verification again.');
                            },
                            onError: (errors) => {
                                const msg = Object.values(errors || {}).flat().find(Boolean);
                                showToast(msg || 'Failed to re-route clearance. Please try again.', true);
                            },
                            onFinish: () => setIsRerouting(false),
                        });
                    }}
                    className="p-6 space-y-4"
                >
                    <div className="rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs text-amber-950 leading-relaxed">
                        Any existing department clearances, remarks, and wait timers for this encounter will be archived in re-route history and reset to <strong>Pending</strong> with a fresh clock so every cost center can re-verify before discharge.
                    </div>

                    <div>
                        <div className="text-[11px] font-bold text-slate-500 uppercase tracking-wide mb-2">Common Reasons</div>
                        <div className="flex flex-wrap gap-1.5">
                            {[
                                'Additional charges incurred',
                                'Discharge deferred / stayed overnight',
                                'New medication or procedure ordered',
                                'Updated billing / credit verification',
                            ].map((preset) => (
                                <button
                                    key={preset}
                                    type="button"
                                    onClick={() => setRerouteReason(preset)}
                                    className="px-2.5 py-1 rounded-md border border-slate-300 bg-slate-50 hover:bg-amber-50 hover:border-amber-300 text-[11px] font-semibold text-slate-700 transition-colors"
                                >
                                    {preset}
                                </button>
                            ))}
                        </div>
                    </div>

                    <div>
                        <label htmlFor="reroute-reason-input" className="block text-xs font-bold text-slate-600 uppercase tracking-wide mb-1.5">
                            Reason for Re-Routing
                        </label>
                        <textarea
                            id="reroute-reason-input"
                            rows="3"
                            maxLength={500}
                            value={rerouteReason}
                            onChange={(e) => setRerouteReason(e.target.value)}
                            placeholder="Explain why this clearance needs to be re-routed..."
                            className="w-full px-3 py-2 bg-slate-50 border border-slate-300 rounded-lg text-sm focus:ring-2 focus:ring-teal-500 resize-y"
                            required
                            autoFocus
                        />
                    </div>

                    <div className="flex justify-end gap-2.5 pt-2 border-t border-slate-100">
                        <button
                            type="button"
                            disabled={isRerouting}
                            onClick={() => setRerouteTarget(null)}
                            className="px-4 py-2 text-xs font-bold text-slate-600 hover:bg-slate-100 rounded-lg border border-slate-200 disabled:opacity-50"
                        >
                            Cancel
                        </button>
                        <button
                            type="submit"
                            disabled={isRerouting}
                            className="px-4 py-2 text-xs font-bold bg-amber-600 hover:bg-amber-700 text-white rounded-lg shadow-sm disabled:opacity-50 transition-colors"
                        >
                            {isRerouting ? 'Re-Routing...' : 'Confirm Re-Route'}
                        </button>
                    </div>
                </form>
            </Modal>

            {toast && (
                <div
                    role={toast.isError ? 'alert' : 'status'}
                    className={`fixed top-6 right-6 z-[200] flex items-center text-white px-5 py-3.5 rounded-xl shadow-2xl animate-slide-in-top motion-reduce:animate-none ${
                        toast.isError ? 'bg-rose-600' : 'bg-teal-600'
                    }`}
                >
                    <div className={`rounded-full p-1 mr-3 ${toast.isError ? 'bg-rose-500' : 'bg-teal-500'}`}>
                        {toast.isError ? (
                            <svg className="w-4 h-4 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2.5" d="M6 18L18 6M6 6l12 12"></path></svg>
                        ) : (
                            <svg className="w-4 h-4 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="3" d="M5 13l4 4L19 7"></path></svg>
                        )}
                    </div>
                    <span className="font-bold text-sm tracking-wide">{toast.text}</span>
                    <button
                        type="button"
                        aria-label="Dismiss notification"
                        onClick={() => setToast(null)}
                        className={`ml-4 transition-colors ${toast.isError ? 'text-rose-200 hover:text-white' : 'text-teal-200 hover:text-white'}`}
                    >
                        <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M6 18L18 6M6 6l12 12"></path></svg>
                    </button>
                </div>
            )}
        </PortalLayout>
    );
}