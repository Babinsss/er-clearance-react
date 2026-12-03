import React, { useEffect, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import Modal from '@/Components/Modal';
import { getRequiredDepartments, isDepartmentCleared, findDepartmentRemark, formatArrivalInputValue } from '@/utils/clearanceRouting';

export default function CostCenterWardRoutingWorkspace({
    department,
    targetWard,
    searchQuery = '',
    patient = null,
    activeQueue = [],
    clearedQueue = [],
    onToast,
}) {
    const isErTarget = targetWard === 'Emergency Room';
    const [activeTab, setActiveTab] = useState('active');
    const [queueSearch, setQueueSearch] = useState('');
    const [isRouting, setIsRouting] = useState(false);
    const [isSearching, setIsSearching] = useState(false);
    const [showOxygenModal, setShowOxygenModal] = useState(false);
    const [highlightedEnccode, setHighlightedEnccode] = useState(null);

    const cardRefs = useRef({});
    const prevPatientCode = useRef(null);

    const [form, setForm] = useState({
        hospital_number: searchQuery || '',
        patient_name: patient?.name || '',
        arrival_datetime: formatArrivalInputValue(patient?.arrival_datetime, targetWard),
        disposition: patient?.disposition || '',
        is_oecb: '',
        is_for_procedure: '',
        procedure_type: '',
        has_oxygen: '',
        oxygen_remarks: '',
    });

    useEffect(() => {
        if (form.hospital_number.length > 5 && form.hospital_number !== searchQuery) {
            setIsSearching(true);
            const timer = setTimeout(() => {
                router.get('/', { search: form.hospital_number }, {
                    preserveState: true,
                    preserveScroll: true,
                    onFinish: () => setIsSearching(false),
                });
            }, 500);
            return () => clearTimeout(timer);
        } else if (form.hospital_number.length <= 5) {
            setIsSearching(false);
        }
    }, [form.hospital_number, searchQuery]);

    useEffect(() => {
        if (patient) {
            if (patient.enccode !== prevPatientCode.current) {
                setForm((prev) => ({
                    ...prev,
                    patient_name: patient.name,
                    arrival_datetime: formatArrivalInputValue(patient.arrival_datetime, targetWard),
                    disposition: patient.disposition || '',
                    is_oecb: '',
                    is_for_procedure: '',
                    procedure_type: '',
                    has_oxygen: '',
                    oxygen_remarks: '',
                }));
                prevPatientCode.current = patient.enccode;
                setIsSearching(false);
            }
        } else {
            if (prevPatientCode.current !== null) {
                setForm((prev) => ({
                    ...prev,
                    patient_name: '',
                    arrival_datetime: '',
                    disposition: '',
                    is_oecb: '',
                    is_for_procedure: '',
                    procedure_type: '',
                    has_oxygen: '',
                    oxygen_remarks: '',
                }));
            }
            prevPatientCode.current = null;
        }
    }, [patient]);

    useEffect(() => {
        if (!highlightedEnccode) return;
        const timer = setTimeout(() => setHighlightedEnccode(null), 3500);
        return () => clearTimeout(timer);
    }, [highlightedEnccode]);

    const handleOxygenToggle = (e) => {
        const val = e.target.value;
        setForm((prev) => ({ ...prev, has_oxygen: val }));
        if (val === 'Yes') {
            setShowOxygenModal(true);
        } else {
            setForm((prev) => ({ ...prev, oxygen_remarks: '' }));
        }
    };

    const handleRoutePatient = (e) => {
        e.preventDefault();
        setIsRouting(true);

        const payload = {
            enccode: patient?.enccode,
            hospital_number: form.hospital_number,
            patient_name: form.patient_name,
            arrival_datetime: form.arrival_datetime,
            disposition: form.disposition,
        };

        if (isErTarget) {
            payload.is_oecb = form.is_oecb === 'Yes';
            payload.is_for_procedure = form.is_oecb === 'No' && form.is_for_procedure === 'Yes';
            payload.procedure_type = payload.is_for_procedure ? form.procedure_type : '';
            payload.has_oxygen = form.has_oxygen === 'Yes';
            payload.oxygen_remarks = form.oxygen_remarks;
        }

        router.post('/transactions', payload, {
            preserveScroll: true,
            onSuccess: () => {
                setIsRouting(false);
                prevPatientCode.current = null;
                setForm({
                    hospital_number: '',
                    patient_name: '',
                    arrival_datetime: '',
                    disposition: '',
                    is_oecb: '',
                    is_for_procedure: '',
                    procedure_type: '',
                    has_oxygen: '',
                    oxygen_remarks: '',
                });
                onToast?.(`${targetWard} patient successfully routed for clearance!`, false);
            },
            onError: (errors) => {
                setIsRouting(false);
                const serverMessage = Object.values(errors || {}).flat().find(Boolean);
                onToast?.(serverMessage || `Failed to route ${targetWard} patient. Check inputs.`, true);
            },
        });
    };

    const displayQueue = activeTab === 'active' ? activeQueue : clearedQueue;
    const trimmedQueueSearch = queueSearch.trim().toLowerCase();
    const filteredDisplayQueue = trimmedQueueSearch
        ? displayQueue.filter((tx) =>
            (tx.patient_name || '').toLowerCase().includes(trimmedQueueSearch) ||
            (tx.hospital_number || '').toLowerCase().includes(trimmedQueueSearch) ||
            (tx.enccode || '').toLowerCase().includes(trimmedQueueSearch) ||
            (tx.disposition || '').toLowerCase().includes(trimmedQueueSearch)
        )
        : displayQueue;

    const hasSearchedNoMatch = Boolean(
        !isSearching &&
        searchQuery &&
        patient === null &&
        form.hospital_number.trim() === searchQuery.trim()
    );

    const routedInActive = patient?.is_routed ? activeQueue.find((tx) => tx.enccode === patient.enccode) : null;
    const routedInCleared = patient?.is_routed ? clearedQueue.find((tx) => tx.enccode === patient.enccode) : null;
    const routedInTargetQueue = Boolean(routedInActive || routedInCleared);

    const handleViewInQueue = () => {
        if (!patient?.enccode) return;
        setQueueSearch('');
        setActiveTab(routedInCleared ? 'completed' : 'active');
        setHighlightedEnccode(patient.enccode);
        setTimeout(() => {
            const el = cardRefs.current[patient.enccode];
            if (el) {
                el.scrollIntoView({ behavior: 'smooth', block: 'center' });
            }
        }, 80);
    };

    return (
        <div className="flex-1 flex flex-col lg:flex-row gap-6 min-w-0">
            {/* WARD PATIENT ROUTING FORM */}
            <div className="bg-white rounded-xl shadow-sm border border-slate-200 p-5 flex flex-col shrink-0 w-full lg:w-80 h-fit">
                <div className="mb-5 pb-4 border-b border-slate-100">
                    <div className="flex items-center justify-between gap-2">
                        <span className="text-[11px] font-black text-teal-600 uppercase tracking-widest">
                            {isErTarget ? 'ER Intake' : 'Outpatient Intake'} via {department}
                        </span>
                        <span className="px-2 py-0.5 rounded bg-teal-50 text-teal-800 border border-teal-200 text-[10px] font-bold uppercase">
                            {targetWard}
                        </span>
                    </div>
                    <h3 className="text-lg font-bold text-slate-800 mt-1">
                        {isErTarget ? 'Route ER Patient' : 'Route Outpatient'}
                    </h3>
                    <p className="text-[11px] text-slate-500 mt-0.5">
                        {isErTarget
                            ? 'Routes under Emergency Room rules (5 standard ER cost centers, no Credit & Collection).'
                            : 'Routes under Outpatient rules (6 cost centers including HDU, no Credit & Collection).'}
                    </p>
                </div>

                <form onSubmit={handleRoutePatient} className="space-y-4">
                    <div>
                        <label className="block text-xs font-bold text-slate-500 uppercase tracking-wide mb-1 flex justify-between">
                            <span>Hospital Number</span>
                            {isSearching && <span className="text-teal-500 animate-pulse motion-reduce:animate-none">Searching...</span>}
                        </label>
                        <input
                            type="text"
                            value={form.hospital_number}
                            onChange={(e) => setForm({ ...form, hospital_number: e.target.value })}
                            className="w-full px-3 py-2 bg-slate-50 border border-slate-300 rounded-lg text-sm focus:ring-2 focus:ring-teal-500 font-mono uppercase transition-colors"
                            placeholder="e.g. 000000128607"
                            required
                        />
                    </div>

                    <div className="bg-slate-50 p-3 rounded-lg border border-slate-200">
                        <label className="block text-xs font-bold text-slate-500 uppercase tracking-wide mb-1">Patient Name</label>
                        {isSearching ? (
                            <div className="w-full h-8 bg-slate-200 animate-pulse motion-reduce:animate-none rounded border border-slate-300"></div>
                        ) : (
                            <div>
                                <input
                                    type="text"
                                    value={form.patient_name}
                                    readOnly
                                    className="w-full px-0 py-1 bg-transparent border-transparent text-sm font-bold text-slate-800 focus:ring-0 uppercase cursor-default"
                                    placeholder="LASTNAME, FIRSTNAME"
                                />
                                {patient?.enccode && (
                                    <p className="text-[11px] font-mono text-slate-400 mt-1 uppercase">ENC: {patient.enccode}</p>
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
                        <label className="block text-xs font-bold text-slate-500 uppercase tracking-wide mb-1">
                            {isErTarget ? 'Arrival Time' : 'Date Admitted'}
                        </label>
                        <input
                            type={isErTarget ? 'datetime-local' : 'date'}
                            value={form.arrival_datetime}
                            onChange={(e) => setForm({ ...form, arrival_datetime: e.target.value })}
                            className="w-full px-3 py-2 bg-slate-50 border border-slate-300 rounded-lg text-sm focus:ring-2 focus:ring-teal-500"
                            required
                        />
                    </div>

                    <div>
                        <label className="block text-xs font-bold text-slate-500 uppercase tracking-wide mb-1">Disposition</label>
                        <select
                            value={form.disposition}
                            onChange={(e) => setForm({ ...form, disposition: e.target.value })}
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

                    {isErTarget && (
                        <div className="bg-slate-50 p-4 rounded-lg border border-slate-200 space-y-4">
                            <div>
                                <label className="block text-xs font-bold text-slate-500 uppercase tracking-wide mb-2">
                                    Is this an OECB Patient? <span className="text-rose-500 text-sm">*</span>
                                </label>
                                <div className="flex gap-6">
                                    <label className="flex items-center space-x-2 cursor-pointer">
                                        <input
                                            type="radio"
                                            name="cc_er_is_oecb"
                                            value="Yes"
                                            checked={form.is_oecb === 'Yes'}
                                            onChange={(e) => setForm({ ...form, is_oecb: e.target.value, is_for_procedure: '', procedure_type: '' })}
                                            className="w-4 h-4 text-teal-600 focus:ring-teal-500 border-slate-300"
                                            required
                                        />
                                        <span className="text-sm font-bold text-slate-700 uppercase">Yes</span>
                                    </label>
                                    <label className="flex items-center space-x-2 cursor-pointer">
                                        <input
                                            type="radio"
                                            name="cc_er_is_oecb"
                                            value="No"
                                            checked={form.is_oecb === 'No'}
                                            onChange={(e) => setForm({ ...form, is_oecb: e.target.value })}
                                            className="w-4 h-4 text-teal-600 focus:ring-teal-500 border-slate-300"
                                            required
                                        />
                                        <span className="text-sm font-bold text-slate-700 uppercase">No</span>
                                    </label>
                                </div>
                            </div>

                            {form.is_oecb === 'No' && (
                                <div className="pt-3 border-t border-slate-200 space-y-3">
                                    <div>
                                        <label className="block text-xs font-bold text-slate-500 uppercase tracking-wide mb-2">
                                            Is this for Procedure? <span className="text-rose-500 text-sm">*</span>
                                        </label>
                                        <div className="flex gap-6">
                                            <label className="flex items-center space-x-2 cursor-pointer">
                                                <input
                                                    type="radio"
                                                    name="cc_er_is_for_procedure"
                                                    value="Yes"
                                                    checked={form.is_for_procedure === 'Yes'}
                                                    onChange={(e) => setForm({ ...form, is_for_procedure: e.target.value })}
                                                    className="w-4 h-4 text-teal-600 focus:ring-teal-500 border-slate-300"
                                                    required
                                                />
                                                <span className="text-sm font-bold text-slate-700 uppercase">Yes</span>
                                            </label>
                                            <label className="flex items-center space-x-2 cursor-pointer">
                                                <input
                                                    type="radio"
                                                    name="cc_er_is_for_procedure"
                                                    value="No"
                                                    checked={form.is_for_procedure === 'No'}
                                                    onChange={(e) => setForm({ ...form, is_for_procedure: e.target.value, procedure_type: '' })}
                                                    className="w-4 h-4 text-teal-600 focus:ring-teal-500 border-slate-300"
                                                    required
                                                />
                                                <span className="text-sm font-bold text-slate-700 uppercase">No</span>
                                            </label>
                                        </div>
                                    </div>

                                    {form.is_for_procedure === 'Yes' && (
                                        <div>
                                            <label htmlFor="cc-er-procedure-type" className="block text-xs font-bold text-slate-500 uppercase tracking-wide mb-1.5">
                                                Type of Procedure <span className="text-rose-500">*</span>
                                            </label>
                                            <input
                                                id="cc-er-procedure-type"
                                                type="text"
                                                maxLength={255}
                                                value={form.procedure_type}
                                                onChange={(e) => setForm({ ...form, procedure_type: e.target.value })}
                                                placeholder="e.g. Suturing, I&D, Cast Application..."
                                                className="w-full px-3 py-2 bg-white border border-slate-300 rounded-lg text-sm focus:ring-2 focus:ring-teal-500 focus:border-teal-500"
                                                required
                                            />
                                        </div>
                                    )}
                                </div>
                            )}

                            <div className="pt-3 border-t border-slate-200">
                                <label className="block text-xs font-bold text-slate-500 uppercase tracking-wide mb-2">
                                    Has Oxygen Charges? <span className="text-rose-500 text-sm">*</span>
                                </label>
                                <div className="flex gap-6">
                                    <label className="flex items-center space-x-2 cursor-pointer">
                                        <input
                                            type="radio"
                                            name="cc_er_has_oxygen"
                                            value="Yes"
                                            checked={form.has_oxygen === 'Yes'}
                                            onChange={handleOxygenToggle}
                                            className="w-4 h-4 text-teal-600 focus:ring-teal-500 border-slate-300"
                                            required
                                        />
                                        <span className="text-sm font-bold text-slate-700 uppercase">Yes</span>
                                    </label>
                                    <label className="flex items-center space-x-2 cursor-pointer">
                                        <input
                                            type="radio"
                                            name="cc_er_has_oxygen"
                                            value="No"
                                            checked={form.has_oxygen === 'No'}
                                            onChange={handleOxygenToggle}
                                            className="w-4 h-4 text-teal-600 focus:ring-teal-500 border-slate-300"
                                            required
                                        />
                                        <span className="text-sm font-bold text-slate-700 uppercase">No</span>
                                    </label>
                                </div>

                                {form.has_oxygen === 'Yes' && form.oxygen_remarks && (
                                    <div className="mt-3 text-xs font-medium text-sky-800 bg-sky-50 p-2.5 rounded border border-sky-200 italic line-clamp-2">
                                        "{form.oxygen_remarks}"
                                    </div>
                                )}
                            </div>
                        </div>
                    )}

                    <div className="pt-2 border-t border-slate-100">
                        {patient?.is_routed ? (
                            <div className="space-y-2.5">
                                <div className="w-full bg-emerald-50 border border-emerald-200 text-emerald-800 font-bold py-2.5 px-3 rounded-lg flex items-center justify-center space-x-2 text-sm">
                                    <svg className="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2.5" d="M5 13l4 4L19 7"></path></svg>
                                    <span>Already Routed</span>
                                </div>
                                <div className="grid grid-cols-1 gap-2">
                                    {routedInTargetQueue && (
                                        <button
                                            type="button"
                                            onClick={handleViewInQueue}
                                            className="w-full bg-slate-800 hover:bg-slate-900 text-white font-bold py-2.5 px-3 rounded-lg shadow-sm transition-colors flex items-center justify-center space-x-2 text-xs"
                                        >
                                            <span>View in {targetWard} Queue</span>
                                        </button>
                                    )}
                                    <a
                                        href={`/print-clearance/document?enccode=${encodeURIComponent(patient.enccode)}`}
                                        target="_blank"
                                        rel="noreferrer"
                                        className="w-full bg-teal-600 hover:bg-teal-700 text-white font-bold py-2.5 px-3 rounded-lg shadow-sm transition-colors flex items-center justify-center space-x-2 text-xs"
                                    >
                                        <span>Print F07</span>
                                    </a>
                                </div>
                            </div>
                        ) : (
                            <button
                                type="submit"
                                disabled={!patient || isRouting}
                                className="w-full bg-teal-600 hover:bg-teal-700 disabled:bg-slate-400 text-white font-bold py-3 px-4 rounded-lg shadow-sm transition-colors flex items-center justify-center space-x-2 disabled:cursor-not-allowed"
                            >
                                <span>{isRouting ? 'Routing...' : `Route ${targetWard} Clearance`}</span>
                            </button>
                        )}
                    </div>
                </form>
            </div>

            {/* TARGET WARD CLEARANCE TRACKER */}
            <div className="flex-1 bg-white rounded-xl shadow-sm border border-slate-200 flex flex-col overflow-hidden min-w-0">
                <div className="px-6 py-4 border-b border-slate-200 bg-slate-50 flex flex-col lg:flex-row justify-between items-stretch lg:items-center gap-4 shrink-0">
                    <div>
                        <h3 className="text-lg font-bold text-slate-800">{targetWard} Clearance Tracker</h3>
                        <p className="text-xs text-slate-500 mt-0.5">
                            Live tracking for {targetWard} patients routed by {department} or {targetWard} staff
                        </p>
                    </div>

                    <div className="flex flex-col sm:flex-row items-stretch sm:items-center gap-3">
                        <div className="relative w-full sm:w-64">
                            <svg className="w-4 h-4 absolute left-3 top-2.5 text-slate-400 pointer-events-none" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                            <input
                                type="text"
                                value={queueSearch}
                                onChange={(e) => setQueueSearch(e.target.value)}
                                aria-label={`Search ${targetWard} clearance queue`}
                                placeholder="Search queue (name or #)..."
                                className="w-full pl-9 pr-8 py-1.5 rounded-lg border-slate-300 shadow-sm focus:ring-2 focus:ring-teal-500 focus:border-teal-500 text-sm transition-all"
                            />
                            {queueSearch && (
                                <button
                                    type="button"
                                    onClick={() => setQueueSearch('')}
                                    aria-label={`Clear ${targetWard} queue search`}
                                    className="absolute right-2.5 top-2 text-slate-400 hover:text-slate-600 text-xs font-bold"
                                >
                                    ✕
                                </button>
                            )}
                        </div>

                        <div className="flex p-1 bg-slate-200/60 rounded-lg shadow-inner shrink-0 gap-1">
                            <button
                                type="button"
                                onClick={() => setActiveTab('active')}
                                className={`px-4 py-1.5 text-sm font-bold rounded-md transition-all ${activeTab === 'active' ? 'bg-white text-teal-700 shadow-sm' : 'text-slate-500 hover:text-slate-700'}`}
                            >
                                Active
                                {activeQueue.length > 0 && <span className="ml-1.5 bg-rose-500 text-white text-[11px] px-1.5 py-0.5 rounded-full">{activeQueue.length}</span>}
                            </button>
                            <button
                                type="button"
                                onClick={() => setActiveTab('completed')}
                                className={`px-4 py-1.5 text-sm font-bold rounded-md transition-all ${activeTab === 'completed' ? 'bg-white text-teal-700 shadow-sm' : 'text-slate-500 hover:text-slate-700'}`}
                            >
                                Cleared ({clearedQueue.length})
                            </button>
                        </div>
                    </div>
                </div>

                <div className="overflow-y-auto flex-1 p-6 space-y-4 bg-slate-50/50">
                    {filteredDisplayQueue.length === 0 ? (
                        <div className="text-center py-12 text-sm font-medium text-slate-500">
                            {trimmedQueueSearch
                                ? `No ${activeTab} ${targetWard} clearances matching "${queueSearch}".`
                                : `No ${activeTab} ${targetWard} clearances right now.`}
                        </div>
                    ) : (
                        filteredDisplayQueue.map((tx, idx) => {
                            const requiredDepts = getRequiredDepartments(tx.room_ward, Boolean(tx.requires_or), Boolean(tx.requires_nicu));
                            const gridColsClass = requiredDepts.length >= 6 ? 'md:grid-cols-3 lg:grid-cols-6' : 'md:grid-cols-5';
                            const activeRemarks = requiredDepts
                                .filter((dept) => !isDepartmentCleared(tx.cleared_departments, dept))
                                .map((dept) => {
                                    const found = findDepartmentRemark(tx.pending_remarks, dept);
                                    return found ? { dept, ...found } : null;
                                })
                                .filter(Boolean);

                            return (
                                <div
                                    key={tx.enccode || idx}
                                    ref={(el) => { if (tx.enccode) cardRefs.current[tx.enccode] = el; }}
                                    className={`bg-white border rounded-xl p-4 shadow-sm transition-all duration-300 ${highlightedEnccode === tx.enccode ? 'ring-2 ring-teal-500 border-teal-500 bg-teal-50/30' : 'border-slate-200'}`}
                                >
                                    <div className="flex flex-wrap justify-between items-start gap-3 mb-4 border-b border-slate-100 pb-3">
                                        <div>
                                            <h4 className="font-bold text-slate-800 text-lg flex flex-wrap items-center gap-2">
                                                <span>{tx.patient_name}</span>
                                                {tx.is_oecb && (
                                                    <span className="bg-amber-100 text-amber-800 text-[11px] font-bold px-2 py-0.5 rounded border border-amber-300">OECB</span>
                                                )}
                                                {!tx.is_oecb && tx.is_for_procedure && (
                                                    <span className="bg-indigo-100 text-indigo-800 text-[11px] font-bold px-2 py-0.5 rounded border border-indigo-300">Procedure</span>
                                                )}
                                                <span className="text-xs text-slate-400 font-mono border border-slate-200 px-2 py-0.5 rounded bg-slate-50">{tx.hospital_number}</span>
                                            </h4>
                                            <p className="text-xs font-bold text-slate-500 uppercase tracking-wide mt-1">
                                                Disposition: {tx.disposition || '—'}
                                                {tx.encoded_by && <span className="ml-3 text-slate-400">· Routed by: {tx.encoded_by}</span>}
                                            </p>
                                            {!tx.is_oecb && tx.is_for_procedure && tx.procedure_type && (
                                                <p className="text-xs text-indigo-900 mt-1">
                                                    <span className="font-bold text-indigo-700 uppercase tracking-wide">Procedure:</span>{' '}
                                                    <span className="font-semibold">{tx.procedure_type}</span>
                                                </p>
                                            )}
                                        </div>

                                        <div>
                                            {tx.overall_status === 'Cleared' || tx.overall_status === 'Archived' ? (
                                                <div className="flex items-center gap-2">
                                                    <span className="inline-flex items-center px-3 py-1.5 rounded-md text-xs font-bold bg-emerald-100 text-emerald-800 border border-emerald-200">
                                                        Fully Cleared
                                                    </span>
                                                    <a
                                                        href={`/print-clearance/document?enccode=${encodeURIComponent(tx.enccode)}`}
                                                        target="_blank"
                                                        rel="noreferrer"
                                                        className="inline-flex items-center px-3 py-1.5 rounded-md text-xs font-bold bg-teal-600 text-white hover:bg-teal-700 transition-colors shadow-sm"
                                                    >
                                                        Print F07
                                                    </a>
                                                </div>
                                            ) : (
                                                <span className="inline-flex items-center px-3 py-1.5 rounded-md text-xs font-bold bg-amber-100 text-amber-800 border border-amber-200">
                                                    Routing in Progress
                                                </span>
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
                                                    className={`border rounded-lg p-2.5 text-center ${isApproved ? 'bg-emerald-50 border-emerald-300' : (deptRemark ? 'bg-amber-50 border-amber-300' : 'bg-slate-50 border-slate-200')}`}
                                                >
                                                    <div className={`text-[11px] font-black uppercase mb-1 truncate ${isApproved ? 'text-emerald-700' : (deptRemark ? 'text-amber-900' : 'text-slate-500')}`}>
                                                        {dept}
                                                    </div>
                                                    {isApproved ? (
                                                        <span className="text-emerald-600 text-xs font-bold">Cleared</span>
                                                    ) : (
                                                        <span className="text-amber-600 text-xs font-bold">Pending</span>
                                                    )}
                                                </div>
                                            );
                                        })}
                                    </div>

                                    {activeRemarks.length > 0 && (
                                        <div className="mt-3 rounded-lg border border-amber-200 bg-amber-50/70 px-3 py-2 text-xs text-amber-950 space-y-1">
                                            <div className="text-[11px] font-bold uppercase tracking-wider text-amber-900">Pending Cost Center Remarks</div>
                                            {activeRemarks.map((rem) => (
                                                <div key={rem.dept}>
                                                    <span className="font-bold">{rem.dept}:</span> {rem.remarks}
                                                </div>
                                            ))}
                                        </div>
                                    )}
                                </div>
                            );
                        })
                    )}
                </div>
            </div>

            {isErTarget && (
                <Modal
                    show={showOxygenModal}
                    onClose={() => setShowOxygenModal(false)}
                    maxWidth="md"
                    zIndexClass="z-[400]"
                >
                    <div className="px-6 py-4 border-b border-slate-200 bg-slate-50 flex items-center justify-between">
                        <h3 className="text-lg font-bold text-slate-800">Oxygen Remarks</h3>
                        <button
                            type="button"
                            aria-label="Close modal"
                            onClick={() => setShowOxygenModal(false)}
                            className="text-slate-400 hover:text-slate-600 p-1 rounded-lg transition-colors"
                        >
                            <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M6 18L18 6M6 6l12 12"></path></svg>
                        </button>
                    </div>
                    <div className="p-6">
                        <label className="block text-xs font-bold text-slate-500 uppercase tracking-wide mb-2">
                            Provide notes for Cardio Pulmo
                        </label>
                        <textarea
                            rows="4"
                            value={form.oxygen_remarks}
                            onChange={(e) => setForm({ ...form, oxygen_remarks: e.target.value })}
                            placeholder="e.g., Used 1 tank for 4 hours..."
                            className="w-full px-3 py-2 bg-slate-50 border border-slate-300 rounded-lg text-sm focus:ring-2 focus:ring-teal-500 resize-none"
                            autoFocus
                        />
                        <div className="mt-4 flex justify-end gap-3">
                            <button
                                type="button"
                                onClick={() => { setForm({ ...form, has_oxygen: 'No', oxygen_remarks: '' }); setShowOxygenModal(false); }}
                                className="px-4 py-2 text-sm font-bold text-slate-600 hover:bg-slate-100 rounded-lg transition-colors"
                            >
                                Cancel
                            </button>
                            <button
                                type="button"
                                onClick={() => setShowOxygenModal(false)}
                                className="px-4 py-2 text-sm font-bold bg-teal-600 text-white hover:bg-teal-700 rounded-lg shadow-sm transition-colors"
                            >
                                Save Notes
                            </button>
                        </div>
                    </div>
                </Modal>
            )}
        </div>
    );
}
