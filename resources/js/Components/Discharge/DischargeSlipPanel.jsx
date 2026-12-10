import { Fragment, useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { usePage } from '@inertiajs/react';
import axios from 'axios';
import ConfirmDialog from '@/Components/ConfirmDialog';
import Modal from '@/Components/Modal';
import FormBcsF01 from '@/Components/Discharge/FormBcsF01';
import FormBcsF02 from '@/Components/Discharge/FormBcsF02';
import { isErWard } from '@/utils/clearanceRouting';
import {
    formatLogTimestamp,
    formatSlipDate,
    mapDispositionLabel,
    nowTimeHm,
    todayIso,
} from '@/utils/dischargeFormatters';

const STATUS_TABS = [
    { key: 'all', label: 'All Slips' },
    { key: 'discharged', label: 'Discharged' },
    { key: 'draft', label: 'Drafts' },
    { key: 'cancelled', label: 'Void' },
];

const STATUS_LABELS = {
    new: 'New Slip',
    draft: 'Draft',
    pending_ward: 'Discharged',
    discharged: 'Discharged',
    cancelled: 'Void',
};

const STATUS_BADGE_CLASSES = {
    new: 'bg-slate-100 text-slate-700 border-slate-200',
    draft: 'bg-amber-50 text-amber-800 border-amber-200',
    pending_ward: 'bg-emerald-50 text-emerald-800 border-emerald-200',
    discharged: 'bg-emerald-50 text-emerald-800 border-emerald-200',
    cancelled: 'bg-rose-50 text-rose-800 border-rose-200',
};

const ACTION_LABELS = {
    issued: 'Issued',
    draft_created: 'Drafted',
    billing_updated: 'Updated',
    cancelled: 'Voided',
};

const DISPOSITION_OPTIONS = ['IMPROVED', 'HAMA', 'TRANSFERRED', 'DIED', 'ABSCONDED'];

function makeBlankForm(user, formType = 'F01') {
    const staffName = (user?.name || '').toUpperCase();
    return {
        id: null,
        slip_number: '',
        form_type: formType,
        hospital_number: '',
        enccode: '',
        patient_name: '',
        ward_room: '',
        slip_date: todayIso(),
        is_philhealth: false,
        is_non_philhealth: false,
        is_member_dependent: false,
        is_indigent: false,
        billing_staff_name: staffName,
        billing_discharge_staff_name: '',
        billing_discharge_date: '',
        billing_discharge_time: '',
        disposition: formType === 'F02' ? 'DIED' : '',
        status: 'new',
        ihomis_source: 'manual',
        remarks: '',
        cancelled_reason: '',
        logs: [],
    };
}

function slipToForm(slip, user) {
    if (!slip) {
        return makeBlankForm(user);
    }

    return {
        id: slip.id,
        slip_number: slip.slip_number || '',
        form_type: slip.form_type || 'F01',
        hospital_number: slip.hospital_number || '',
        enccode: slip.enccode || '',
        patient_name: slip.patient_name || '',
        ward_room: slip.ward_room || '',
        slip_date: (slip.slip_date || '').slice(0, 10) || todayIso(),
        is_philhealth: Boolean(slip.is_philhealth),
        is_non_philhealth: Boolean(slip.is_non_philhealth),
        is_member_dependent: Boolean(slip.is_member_dependent),
        is_indigent: Boolean(slip.is_indigent),
        billing_staff_name: slip.billing_staff_name || (user?.name || '').toUpperCase(),
        billing_discharge_staff_name: slip.billing_discharge_staff_name || '',
        billing_discharge_date: (slip.billing_discharge_date || '').slice(0, 10),
        billing_discharge_time: slip.billing_discharge_time || '',
        disposition: slip.disposition || '',
        status: slip.status || 'discharged',
        ihomis_source: slip.ihomis_source || 'manual',
        remarks: slip.remarks || '',
        cancelled_reason: slip.cancelled_reason || '',
        logs: slip.logs || [],
    };
}

const INPUT_CLASS =
    'w-full px-3 py-2 bg-slate-50 focus:bg-white border border-slate-300 rounded-lg text-sm text-slate-900 focus:ring-2 focus:ring-teal-500 focus:border-teal-500 transition-colors disabled:bg-slate-100 disabled:text-slate-500';

export default function DischargeSlipPanel({
    initialSubView = 'workbench',
    mode = 'workspace',
    canDelete: canDeleteProp = null,
    liveSyncTick = 0,
}) {
    const { auth } = usePage().props;
    const user = auth?.user;
    const isReportsMode = mode === 'reports';
    const isAdminMode = mode === 'admin';
    const canDelete = Boolean(canDeleteProp ?? (user?.department === 'ICT / Admin'));

    const lookupInputRef = useRef(null);
    const masterSearchRef = useRef(null);
    const previewCanvasRef = useRef(null);
    const toastTimerRef = useRef(null);
    const fetchSeqRef = useRef(0);
    const isFirstSyncTickRef = useRef(true);

    const [subView, setSubView] = useState(isReportsMode ? 'masterlist' : initialSubView); // 'workbench' | 'masterlist'
    const [slips, setSlips] = useState([]);
    const [wardOptions, setWardOptions] = useState([]);
    const [pagination, setPagination] = useState({
        current_page: 1,
        last_page: 1,
        per_page: 50,
        total: 0,
        from: 0,
        to: 0,
    });
    const [stats, setStats] = useState({ issued_today: 0, discharged: 0, draft: 0, total: 0 });
    const [quickPicks, setQuickPicks] = useState({ er_clearances: [], admitted_clearances: [] });
    const [loadingList, setLoadingList] = useState(true);

    const [filters, setFilters] = useState({
        status: 'all',
        period: 'all',
        month: todayIso().slice(0, 7),
        search: '',
        philhealth: 'all',
        disposition: 'all',
        ward: 'all',
        form_type: 'all',
        page: 1,
        per_page: 50,
    });
    const [searchInput, setSearchInput] = useState('');

    const [form, setForm] = useState(() => makeBlankForm(user));
    const [isDirty, setIsDirty] = useState(false);
    const [pendingAction, setPendingAction] = useState(null);
    const [fieldErrors, setFieldErrors] = useState({});

    const [lookupQuery, setLookupQuery] = useState('');
    const [encounters, setEncounters] = useState([]);
    const [isLookingUp, setIsLookingUp] = useState(false);
    const [isSubmitting, setIsSubmitting] = useState(false);
    const [toast, setToast] = useState(null);

    const [voidTarget, setVoidTarget] = useState(null);
    const [voidReason, setVoidReason] = useState('');
    const [deleteTarget, setDeleteTarget] = useState(null);
    const [isDeleting, setIsDeleting] = useState(false);
    const [printJob, setPrintJob] = useState(null);
    const [printSeq, setPrintSeq] = useState(0);
    const [isPreparingPrint, setIsPreparingPrint] = useState(false);

    const [previewZoom, setPreviewZoom] = useState(0.72);

    useEffect(() => {
        const el = previewCanvasRef.current;
        if (!el || typeof ResizeObserver === 'undefined' || subView !== 'workbench') return undefined;

        const updateZoom = () => {
            const style = window.getComputedStyle(el);
            const padX = (parseFloat(style.paddingLeft) || 0) + (parseFloat(style.paddingRight) || 0);
            const avail = Math.max(240, el.clientWidth - padX);
            const nextZoom = Math.min(0.84, Math.max(0.36, Number((avail / 780).toFixed(3))));
            setPreviewZoom(nextZoom);
        };

        updateZoom();
        const observer = new ResizeObserver(updateZoom);
        observer.observe(el);
        return () => observer.disconnect();
    }, [subView]);

    const showToast = useCallback((text, isError = false, slipId = null, slipFormType = 'F01') => {
        if (toastTimerRef.current) {
            clearTimeout(toastTimerRef.current);
        }
        setToast({ text, isError, slipId, slipFormType });
        toastTimerRef.current = setTimeout(() => setToast(null), isError ? 5000 : 4500);
    }, []);

    const fetchSlips = useCallback(async (overrideFilters = null, { silent = false } = {}) => {
        const activeFilters = overrideFilters || filters;
        const seq = ++fetchSeqRef.current;
        if (!silent) {
            setLoadingList(true);
        }
        try {
            const res = await axios.get('/discharge-slips', { params: activeFilters });
            if (seq !== fetchSeqRef.current) return;
            setSlips(res.data.slips || []);
            setWardOptions(res.data.wards || []);
            if (res.data.pagination) {
                setPagination(res.data.pagination);
            }
            setStats(res.data.stats || { issued_today: 0, discharged: 0, draft: 0, total: 0 });
        } catch {
            if (!silent && seq === fetchSeqRef.current) {
                showToast('Unable to load discharge slips right now.', true);
            }
        } finally {
            if (!silent && seq === fetchSeqRef.current) {
                setLoadingList(false);
            }
        }
    }, [filters, showToast]);

    const fetchQuickPicks = useCallback(async () => {
        try {
            const res = await axios.get('/discharge-slips/quick-picks');
            setQuickPicks({
                er_clearances: res.data.er_clearances || [],
                admitted_clearances: res.data.admitted_clearances || [],
            });
        } catch {
            // Non-blocking quick pick error
        }
    }, []);

    useEffect(() => {
        fetchSlips();
    }, [fetchSlips]);

    useEffect(() => {
        fetchQuickPicks();
    }, [fetchQuickPicks]);

    useEffect(() => {
        if (isFirstSyncTickRef.current) {
            isFirstSyncTickRef.current = false;
            return;
        }
        if (subView === 'masterlist') {
            fetchSlips(null, { silent: true });
        } else {
            fetchQuickPicks();
        }
    }, [liveSyncTick, subView, fetchSlips, fetchQuickPicks]);

    useEffect(() => {
        if (subView !== 'masterlist') return undefined;
        const pollId = setInterval(() => {
            fetchSlips(null, { silent: true });
        }, 10000);
        return () => clearInterval(pollId);
    }, [subView, fetchSlips]);

    useEffect(() => {
        const timer = setTimeout(() => {
            setFilters((prev) => {
                if (prev.search === searchInput.trim()) return prev;
                return { ...prev, search: searchInput.trim(), page: 1 };
            });
        }, 300);
        return () => clearTimeout(timer);
    }, [searchInput]);

    const isErPatient = useMemo(() => isErWard(form.ward_room), [form.ward_room]);
    const isCadaverForm = (form.form_type || 'F01') === 'F02';
    const issuedEnccodes = useMemo(
        () => new Set(
            slips
                .filter((s) => s.status !== 'cancelled' && s.enccode && (s.form_type || 'F01') === (form.form_type || 'F01'))
                .map((s) => s.enccode),
        ),
        [slips, form.form_type],
    );

    const updateFormField = (patch) => {
        setForm((prev) => {
            const next = { ...prev, ...patch };
            if (!prev.id && Object.prototype.hasOwnProperty.call(patch, 'ward_room')) {
                const wasEr = isErWard(prev.ward_room);
                const nowEr = isErWard(patch.ward_room);
                if (!wasEr && nowEr) {
                    const staffName = (prev.billing_staff_name || user?.name || '').toUpperCase();
                    next.billing_discharge_date = prev.billing_discharge_date || todayIso();
                    next.billing_discharge_time = prev.billing_discharge_time || nowTimeHm();
                    next.billing_discharge_staff_name = prev.billing_discharge_staff_name || staffName;
                } else if (wasEr && !nowEr) {
                    next.billing_discharge_date = '';
                    next.billing_discharge_time = '';
                    next.billing_discharge_staff_name = '';
                }
            }
            return next;
        });
        setIsDirty(true);
    };

    const loadSlipIntoWorkbench = useCallback((slip) => {
        const nextForm = slipToForm(slip, user);
        setForm(nextForm);
        setIsDirty(false);
        setPendingAction(null);
        setFieldErrors({});
        setEncounters([]);
        setSubView('workbench');
    }, [user]);

    const resetToNewSlip = useCallback(() => {
        setForm(makeBlankForm(user));
        setIsDirty(false);
        setPendingAction(null);
        setFieldErrors({});
        setEncounters([]);
        setLookupQuery('');
        setSubView('workbench');
        requestAnimationFrame(() => lookupInputRef.current?.focus());
    }, [user]);

    const handleSelectSlip = (slip) => {
        if (slip.id === form.id) {
            setSubView('workbench');
            return;
        }
        if (isDirty) {
            setPendingAction({ type: 'slip', slip });
            return;
        }
        loadSlipIntoWorkbench(slip);
    };

    const handleStartNewSlip = () => {
        if (isDirty) {
            setPendingAction({ type: 'new' });
            return;
        }
        resetToNewSlip();
    };

    const confirmPendingAction = () => {
        if (!pendingAction) return;
        if (pendingAction.type === 'new') {
            resetToNewSlip();
        } else if (pendingAction.type === 'slip') {
            loadSlipIntoWorkbench(pendingAction.slip);
        }
    };

    const applyEncounter = useCallback((enc, baseData = null) => {
        if (!enc) return;
        const staffName = (user?.name || '').toUpperCase();
        const isEr = Boolean(enc.is_er ?? isErWard(enc.ward_room));
        const mappedDisp = mapDispositionLabel(enc.disposition) || '';

        setForm((prev) => ({
            ...prev,
            hospital_number: baseData?.hospital_number ?? prev.hospital_number,
            patient_name: baseData?.full_name_inline ?? prev.patient_name,
            ihomis_source: baseData?.source ?? prev.ihomis_source,
            enccode: enc.enccode || '',
            ward_room: enc.ward_room || prev.ward_room,
            slip_date: todayIso(),
            is_philhealth: Boolean(enc.is_philhealth),
            is_non_philhealth: Boolean(enc.is_non_philhealth),
            is_member_dependent: Boolean(enc.is_member_dependent),
            is_indigent: Boolean(enc.is_indigent),
            disposition: mappedDisp || prev.disposition,
            billing_staff_name: prev.billing_staff_name || staffName,
            billing_discharge_date: isEr ? todayIso() : '',
            billing_discharge_time: isEr ? nowTimeHm() : '',
            billing_discharge_staff_name: isEr ? staffName : '',
        }));
        setFieldErrors({});
        setIsDirty(true);
    }, [user]);

    const handleIhomisLookup = useCallback(async (overrideQuery = null, overrideEnc = '') => {
        const query = (overrideQuery ?? lookupQuery).trim();
        if (!query && !overrideEnc) {
            showToast('Enter a Hospital Number or Encounter Code before searching.', true);
            lookupInputRef.current?.focus();
            return;
        }
        if (query) {
            setLookupQuery(query);
        }
        setIsLookingUp(true);
        try {
            const res = await axios.get('/discharge-slips/lookup', {
                params: {
                    query,
                    enccode: overrideEnc || undefined,
                },
            });
            const data = res.data;
            setEncounters(data.encounters || []);
            if (data.selected_encounter) {
                applyEncounter(data.selected_encounter, data);
            } else {
                setForm((prev) => ({
                    ...prev,
                    hospital_number: data.hospital_number,
                    patient_name: data.full_name_inline,
                    ihomis_source: data.source || 'mysql',
                }));
                setIsDirty(true);
            }
            const encMode = data.selected_encounter?.is_er
                ? 'ER Routed (Billing Date/Time/Staff auto-filled)'
                : 'Admitted / OPD (Bottom Billing section left blank)';
            showToast(`Loaded ${data.full_name_inline} (${data.hospital_number}) · ${encMode}`);
        } catch (err) {
            showToast(err.response?.data?.detail || 'No matching patient found.', true);
        } finally {
            setIsLookingUp(false);
        }
    }, [applyEncounter, lookupQuery, showToast]);

    const handleSaveBilling = async (targetStatus) => {
        if (!isCadaverForm && targetStatus === 'discharged' && !form.is_philhealth && !form.is_non_philhealth) {
            showToast('Pull a patient from iHOMIS or Clearance first so PhilHealth membership is verified.', true);
            lookupInputRef.current?.focus();
            return;
        }
        setFieldErrors({});
        setIsSubmitting(true);

        const payload = {
            form_type: form.form_type || 'F01',
            hospital_number: form.hospital_number,
            enccode: form.enccode || null,
            patient_name: form.patient_name,
            ward_room: form.ward_room || null,
            slip_date: form.slip_date,
            is_philhealth: form.is_philhealth,
            is_non_philhealth: form.is_non_philhealth,
            is_member_dependent: form.is_member_dependent,
            is_indigent: form.is_indigent,
            billing_staff_name: form.billing_staff_name,
            billing_discharge_staff_name: form.billing_discharge_staff_name || null,
            billing_discharge_date: form.billing_discharge_date || null,
            billing_discharge_time: form.billing_discharge_time || null,
            disposition: isCadaverForm ? (form.disposition || 'DIED') : (form.disposition || null),
            ihomis_source: form.ihomis_source || 'manual',
            remarks: form.remarks || null,
            status: targetStatus,
        };

        const wasUnissued = !form.id || form.status === 'draft';

        try {
            const res = form.id
                ? await axios.patch(`/discharge-slips/${form.id}/billing`, payload)
                : await axios.post('/discharge-slips', payload);

            const savedSlip = res.data.slip;
            loadSlipIntoWorkbench(savedSlip);
            showToast(res.data.message || 'Slip saved.', false, savedSlip.id, savedSlip.form_type || 'F01');
            if (targetStatus === 'discharged' && wasUnissued && savedSlip?.id) {
                const layoutParam = (savedSlip.form_type || 'F01') === 'F02' ? '3up' : '2up';
                triggerIframePrint(`/discharge-slips/${savedSlip.id}/print?layout=${layoutParam}&autoprint=1`, 'slip');
            }
            await Promise.all([fetchSlips(), fetchQuickPicks()]);
        } catch (err) {
            const respErrors = err.response?.data?.errors || {};
            setFieldErrors(respErrors);
            const firstErr = Object.values(respErrors).flat().find(Boolean);
            showToast(firstErr || err.response?.data?.message || 'Unable to save discharge slip.', true);
        } finally {
            setIsSubmitting(false);
        }
    };

    const openVoidModal = (slip) => {
        setVoidTarget(slip);
        setVoidReason('');
    };

    const handleVoidSubmit = async (e) => {
        e.preventDefault();
        if (!voidTarget || !voidReason.trim()) return;
        setIsSubmitting(true);
        try {
            const res = await axios.patch(`/discharge-slips/${voidTarget.id}/cancel`, {
                cancelled_reason: voidReason.trim(),
            });
            const voidedSlip = res.data.slip;
            if (form.id === voidedSlip.id) {
                loadSlipIntoWorkbench(voidedSlip);
            }
            setVoidTarget(null);
            setVoidReason('');
            showToast(res.data.message || 'Discharge slip voided.');
            await Promise.all([fetchSlips(), fetchQuickPicks()]);
        } catch (err) {
            showToast(err.response?.data?.message || 'Unable to void discharge slip.', true);
        } finally {
            setIsSubmitting(false);
        }
    };

    const handleDeleteConfirm = async () => {
        if (!deleteTarget) return;
        setIsDeleting(true);
        try {
            const res = await axios.delete(`/discharge-slips/${deleteTarget.id}`);
            if (form.id === deleteTarget.id) {
                setForm(makeBlankForm(user));
                setIsDirty(false);
            }
            setDeleteTarget(null);
            showToast(res.data?.message || 'Discharge slip entry deleted.');
            await Promise.all([fetchSlips(), fetchQuickPicks()]);
        } catch (err) {
            showToast(err.response?.data?.message || 'Unable to delete discharge slip entry.', true);
        } finally {
            setIsDeleting(false);
        }
    };

    const isEditableBilling = !form.id || form.status !== 'cancelled';

    const updateFilters = (patch, resetPage = true) => {
        setFilters((prev) => ({
            ...prev,
            ...patch,
            ...(resetPage ? { page: 1 } : {}),
        }));
    };

    const reportUrl = useMemo(() => {
        const params = new URLSearchParams({
            period: filters.period === 'all' ? 'today' : filters.period,
            month: filters.month || todayIso().slice(0, 7),
            philhealth: filters.philhealth || 'all',
            disposition: filters.disposition || 'all',
            ward: filters.ward || 'all',
            form_type: filters.form_type || 'all',
            search: filters.search || '',
        });
        return `/discharge-slips/report?${params.toString()}`;
    }, [filters]);

    const triggerIframePrint = useCallback((url, kind = 'slip') => {
        if (isPreparingPrint) return;
        const nextSeq = printSeq + 1;
        setPrintSeq(nextSeq);
        setIsPreparingPrint(true);
        setPrintJob({ url, key: nextSeq, kind });
    }, [isPreparingPrint, printSeq]);

    const handlePrintReport = () => {
        triggerIframePrint(`${reportUrl}&autoprint=1`, 'report');
    };

    useEffect(() => {
        if (!isPreparingPrint) return undefined;
        const fallback = setTimeout(() => setIsPreparingPrint(false), 1800);
        return () => clearTimeout(fallback);
    }, [isPreparingPrint, printSeq]);

    return (
        <div className="flex-1 flex flex-col overflow-hidden bg-slate-50/40">
            {/* Top Header Bar (matches Billing.jsx Routing Monitor) */}
            <div className="px-6 py-5 border-b border-slate-200 bg-slate-50 flex flex-col lg:flex-row justify-between items-start lg:items-center gap-4 shrink-0">
                <div>
                    <h3 className="text-lg font-extrabold text-slate-800 tracking-tight">
                        {isReportsMode
                            ? 'Discharge Slip Reports (RMH – BCS – F01)'
                            : isAdminMode
                                ? 'Discharge Slips Management (RMH – BCS – F01)'
                                : 'Discharge Slip Workspace (RMH – BCS – F01)'}
                    </h3>
                    <p className="text-xs text-slate-500 font-medium mt-0.5">
                        {isReportsMode
                            ? 'Filter and print issued discharge slip reports for today, last 7 days, and monthly periods.'
                            : isAdminMode
                                ? 'Inspect discharge slip records, print period reports, and delete erroneous entries.'
                                : 'Query iHOMIS or routed clearances, verify PhilHealth membership, and issue official F01 discharge slips.'}
                    </p>
                </div>

                {!isReportsMode && (
                    <div className="flex flex-wrap items-center gap-3 shrink-0">
                        <div className="flex items-center p-1 bg-slate-200/80 rounded-lg shadow-inner border border-slate-200" role="tablist" aria-label="Discharge slip views">
                            <button
                                type="button"
                                role="tab"
                                aria-selected={subView === 'workbench'}
                                onClick={() => setSubView('workbench')}
                                className={`px-3 py-1.5 rounded-md text-xs font-bold transition-all flex items-center gap-1.5 ${
                                    subView === 'workbench'
                                        ? 'bg-white text-slate-800 shadow-sm'
                                        : 'text-slate-600 hover:text-slate-900'
                                }`}
                            >
                                <svg className="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z" />
                                </svg>
                                <span>Prepare / Issue Slip</span>
                            </button>
                            <button
                                type="button"
                                role="tab"
                                aria-selected={subView === 'masterlist'}
                                onClick={() => setSubView('masterlist')}
                                className={`px-3 py-1.5 rounded-md text-xs font-bold transition-all flex items-center gap-1.5 ${
                                    subView === 'masterlist'
                                        ? 'bg-white text-slate-800 shadow-sm'
                                        : 'text-slate-600 hover:text-slate-900'
                                }`}
                            >
                                <svg className="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M4 6h16M4 10h16M4 14h16M4 18h16" />
                                </svg>
                                <span>Slip Masterlist ({stats.total})</span>
                            </button>
                        </div>

                        {!isAdminMode && (
                            <button
                                type="button"
                                onClick={handleStartNewSlip}
                                className="inline-flex items-center gap-1.5 px-4 py-2 rounded-lg bg-teal-600 hover:bg-teal-700 text-white text-xs font-bold shadow-sm transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-500 focus-visible:ring-offset-1"
                            >
                                <svg className="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2.5" d="M12 4v16m8-8H4" />
                                </svg>
                                <span>New Slip</span>
                            </button>
                        )}
                    </div>
                )}
            </div>

            {/* Compact Metric Summary Strip (matches Billing.jsx) */}
            <div className="px-6 py-3 border-b border-slate-200 bg-white flex flex-wrap items-center justify-between gap-4 shrink-0">
                <div className="flex flex-wrap items-center gap-x-6 gap-y-2 text-xs">
                    <div className="flex items-center gap-2">
                        <span className="text-slate-500 font-semibold">Issued Today</span>
                        <span className="text-base font-black text-slate-900 font-mono tabular-nums">{stats.issued_today}</span>
                    </div>
                    <span className="hidden sm:inline text-slate-200" aria-hidden="true">|</span>
                    <button
                        type="button"
                        onClick={() => {
                            setFilters((prev) => ({ ...prev, status: 'discharged' }));
                            setSubView('masterlist');
                        }}
                        className="flex items-center gap-2 hover:underline"
                    >
                        <span className="text-slate-500 font-semibold">Discharged</span>
                        <span className="text-base font-black text-emerald-700 font-mono tabular-nums">{stats.discharged}</span>
                    </button>
                    <span className="hidden sm:inline text-slate-200" aria-hidden="true">|</span>
                    <button
                        type="button"
                        onClick={() => {
                            setFilters((prev) => ({ ...prev, status: 'draft' }));
                            setSubView('masterlist');
                        }}
                        className="flex items-center gap-2 hover:underline"
                    >
                        <span className="text-slate-500 font-semibold">Drafts</span>
                        <span className="text-base font-black text-amber-700 font-mono tabular-nums">{stats.draft}</span>
                    </button>
                </div>

                {form.id && subView === 'workbench' && (
                    <div className="flex items-center gap-2 text-xs">
                        <span className="text-slate-500 font-medium">Editing:</span>
                        <span className="font-mono font-bold text-slate-900 bg-slate-100 px-2 py-0.5 rounded border border-slate-200">
                            {form.slip_number}
                        </span>
                        <span
                            className={`px-2 py-0.5 rounded-full text-[11px] font-bold border ${
                                STATUS_BADGE_CLASSES[form.status] || STATUS_BADGE_CLASSES.new
                            }`}
                        >
                            {STATUS_LABELS[form.status] || form.status}
                        </span>
                    </div>
                )}
            </div>

            {/* SUB-VIEW 1: PREPARE / ISSUE WORKBENCH (Ward.jsx 2-Column Split Pattern) */}
            {subView === 'workbench' && (
                <div className="flex-1 overflow-y-auto p-6">
                    <div className="flex flex-col xl:flex-row gap-6 items-start">
                        {/* Left Intake / Form Column */}
                        <div className="w-full xl:w-[440px] shrink-0 bg-white rounded-xl border border-slate-200 shadow-sm p-5 space-y-5">
                            <div className="flex items-center justify-between border-b border-slate-100 pb-3.5">
                                <div>
                                    <h4 className="text-base font-extrabold text-slate-900">
                                        {form.id ? form.slip_number : (isCadaverForm ? 'New Cadaver Release Form' : 'New Discharge Slip')}
                                    </h4>
                                    <p className="text-xs text-slate-500 mt-0.5 font-mono truncate max-w-[270px]">
                                        {form.enccode ? form.enccode : 'Search patient or fill details manually'}
                                    </p>
                                </div>
                                <span
                                    className={`px-2.5 py-1 rounded-full text-[11px] font-bold border ${
                                        STATUS_BADGE_CLASSES[form.status] || STATUS_BADGE_CLASSES.new
                                    }`}
                                >
                                    {STATUS_LABELS[form.status] || form.status}
                                </span>
                            </div>

                            {/* Form Type Switcher: F01 (2-Up 8.5x11) vs F02 Cadaver (3-Up 8.5x13) */}
                            <div className="grid grid-cols-2 gap-1.5 p-1 bg-slate-100 rounded-lg border border-slate-200" role="group" aria-label="Slip form type">
                                {[
                                    { key: 'F01', label: 'F01 · Discharge (2-Up)' },
                                    { key: 'F02', label: 'F02 · Cadaver (3-Up)' },
                                ].map((opt) => (
                                    <button
                                        key={opt.key}
                                        type="button"
                                        disabled={Boolean(form.id)}
                                        aria-pressed={(form.form_type || 'F01') === opt.key}
                                        onClick={() => updateFormField({
                                            form_type: opt.key,
                                            disposition: opt.key === 'F02' ? 'DIED' : form.disposition,
                                        })}
                                        className={`px-2.5 py-1.5 rounded-md text-xs font-bold transition-colors disabled:cursor-not-allowed ${
                                            (form.form_type || 'F01') === opt.key
                                                ? 'bg-white text-slate-900 shadow-sm'
                                                : 'text-slate-600 hover:text-slate-900 disabled:opacity-50'
                                        }`}
                                    >
                                        {opt.label}
                                    </button>
                                ))}
                            </div>

                            {/* Patient Query & Quick-Pick Card */}
                            {!form.id && (
                                <div className="p-4 rounded-xl bg-slate-50 border border-slate-200 space-y-3">
                                    <div>
                                        <label htmlFor="ds-lookup-input" className="block text-xs font-bold text-slate-600 uppercase tracking-wider mb-1.5">
                                            Find Patient (iHOMIS / Clearance)
                                        </label>
                                        <div className="flex items-center gap-2">
                                            <div className="relative flex-1">
                                                <svg className="w-4 h-4 absolute left-3 top-2.5 text-slate-400 pointer-events-none" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                                                </svg>
                                                <input
                                                    id="ds-lookup-input"
                                                    ref={lookupInputRef}
                                                    type="text"
                                                    value={lookupQuery}
                                                    onChange={(e) => setLookupQuery(e.target.value)}
                                                    onKeyDown={(e) => {
                                                        if (e.key === 'Enter') {
                                                            e.preventDefault();
                                                            handleIhomisLookup();
                                                        }
                                                    }}
                                                    placeholder="Hospital No. or Encounter Code..."
                                                    className="w-full pl-9 pr-3 py-2 bg-white border border-slate-300 rounded-lg text-xs text-slate-900 focus:ring-2 focus:ring-teal-500 focus:border-teal-500"
                                                />
                                            </div>
                                            <button
                                                type="button"
                                                onClick={() => handleIhomisLookup()}
                                                disabled={isLookingUp}
                                                className="px-3.5 py-2 rounded-lg bg-teal-600 hover:bg-teal-700 text-white text-xs font-bold shadow-sm transition-colors disabled:opacity-50"
                                            >
                                                {isLookingUp ? 'Pulling...' : 'Pull'}
                                            </button>
                                        </div>
                                    </div>

                                    {quickPicks.er_clearances.length > 0 && (
                                        <div>
                                            <label htmlFor="ds-er-pick" className="block text-[11px] font-bold text-slate-500 uppercase tracking-wider mb-1">
                                                ER Patients with Clearance ({quickPicks.er_clearances.length})
                                            </label>
                                            <select
                                                id="ds-er-pick"
                                                defaultValue=""
                                                onChange={(e) => {
                                                    const val = e.target.value;
                                                    if (!val) return;
                                                    const [hosp, enc] = val.split('|');
                                                    handleIhomisLookup(hosp, enc);
                                                }}
                                                className="w-full px-3 py-2 bg-white border border-slate-300 rounded-lg text-xs font-medium text-slate-700 focus:ring-2 focus:ring-teal-500 focus:border-teal-500"
                                            >
                                                <option value="">Select ER patient with clearance...</option>
                                                {quickPicks.er_clearances.map((item) => (
                                                    <option key={item.enccode} value={`${item.hospital_number}|${item.enccode}`}>
                                                        [{item.overall_status}] {item.patient_name} · #{item.hospital_number}
                                                        {item.raw_disposition ? ` · ${item.raw_disposition}` : ''}
                                                        {item.has_slip ? ' (Slip Issued)' : ''}
                                                    </option>
                                                ))}
                                            </select>
                                        </div>
                                    )}

                                    {quickPicks.admitted_clearances.length > 0 && (
                                        <div>
                                            <label htmlFor="ds-admitted-pick" className="block text-[11px] font-bold text-slate-500 uppercase tracking-wider mb-1">
                                                Admitted Patients with Clearance ({quickPicks.admitted_clearances.length})
                                            </label>
                                            <select
                                                id="ds-admitted-pick"
                                                defaultValue=""
                                                onChange={(e) => {
                                                    const val = e.target.value;
                                                    if (!val) return;
                                                    const [hosp, enc] = val.split('|');
                                                    handleIhomisLookup(hosp, enc);
                                                }}
                                                className="w-full px-3 py-2 bg-white border border-slate-300 rounded-lg text-xs font-medium text-slate-700 focus:ring-2 focus:ring-teal-500 focus:border-teal-500"
                                            >
                                                <option value="">Select admitted patient with clearance...</option>
                                                {quickPicks.admitted_clearances.map((item) => (
                                                    <option key={item.enccode} value={`${item.hospital_number}|${item.enccode}`}>
                                                        [{item.room_ward}] {item.patient_name} · #{item.hospital_number} · {item.overall_status}
                                                        {item.raw_disposition ? ` · ${item.raw_disposition}` : ''}
                                                        {item.has_slip ? ' (Slip Issued)' : ''}
                                                    </option>
                                                ))}
                                            </select>
                                        </div>
                                    )}

                                    {encounters.length > 1 && (
                                        <div>
                                            <label htmlFor="ds-enc-select" className="block text-[11px] font-bold text-slate-500 uppercase tracking-wider mb-1">
                                                Encounter ({encounters.length})
                                            </label>
                                            <select
                                                id="ds-enc-select"
                                                value={form.enccode}
                                                onChange={(e) => {
                                                    const enc = encounters.find((item) => item.enccode === e.target.value);
                                                    applyEncounter(enc);
                                                }}
                                                className="w-full px-3 py-2 bg-white border border-slate-300 rounded-lg text-xs font-medium text-slate-700 focus:ring-2 focus:ring-teal-500 focus:border-teal-500"
                                            >
                                                {encounters.map((enc) => (
                                                    <option key={enc.enccode} value={enc.enccode}>
                                                        {enc.adm_date || 'Encounter'} · {enc.ward_room || enc.toecode || 'Unspecified'}
                                                        {enc.is_er ? ' [ER]' : ' [Admitted/OPD]'}
                                                        {enc.is_philhealth ? ' · PhilHealth' : ' · Non-PhilHealth'}
                                                        {issuedEnccodes.has(enc.enccode) ? ' (Issued)' : ''}
                                                    </option>
                                                ))}
                                            </select>
                                        </div>
                                    )}
                                </div>
                            )}

                            {/* Slip Details Form */}
                            <form
                                className="space-y-4"
                                onSubmit={(e) => {
                                    e.preventDefault();
                                    handleSaveBilling('discharged');
                                }}
                            >
                                <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                    <div>
                                        <label htmlFor="ds-hosp-no" className="block text-xs font-bold text-slate-500 uppercase tracking-wider mb-1">
                                            Hospital No.
                                        </label>
                                        <input
                                            id="ds-hosp-no"
                                            type="text"
                                            value={form.hospital_number}
                                            onChange={(e) => updateFormField({ hospital_number: e.target.value })}
                                            disabled={!isEditableBilling || Boolean(form.id)}
                                            required
                                            className={`${INPUT_CLASS} font-mono tabular-nums`}
                                        />
                                        {fieldErrors.hospital_number && (
                                            <p className="text-xs text-rose-600 font-medium mt-1">{fieldErrors.hospital_number[0]}</p>
                                        )}
                                    </div>

                                    <div>
                                        <label htmlFor="ds-slip-date" className="block text-xs font-bold text-slate-500 uppercase tracking-wider mb-1">
                                            Slip Date
                                        </label>
                                        <input
                                            id="ds-slip-date"
                                            type="date"
                                            value={form.slip_date}
                                            onChange={(e) => updateFormField({ slip_date: e.target.value })}
                                            disabled={!isEditableBilling}
                                            required
                                            className={`${INPUT_CLASS} tabular-nums`}
                                        />
                                        {fieldErrors.slip_date && (
                                            <p className="text-xs text-rose-600 font-medium mt-1">{fieldErrors.slip_date[0]}</p>
                                        )}
                                    </div>
                                </div>

                                <div>
                                    <label htmlFor="ds-patient-name" className="block text-xs font-bold text-slate-500 uppercase tracking-wider mb-1">
                                        Patient Name
                                    </label>
                                    <input
                                        id="ds-patient-name"
                                        type="text"
                                        value={form.patient_name}
                                        onChange={(e) => updateFormField({ patient_name: e.target.value.toUpperCase() })}
                                        disabled={!isEditableBilling}
                                        placeholder="FIRST M. LAST"
                                        required
                                        className={`${INPUT_CLASS} font-semibold`}
                                    />
                                    {fieldErrors.patient_name && (
                                        <p className="text-xs text-rose-600 font-medium mt-1">{fieldErrors.patient_name[0]}</p>
                                    )}
                                </div>

                                <div>
                                    <label htmlFor="ds-ward-room" className="block text-xs font-bold text-slate-500 uppercase tracking-wider mb-1">
                                        Originating Ward / Room
                                    </label>
                                    <input
                                        id="ds-ward-room"
                                        type="text"
                                        value={form.ward_room}
                                        onChange={(e) => updateFormField({ ward_room: e.target.value.toUpperCase() })}
                                        disabled={!isEditableBilling}
                                        placeholder="EMERGENCY ROOM / SURGICAL WARD"
                                        className={INPUT_CLASS}
                                    />
                                </div>

                                {/* Top-Right Billing Signatory */}
                                <div>
                                    <label htmlFor="ds-top-signatory" className="block text-xs font-bold text-slate-500 uppercase tracking-wider mb-1">
                                        {isCadaverForm ? 'Billing Clerk (Signature over Printed Name)' : 'Billing & Claims Signatory (Top Right)'}
                                    </label>
                                    <input
                                        id="ds-top-signatory"
                                        type="text"
                                        value={form.billing_staff_name}
                                        onChange={(e) => updateFormField({ billing_staff_name: e.target.value.toUpperCase() })}
                                        disabled={!isEditableBilling}
                                        required
                                        className={`${INPUT_CLASS} font-semibold`}
                                    />
                                    {fieldErrors.billing_staff_name && (
                                        <p className="text-xs text-rose-600 font-medium mt-1">{fieldErrors.billing_staff_name[0]}</p>
                                    )}
                                </div>

                                {isCadaverForm ? (
                                    <div className="p-3.5 rounded-xl bg-slate-50 border border-slate-200 text-xs text-slate-600">
                                        Prints <strong>3 copies on 8.5×13 folio</strong>. Nurse on Duty, Person/Family Claiming, IW Releasing, Funeral Parlor, and Security Personnel sections stay blank for manual completion on paper.
                                    </div>
                                ) : (
                                <div className="p-4 rounded-xl bg-slate-50 border border-slate-200 space-y-3">
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        <span className="text-xs font-extrabold text-slate-700">
                                            Billing &amp; Claims Section (Bottom Box)
                                        </span>
                                        <span
                                            className={`px-2 py-0.5 rounded-full text-[11px] font-bold border ${
                                                isErPatient
                                                    ? 'bg-teal-50 text-teal-800 border-teal-200'
                                                    : 'bg-white text-slate-600 border-slate-300'
                                            }`}
                                        >
                                            {isErPatient ? 'ER Routed · Auto-filled' : 'Admitted / OPD · Blank Default'}
                                        </span>
                                    </div>

                                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                                        <div>
                                            <label htmlFor="ds-billing-date" className="block text-[11px] font-bold text-slate-600 uppercase mb-1">
                                                Date of Discharge
                                            </label>
                                            <input
                                                id="ds-billing-date"
                                                type="date"
                                                value={form.billing_discharge_date}
                                                onChange={(e) => updateFormField({ billing_discharge_date: e.target.value })}
                                                disabled={!isEditableBilling}
                                                className="w-full px-2.5 py-1.5 bg-white border border-slate-300 rounded-lg text-xs text-slate-900 tabular-nums focus:ring-2 focus:ring-teal-500 disabled:bg-slate-100"
                                            />
                                        </div>

                                        <div>
                                            <label htmlFor="ds-billing-time" className="block text-[11px] font-bold text-slate-600 uppercase mb-1">
                                                Time of Discharge
                                            </label>
                                            <div className="flex items-center gap-1.5">
                                                <input
                                                    id="ds-billing-time"
                                                    type="time"
                                                    value={form.billing_discharge_time}
                                                    onChange={(e) => updateFormField({ billing_discharge_time: e.target.value })}
                                                    disabled={!isEditableBilling}
                                                    className="flex-1 px-2.5 py-1.5 bg-white border border-slate-300 rounded-lg text-xs text-slate-900 tabular-nums focus:ring-2 focus:ring-teal-500 disabled:bg-slate-100"
                                                />
                                                {isEditableBilling && (
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            updateFormField({
                                                                billing_discharge_date: todayIso(),
                                                                billing_discharge_time: nowTimeHm(),
                                                                billing_discharge_staff_name:
                                                                    form.billing_discharge_staff_name ||
                                                                    (form.billing_staff_name || user?.name || '').toUpperCase(),
                                                            })
                                                        }
                                                        className="px-2.5 py-1.5 rounded-lg border border-slate-300 bg-white hover:bg-slate-100 text-[11px] font-bold text-slate-700 transition-colors"
                                                    >
                                                        Now
                                                    </button>
                                                )}
                                            </div>
                                        </div>
                                    </div>

                                    <div>
                                        <div className="flex items-center justify-between mb-1">
                                            <label htmlFor="ds-bottom-signatory" className="block text-[11px] font-bold text-slate-600 uppercase">
                                                Billing Staff Name (Bottom Signature)
                                            </label>
                                            {isEditableBilling &&
                                                (form.billing_discharge_date ||
                                                    form.billing_discharge_time ||
                                                    form.billing_discharge_staff_name) && (
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            updateFormField({
                                                                billing_discharge_date: '',
                                                                billing_discharge_time: '',
                                                                billing_discharge_staff_name: '',
                                                            })
                                                        }
                                                        className="text-[11px] font-bold text-slate-500 hover:text-rose-600 transition-colors"
                                                    >
                                                        Clear to Blank
                                                    </button>
                                                )}
                                        </div>
                                        <input
                                            id="ds-bottom-signatory"
                                            type="text"
                                            value={form.billing_discharge_staff_name}
                                            onChange={(e) => updateFormField({ billing_discharge_staff_name: e.target.value.toUpperCase() })}
                                            disabled={!isEditableBilling}
                                            placeholder={isErPatient ? 'Auto-filled for ER' : 'Leave blank or type manually'}
                                            className="w-full px-2.5 py-1.5 bg-white border border-slate-300 rounded-lg text-xs text-slate-900 focus:ring-2 focus:ring-teal-500 disabled:bg-slate-100"
                                        />
                                    </div>
                                </div>
                                )}

                                <div>
                                    <label htmlFor="ds-remarks" className="block text-xs font-bold text-slate-500 uppercase tracking-wider mb-1">
                                        Remarks
                                    </label>
                                    <textarea
                                        id="ds-remarks"
                                        rows={2}
                                        value={form.remarks}
                                        onChange={(e) => updateFormField({ remarks: e.target.value })}
                                        disabled={!isEditableBilling}
                                        placeholder="Optional notes..."
                                        className={INPUT_CLASS}
                                    />
                                </div>

                                {/* Form Actions */}
                                <div className="pt-3 border-t border-slate-100 flex flex-wrap items-center justify-between gap-2">
                                    <div className="flex flex-wrap items-center gap-2">
                                        {isEditableBilling && (
                                            <>
                                                <button
                                                    type="submit"
                                                    disabled={isSubmitting}
                                                    className="px-4 py-2 rounded-lg bg-teal-600 hover:bg-teal-700 text-white text-xs font-bold uppercase tracking-wider shadow-sm transition-colors disabled:opacity-50"
                                                >
                                                    {isSubmitting ? 'Saving...' : (!form.id || form.status === 'draft') ? 'Issue Slip' : 'Save Changes'}
                                                </button>
                                                {(!form.id || form.status === 'draft') && (
                                                    <button
                                                        type="button"
                                                        disabled={isSubmitting}
                                                        onClick={() => handleSaveBilling('draft')}
                                                        className="px-3.5 py-2 rounded-lg border border-slate-300 bg-white hover:bg-slate-50 text-xs font-bold text-slate-700 transition-colors disabled:opacity-50"
                                                    >
                                                        Save Draft
                                                    </button>
                                                )}
                                            </>
                                        )}
                                    </div>

                                    {form.id && form.status !== 'cancelled' && (
                                        <button
                                            type="button"
                                            onClick={() => openVoidModal(form)}
                                            className="px-3 py-2 rounded-lg text-xs font-bold text-rose-600 hover:bg-rose-50 transition-colors"
                                        >
                                            Void Slip
                                        </button>
                                    )}
                                </div>
                            </form>

                            {form.status === 'cancelled' && form.cancelled_reason && (
                                <div className="p-3 rounded-lg bg-rose-50 border border-rose-200 text-xs text-rose-900">
                                    <strong>Voided:</strong> {form.cancelled_reason}
                                </div>
                            )}

                            {form.logs?.length > 0 && (
                                <div className="pt-3 border-t border-slate-100">
                                    <h5 className="text-xs font-bold text-slate-500 uppercase tracking-wider mb-2">
                                        Audit History
                                    </h5>
                                    <ul className="space-y-1.5 text-xs text-slate-600">
                                        {form.logs.map((log) => (
                                            <li key={log.id} className="flex items-center justify-between gap-2">
                                                <span>
                                                    <span className="font-bold text-slate-800">{ACTION_LABELS[log.action] || log.action}</span>
                                                    {' · '}
                                                    {log.user?.name || 'System'}
                                                </span>
                                                <span className="text-[11px] font-mono text-slate-400 tabular-nums">
                                                    {formatLogTimestamp(log.created_at)}
                                                </span>
                                            </li>
                                        ))}
                                    </ul>
                                </div>
                            )}
                        </div>

                        {/* Right Live Official Form Preview Column */}
                        <div className="flex-1 min-w-0 w-full bg-white rounded-xl border border-slate-200 shadow-sm flex flex-col overflow-hidden">
                            <div className="px-5 py-3.5 border-b border-slate-200 bg-slate-50 flex flex-wrap items-center justify-between gap-3">
                                <div className="flex items-center gap-2.5">
                                    <span className="text-sm font-extrabold text-slate-800">Official Form Preview</span>
                                    <span className="font-mono text-xs font-semibold text-slate-500 bg-white px-2 py-0.5 rounded border border-slate-200">
                                        {isCadaverForm ? 'RMH – BCS – F02 · 3-Up (8.5×13)' : 'RMH – BCS – F01 · 2-Up (8.5×11 Short)'}
                                    </span>
                                </div>

                                <div className="flex flex-wrap items-center gap-2">
                                    {form.id ? (
                                        <button
                                            type="button"
                                            disabled={isPreparingPrint}
                                            onClick={() => triggerIframePrint(`/discharge-slips/${form.id}/print?layout=${isCadaverForm ? '3up' : '2up'}&autoprint=1`, 'slip')}
                                            className="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-lg bg-teal-600 hover:bg-teal-700 text-white text-xs font-bold shadow-sm transition-colors disabled:opacity-60 disabled:cursor-not-allowed"
                                        >
                                            <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                                <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z" />
                                            </svg>
                                            <span>{isPreparingPrint && printJob?.kind === 'slip' ? 'Preparing...' : (isCadaverForm ? 'Print 3-Up' : 'Print 2-Up')}</span>
                                        </button>
                                    ) : (
                                        <span className="text-xs text-slate-500 font-medium px-2">
                                            Save or Issue to Print
                                        </span>
                                    )}
                                </div>
                            </div>

                            <div
                                ref={previewCanvasRef}
                                className="bcs-preview-stage p-5 bg-slate-100 overflow-auto flex flex-col items-center gap-3 min-h-[540px]"
                                style={{ '--preview-zoom': previewZoom }}
                            >
                                {(isCadaverForm ? [0, 1, 2] : [0, 1]).map((copyIdx) => (
                                    <Fragment key={copyIdx}>
                                        {copyIdx > 0 && (
                                            <div className="bcs-cut-divider bcs-preview-cut-divider" aria-hidden="true">
                                                <span>CUT HERE</span>
                                            </div>
                                        )}
                                        {isCadaverForm ? <FormBcsF02 slip={form} /> : <FormBcsF01 slip={form} />}
                                    </Fragment>
                                ))}
                            </div>
                        </div>
                    </div>
                </div>
            )}

            {/* SUB-VIEW 2: SLIP MASTERLIST & WARD TRACKING (matches Billing.jsx Tables) */}
            {subView === 'masterlist' && (
                <div className="flex-1 flex flex-col overflow-hidden">
                    <div className="p-4 px-6 bg-slate-50 border-b border-slate-200 space-y-3 shrink-0">
                        <div className="flex flex-col lg:flex-row lg:items-center justify-between gap-3">
                            <div className="flex flex-wrap items-center gap-1.5" role="group" aria-label="Filter slips by status">
                                {STATUS_TABS.map((tab) => (
                                    <button
                                        key={tab.key}
                                        type="button"
                                        onClick={() => updateFilters({ status: tab.key })}
                                        aria-pressed={filters.status === tab.key}
                                        className={`px-3 py-1.5 rounded-lg text-xs font-bold transition-colors border ${
                                            filters.status === tab.key
                                                ? 'bg-teal-600 text-white border-teal-600 shadow-sm'
                                                : 'bg-white text-slate-700 border-slate-200 hover:bg-slate-100'
                                        }`}
                                    >
                                        {tab.label}
                                    </button>
                                ))}
                            </div>

                            <div className="flex flex-wrap items-center gap-2">
                                <div className="inline-flex p-0.5 bg-slate-200/80 border border-slate-200 rounded-lg" role="group" aria-label="Filter masterlist by date period">
                                    {[
                                        { key: 'all', label: 'All Dates' },
                                        { key: 'today', label: 'Today' },
                                        { key: '7days', label: 'Last 7 Days' },
                                        { key: 'monthly', label: 'Monthly' },
                                    ].map((p) => (
                                        <button
                                            key={p.key}
                                            type="button"
                                            onClick={() => updateFilters({ period: p.key })}
                                            aria-pressed={filters.period === p.key}
                                            className={`px-2.5 py-1 rounded-md text-xs font-bold transition-colors ${
                                                filters.period === p.key
                                                    ? 'bg-white text-slate-900 shadow-sm'
                                                    : 'text-slate-600 hover:text-slate-900'
                                            }`}
                                        >
                                            {p.label}
                                        </button>
                                    ))}
                                </div>

                                {filters.period === 'monthly' && (
                                    <input
                                        type="month"
                                        aria-label="Filter month"
                                        value={filters.month}
                                        onChange={(e) => updateFilters({ month: e.target.value })}
                                        className="px-2.5 py-1.5 bg-white border border-slate-300 rounded-lg text-xs font-bold text-slate-700 focus:ring-2 focus:ring-teal-500"
                                    />
                                )}

                                <button
                                    type="button"
                                    onClick={handlePrintReport}
                                    disabled={isPreparingPrint}
                                    className="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-lg bg-teal-600 hover:bg-teal-700 text-white text-xs font-bold shadow-sm transition-colors disabled:opacity-60 disabled:cursor-not-allowed"
                                >
                                    <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z" />
                                    </svg>
                                    <span>
                                        {isPreparingPrint && printJob?.kind === 'report'
                                            ? 'Preparing...'
                                            : `Print Report (${
                                                filters.period === '7days'
                                                    ? 'Last 7 Days'
                                                    : filters.period === 'monthly'
                                                        ? 'Monthly'
                                                        : 'Today'
                                            })`}
                                    </span>
                                </button>
                            </div>
                        </div>

                        <div className="flex flex-wrap items-center justify-end gap-2">
                            <select
                                aria-label="Filter by form type"
                                value={filters.form_type}
                                onChange={(e) => updateFilters({ form_type: e.target.value })}
                                className="px-3 py-1.5 bg-white border border-slate-300 rounded-lg text-xs font-bold text-slate-700 focus:ring-2 focus:ring-teal-500"
                            >
                                <option value="all">All Forms</option>
                                <option value="F01">F01 · Discharge Slip</option>
                                <option value="F02">F02 · Cadaver Release</option>
                            </select>

                            <select
                                aria-label="Filter by ward"
                                value={filters.ward}
                                onChange={(e) => updateFilters({ ward: e.target.value })}
                                className="px-3 py-1.5 bg-white border border-slate-300 rounded-lg text-xs font-bold text-slate-700 focus:ring-2 focus:ring-teal-500"
                            >
                                <option value="all">All Wards</option>
                                {wardOptions.map((w) => (
                                    <option key={w} value={w}>
                                        {w}
                                    </option>
                                ))}
                            </select>

                            <select
                                aria-label="Filter by PhilHealth membership"
                                value={filters.philhealth}
                                onChange={(e) => updateFilters({ philhealth: e.target.value })}
                                className="px-3 py-1.5 bg-white border border-slate-300 rounded-lg text-xs font-bold text-slate-700 focus:ring-2 focus:ring-teal-500"
                            >
                                <option value="all">All Membership</option>
                                <option value="philhealth">PhilHealth</option>
                                <option value="non_philhealth">Non-PhilHealth</option>
                            </select>

                            <select
                                aria-label="Filter by disposition"
                                value={filters.disposition}
                                onChange={(e) => updateFilters({ disposition: e.target.value })}
                                className="px-3 py-1.5 bg-white border border-slate-300 rounded-lg text-xs font-bold text-slate-700 focus:ring-2 focus:ring-teal-500"
                            >
                                <option value="all">All Dispositions</option>
                                {DISPOSITION_OPTIONS.map((d) => (
                                    <option key={d} value={d}>
                                        {d}
                                    </option>
                                ))}
                            </select>

                            <div className="relative w-full sm:w-72">
                                <svg className="w-4 h-4 absolute left-3 top-2 text-slate-400 pointer-events-none" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                                </svg>
                                <input
                                    ref={masterSearchRef}
                                    type="text"
                                    aria-label="Search discharge slips"
                                    value={searchInput}
                                    onChange={(e) => setSearchInput(e.target.value)}
                                    placeholder="Search Slip #, Hosp #, Name..."
                                    className="w-full pl-9 pr-8 py-1.5 bg-white border border-slate-300 rounded-lg text-xs text-slate-900 focus:ring-2 focus:ring-teal-500"
                                />
                                {searchInput && (
                                    <button
                                        type="button"
                                        aria-label="Clear search"
                                        onClick={() => setSearchInput('')}
                                        className="absolute right-2.5 top-2 text-slate-400 hover:text-slate-600"
                                    >
                                        <svg className="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2.5" d="M6 18L18 6M6 6l12 12" />
                                        </svg>
                                    </button>
                                )}
                            </div>
                        </div>
                    </div>

                    <div className="flex-1 overflow-auto bg-slate-50/40">
                        {loadingList && slips.length === 0 ? (
                            <div className="p-8 space-y-3">
                                {[1, 2, 3, 4].map((row) => (
                                    <div key={row} className="h-14 rounded-xl bg-white border border-slate-200 animate-pulse motion-reduce:animate-none" />
                                ))}
                            </div>
                        ) : slips.length === 0 ? (
                            <div className="flex flex-col items-center justify-center p-20 text-center">
                                <div className="bg-white p-4 rounded-full border border-slate-200 mb-3">
                                    <svg className="w-8 h-8 text-slate-400" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="1.5" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                                    </svg>
                                </div>
                                <h4 className="text-sm font-bold text-slate-800">No Discharge Slips Found</h4>
                                <p className="text-xs text-slate-500 mt-1 max-w-sm">
                                    {isReportsMode || isAdminMode
                                        ? 'No discharge slip entries match the selected period or filters.'
                                        : 'Pull a patient from iHOMIS or Routed Clearances in Prepare / Issue Slip to create your first RMH-BCS-F01 discharge slip.'}
                                </p>
                                {!isReportsMode && !isAdminMode && (
                                    <button
                                        type="button"
                                        onClick={handleStartNewSlip}
                                        className="mt-4 px-4 py-2 rounded-lg bg-teal-600 hover:bg-teal-700 text-white text-xs font-bold shadow-sm transition-colors"
                                    >
                                        Prepare New Slip
                                    </button>
                                )}
                            </div>
                        ) : (
                            <table className="min-w-full divide-y divide-slate-200 bg-white text-xs">
                                <thead className="bg-slate-50 sticky top-0 z-10 border-b border-slate-200">
                                    <tr className="text-[11px] font-extrabold uppercase tracking-wider text-slate-500">
                                        <th className="pl-6 pr-3 py-3 text-left">Control No.</th>
                                        <th className="px-3.5 py-3 text-left">Patient &amp; Hospital #</th>
                                        <th className="px-3.5 py-3 text-left">Ward / Room</th>
                                        <th className="px-3.5 py-3 text-left">Membership &amp; Disposition</th>
                                        <th className="px-3.5 py-3 text-left">Status &amp; Timestamps</th>
                                        <th className="pl-3.5 pr-6 py-3 text-right">Actions</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-200">
                                    {slips.map((slip) => (
                                        <tr key={slip.id} className="hover:bg-slate-50/80 transition-colors">
                                            <td className="pl-6 pr-3 py-3.5 align-top whitespace-nowrap">
                                                <div className="flex items-center gap-1.5">
                                                    <span className="font-mono font-bold text-slate-900">{slip.slip_number}</span>
                                                    <span
                                                        className={`px-1.5 py-0.5 rounded text-[11px] font-bold border ${
                                                            slip.form_type === 'F02'
                                                                ? 'bg-slate-800 text-white border-slate-800'
                                                                : 'bg-slate-100 text-slate-600 border-slate-200'
                                                        }`}
                                                    >
                                                        {slip.form_type === 'F02' ? 'F02 Cadaver' : 'F01'}
                                                    </span>
                                                </div>
                                                <div className="text-[11px] text-slate-500 tabular-nums mt-0.5">
                                                    {formatSlipDate(slip.slip_date)}
                                                </div>
                                            </td>
                                            <td className="px-3.5 py-3.5 align-top">
                                                <div className="font-bold text-sm text-slate-900">{slip.patient_name}</div>
                                                <div className="text-[11px] font-mono text-slate-500 mt-0.5 tabular-nums">
                                                    {slip.hospital_number}
                                                </div>
                                            </td>
                                            <td className="px-3.5 py-3.5 align-top">
                                                <span className="inline-flex items-center px-2 py-0.5 rounded bg-slate-100 text-slate-800 border border-slate-200 font-bold text-[11px]">
                                                    {slip.ward_room || 'Unspecified'}
                                                </span>
                                            </td>
                                            <td className="px-3.5 py-3.5 align-top">
                                                <div className="flex flex-wrap items-center gap-1.5">
                                                    {slip.form_type === 'F02' ? (
                                                        <span className="px-2 py-0.5 rounded-full text-[11px] font-bold bg-slate-100 text-slate-800 border border-slate-300">
                                                            Cadaver Release (3-Up)
                                                        </span>
                                                    ) : (
                                                        <span
                                                            className={`px-2 py-0.5 rounded-full text-[11px] font-bold border ${
                                                                slip.is_philhealth
                                                                    ? 'bg-emerald-50 text-emerald-800 border-emerald-200'
                                                                    : 'bg-slate-100 text-slate-700 border-slate-200'
                                                            }`}
                                                        >
                                                            {slip.is_philhealth
                                                                ? slip.is_indigent
                                                                    ? 'PhilHealth · Indigent'
                                                                    : 'PhilHealth'
                                                                : 'Non-PhilHealth'}
                                                        </span>
                                                    )}
                                                    {slip.disposition && (
                                                        <span className="px-2 py-0.5 rounded-full text-[11px] font-bold bg-white text-slate-700 border border-slate-200">
                                                            {slip.disposition}
                                                        </span>
                                                    )}
                                                </div>
                                            </td>
                                            <td className="px-3.5 py-3.5 align-top">
                                                <span
                                                    className={`inline-flex items-center px-2.5 py-0.5 rounded-full text-[11px] font-bold border ${
                                                        STATUS_BADGE_CLASSES[slip.status] || STATUS_BADGE_CLASSES.new
                                                    }`}
                                                >
                                                    {STATUS_LABELS[slip.status] || slip.status}
                                                </span>
                                                <div className="text-[11px] text-slate-500 mt-1">
                                                    {slip.billing_staff_name || slip.billing_user?.name || '-'}
                                                </div>
                                            </td>
                                            <td className="pl-3.5 pr-6 py-3.5 align-top text-right whitespace-nowrap">
                                                <div className="inline-flex items-center justify-end gap-1.5">
                                                    {!isReportsMode && (
                                                        <button
                                                            type="button"
                                                            onClick={() => handleSelectSlip(slip)}
                                                            className="px-2.5 py-1.5 rounded-lg border border-slate-300 bg-white hover:bg-slate-50 text-xs font-bold text-slate-700 transition-colors"
                                                        >
                                                            Open
                                                        </button>
                                                    )}
                                                    <button
                                                        type="button"
                                                        disabled={isPreparingPrint}
                                                        onClick={() => triggerIframePrint(`/discharge-slips/${slip.id}/print?layout=${slip.form_type === 'F02' ? '3up' : '2up'}&autoprint=1`, 'slip')}
                                                        className="px-2.5 py-1.5 rounded-lg bg-teal-600 hover:bg-teal-700 text-white text-xs font-bold transition-colors disabled:opacity-60 disabled:cursor-not-allowed"
                                                    >
                                                        Print
                                                    </button>
                                                    {!isReportsMode && slip.status !== 'cancelled' && (
                                                        <button
                                                            type="button"
                                                            onClick={() => openVoidModal(slip)}
                                                            className="px-2 py-1.5 rounded-lg text-xs font-bold text-rose-600 hover:bg-rose-50 transition-colors"
                                                        >
                                                            Void
                                                        </button>
                                                    )}
                                                    {canDelete && (
                                                        <button
                                                            type="button"
                                                            onClick={() => setDeleteTarget(slip)}
                                                            className="px-2.5 py-1.5 rounded-lg border border-rose-200 bg-rose-50 hover:bg-rose-100 text-xs font-bold text-rose-700 transition-colors"
                                                        >
                                                            Delete
                                                        </button>
                                                    )}
                                                </div>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        )}
                    </div>

                    {pagination.total > 0 && (
                        <div className="px-6 py-3 bg-slate-50 border-t border-slate-200 flex flex-col sm:flex-row items-center justify-between gap-2 text-xs text-slate-600 font-medium tabular-nums shrink-0">
                            <span>
                                Showing <strong>{pagination.from}</strong> to <strong>{pagination.to}</strong> of{' '}
                                <strong>{pagination.total}</strong> slips
                            </span>
                            <div className="flex items-center gap-2">
                                <select
                                    aria-label="Slips per page"
                                    value={filters.per_page}
                                    onChange={(e) => updateFilters({ per_page: Number(e.target.value) })}
                                    className="px-2 py-1 rounded-md border border-slate-300 bg-white text-xs font-bold text-slate-700 focus:ring-1 focus:ring-teal-500"
                                >
                                    <option value={25}>25 / page</option>
                                    <option value={50}>50 / page</option>
                                    <option value={100}>100 / page</option>
                                </select>
                                <button
                                    type="button"
                                    onClick={() => updateFilters({ page: Math.max(1, pagination.current_page - 1) }, false)}
                                    disabled={pagination.current_page <= 1}
                                    className="px-3 py-1 rounded-md border border-slate-300 bg-white hover:bg-slate-100 disabled:opacity-40 font-bold text-slate-700"
                                >
                                    Prev
                                </button>
                                <span className="px-2 font-mono font-bold">
                                    Page {pagination.current_page} of {pagination.last_page}
                                </span>
                                <button
                                    type="button"
                                    onClick={() => updateFilters({ page: Math.min(pagination.last_page, pagination.current_page + 1) }, false)}
                                    disabled={pagination.current_page >= pagination.last_page}
                                    className="px-3 py-1 rounded-md border border-slate-300 bg-white hover:bg-slate-100 disabled:opacity-40 font-bold text-slate-700"
                                >
                                    Next
                                </button>
                            </div>
                        </div>
                    )}
                </div>
            )}

            {/* Modal: Void Discharge Slip */}
            <Modal
                show={Boolean(voidTarget)}
                onClose={() => { if (!isSubmitting) setVoidTarget(null); }}
                closeable={!isSubmitting}
                maxWidth="md"
                panelClassName="border border-slate-200"
            >
                {voidTarget && (
                    <form onSubmit={handleVoidSubmit} className="p-6 space-y-4">
                        <div className="border-b border-slate-100 pb-3">
                            <h3 className="text-base font-extrabold text-slate-900">
                                Void Discharge Slip
                            </h3>
                            <p className="text-xs text-slate-500 mt-0.5">
                                <span className="font-mono font-bold text-slate-700">{voidTarget.slip_number}</span> · {voidTarget.patient_name}
                            </p>
                        </div>

                        <div>
                            <label htmlFor="modal-void-reason" className="block text-xs font-bold text-slate-600 uppercase tracking-wider mb-1">
                                Reason for Voiding
                            </label>
                            <textarea
                                id="modal-void-reason"
                                rows={3}
                                required
                                autoFocus
                                maxLength={500}
                                value={voidReason}
                                onChange={(e) => setVoidReason(e.target.value)}
                                placeholder="Enter why this slip is being voided..."
                                className={INPUT_CLASS}
                            />
                        </div>

                        <div className="flex justify-end gap-2.5 pt-3 border-t border-slate-100">
                            <button
                                type="button"
                                disabled={isSubmitting}
                                onClick={() => setVoidTarget(null)}
                                className="px-4 py-2 rounded-lg border border-slate-300 bg-white text-xs font-bold text-slate-700 hover:bg-slate-50"
                            >
                                Keep Slip
                            </button>
                            <button
                                type="submit"
                                disabled={isSubmitting || !voidReason.trim()}
                                className="px-4 py-2 rounded-lg bg-rose-600 hover:bg-rose-700 text-white text-xs font-bold shadow-sm disabled:opacity-50"
                            >
                                {isSubmitting ? 'Voiding...' : 'Confirm Void'}
                            </button>
                        </div>
                    </form>
                )}
            </Modal>

            {/* ConfirmDialog: Delete Wrong Discharge Slip Entry (ICT / Admin only) */}
            <ConfirmDialog
                show={Boolean(deleteTarget)}
                onClose={() => { if (!isDeleting) setDeleteTarget(null); }}
                onConfirm={handleDeleteConfirm}
                title="Delete Discharge Slip Entry"
                message={
                    deleteTarget
                        ? `Permanently delete discharge slip ${deleteTarget.slip_number} for ${deleteTarget.patient_name}? Use this only to remove an erroneous entry. The patient clearance record will remain untouched.`
                        : ''
                }
                confirmLabel="Delete Entry"
                tone="danger"
                loading={isDeleting}
            />

            {/* ConfirmDialog: Unsaved Changes Guard */}
            <ConfirmDialog
                show={Boolean(pendingAction)}
                onClose={() => setPendingAction(null)}
                onConfirm={confirmPendingAction}
                title="Discard Unsaved Changes?"
                message="You have unsaved edits on the current discharge slip. Switching now will discard those edits."
                confirmLabel="Discard Changes"
                cancelLabel="Keep Editing"
                tone="warning"
            />

            {/* Hidden iframe triggers native browser print preview directly over the dashboard */}
            {printJob && (
                <iframe
                    key={`discharge-print-${printJob.key}`}
                    src={printJob.url}
                    onLoad={(e) => {
                        const frameWin = e.currentTarget?.contentWindow;
                        try {
                            frameWin?.addEventListener('afterprint', () => {
                                setPrintJob(null);
                                setIsPreparingPrint(false);
                            }, { once: true });
                        } catch {
                            // Ignore cross-origin frame access errors
                        }
                        setTimeout(() => setIsPreparingPrint(false), 700);
                    }}
                    style={{
                        position: 'fixed',
                        top: '-10000px',
                        left: '-10000px',
                        width: '8.5in',
                        height: '13in',
                        border: 'none',
                    }}
                    title="Discharge Slip Print Frame"
                />
            )}

            {/* Floating Toast Notification (matches Billing.jsx & Ward.jsx) */}
            {toast && (
                <div
                    role={toast.isError ? 'alert' : 'status'}
                    className={`fixed top-6 right-6 z-[300] flex items-center gap-3 text-white px-5 py-3.5 rounded-xl shadow-2xl ${
                        toast.isError ? 'bg-rose-600' : 'bg-teal-600'
                    }`}
                >
                    <span className="font-bold text-sm">{toast.text}</span>
                    {toast.slipId && !toast.isError && (
                        <button
                            type="button"
                            disabled={isPreparingPrint}
                            onClick={() => triggerIframePrint(`/discharge-slips/${toast.slipId}/print?layout=${toast.slipFormType === 'F02' ? '3up' : '2up'}&autoprint=1`, 'slip')}
                            className="px-2.5 py-1 rounded-lg bg-white/20 hover:bg-white/30 text-xs font-extrabold uppercase tracking-wider transition-colors disabled:opacity-60"
                        >
                            Print
                        </button>
                    )}
                    <button
                        type="button"
                        aria-label="Dismiss notification"
                        onClick={() => setToast(null)}
                        className="text-white/80 hover:text-white p-0.5 rounded transition-colors"
                    >
                        <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2.5" d="M6 18L18 6M6 6l12 12" />
                        </svg>
                    </button>
                </div>
            )}
        </div>
    );
}
