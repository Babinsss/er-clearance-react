import { useState, useEffect, useMemo, useCallback } from 'react';
import { Head, router } from '@inertiajs/react';
import axios from 'axios';
import PortalLayout from '@/Layouts/PortalLayout';
import BillingReportsPanel from '@/Components/BillingReportsPanel';
import HeadBillingMayGoHomePanel from '@/Components/HeadBillingMayGoHomePanel';
import QmoOverviewPanel from '@/Components/Qmo/QmoOverviewPanel';
import QmoScorecardsPanel from '@/Components/Qmo/QmoScorecardsPanel';
import QmoAuditFeedPanel from '@/Components/Qmo/QmoAuditFeedPanel';
import QmoArchivesPanel from '@/Components/Qmo/QmoArchivesPanel';
import QmoVariancesPanel from '@/Components/Qmo/QmoVariancesPanel';
import QmoVarianceModal from '@/Components/Qmo/QmoVarianceModal';

export default function QualityManagement({
    overview: initialOverview,
    routedPatients = [],
    wards = [],
    costCentersList = [],
    varianceOptions = { categories: [], severities: [], statuses: [] },
}) {
    const [activeTab, setActiveTab] = useState('overview');
    const [overview, setOverview] = useState(initialOverview);
    const [filters, setFilters] = useState(
        initialOverview?.filters || { days: 30, sla_target: 30, e2e_sla: 60, ward: 'all' }
    );
    const [loadingAnalytics, setLoadingAnalytics] = useState(false);

    // Live queue filters
    const [routingSearch, setRoutingSearch] = useState('');
    const [routingWard, setRoutingWard] = useState('all');
    const [liveSyncTick, setLiveSyncTick] = useState(0);

    // CAPA Variance modal state
    const [varianceModalOpen, setVarianceModalOpen] = useState(false);
    const [varianceInitialData, setVarianceInitialData] = useState(null);
    const [varianceRefreshTick, setVarianceRefreshTick] = useState(0);
    const [openVarianceCount, setOpenVarianceCount] = useState(
        (initialOverview?.kpis?.variances?.open ?? 0) + (initialOverview?.kpis?.variances?.under_review ?? 0)
    );
    const [toast, setToast] = useState(null);

    useEffect(() => {
        setOverview(initialOverview);
    }, [initialOverview]);

    // Real-time clearance updates listener
    useEffect(() => {
        if (!window.Echo) return undefined;
        const channel = window.Echo.channel('clearance-updates');
        const handler = () => {
            setLiveSyncTick((t) => t + 1);
            router.reload({ only: ['routedPatients'], preserveScroll: true, preserveState: true });
        };
        channel.listen('.ClearanceUpdated', handler);
        return () => {
            channel.stopListening('.ClearanceUpdated', handler);
        };
    }, []);

    const fetchAnalytics = useCallback(async (nextFilters) => {
        setLoadingAnalytics(true);
        try {
            const params = new URLSearchParams({
                days: String(nextFilters.days),
                sla_target: String(nextFilters.sla_target),
                e2e_sla: String(nextFilters.e2e_sla),
                ward: nextFilters.ward,
            });
            const res = await axios.get(`/qmo/analytics?${params.toString()}`);
            setOverview(res.data);
            const v = res.data?.kpis?.variances;
            if (v) {
                setOpenVarianceCount((v.open ?? 0) + (v.under_review ?? 0));
            }
        } finally {
            setLoadingAnalytics(false);
        }
    }, []);

    const handleFilterChange = (patch) => {
        const next = { ...filters, ...patch };
        setFilters(next);
        fetchAnalytics(next);
    };

    const handleOpenVarianceModal = (prefill = null) => {
        setVarianceInitialData(prefill);
        setVarianceModalOpen(true);
    };

    const handleVarianceSaved = (saved, isEditing) => {
        setVarianceRefreshTick((t) => t + 1);
        fetchAnalytics(filters);
        setToast(
            isEditing
                ? `Updated variance ${saved.reference_code}.`
                : `Logged CAPA variance ${saved.reference_code}.`
        );
        setTimeout(() => setToast(null), 4000);
    };

    const filteredRouted = useMemo(() => {
        const term = routingSearch.trim().toLowerCase();
        return routedPatients.filter((p) => {
            if (routingWard !== 'all' && (p.room_ward || '').toLowerCase() !== routingWard.toLowerCase()) {
                return false;
            }
            if (!term) return true;
            return (p.patient_name || '').toLowerCase().includes(term)
                || (p.hospital_number || '').toLowerCase().includes(term)
                || (p.enccode || '').toLowerCase().includes(term)
                || (p.room_ward || '').toLowerCase().includes(term);
        });
    }, [routedPatients, routingSearch, routingWard]);

    const navItems = [
        { key: 'overview', label: 'QMO Overview', badge: null },
        { key: 'scorecards', label: 'Scorecards', badge: null },
        { key: 'audit', label: 'Audit Trail', badge: null },
        {
            key: 'variances',
            label: 'CAPA / Variances',
            badge: openVarianceCount > 0 ? openVarianceCount : null,
            badgeClass: 'bg-rose-600 text-white',
        },
        { key: 'archives', label: 'Archives & Sampling', badge: null },
        {
            key: 'routing',
            label: 'Live Queue (Read-Only)',
            badge: routedPatients.length > 0 ? routedPatients.length : null,
            badgeClass: 'bg-amber-600 text-white',
        },
        { key: 'reports', label: 'Routed Reports', badge: null },
        { key: 'may_go_home', label: 'May Go Home', badge: null },
    ];

    const allDepartments = useMemo(
        () => Array.from(new Set([...costCentersList, ...wards, 'Billing & Claims', 'Ward Nursing'])),
        [costCentersList, wards]
    );

    return (
        <PortalLayout>
            <Head title="Quality Management Office Portal" />

            <div className="flex flex-col lg:flex-row gap-5 w-full max-w-[1600px] mx-auto p-4 sm:p-5 bg-slate-100 min-h-[calc(100vh-64px)] font-sans">
                {/* LEFT SIDEBAR */}
                <aside className="bg-white rounded-xl shadow-sm border border-slate-200 p-4 flex flex-col shrink-0 w-full lg:w-60 xl:w-[256px] lg:self-start lg:sticky lg:top-5">
                    <div className="mb-4 px-1 pt-1 border-b border-slate-100 pb-3.5">
                        <h2 className="text-base font-extrabold text-slate-900 leading-snug tracking-tight">
                            Quality Management Office
                        </h2>
                        <p className="text-xs text-slate-500 font-medium mt-1">
                            Turnaround, audit &amp; CAPA oversight
                        </p>
                    </div>

                    <nav className="flex-1 space-y-1.5" aria-label="QMO portal sections">
                        {navItems.map((item) => {
                            const active = activeTab === item.key;
                            return (
                                <button
                                    key={item.key}
                                    type="button"
                                    onClick={() => setActiveTab(item.key)}
                                    className={`w-full flex items-center justify-between px-3.5 py-2.5 rounded-xl text-xs font-bold transition-colors border ${
                                        active
                                            ? 'bg-teal-50 text-teal-900 border-teal-200 shadow-sm'
                                            : 'text-slate-600 hover:bg-slate-50 border-transparent'
                                    }`}
                                >
                                    <span className="truncate">{item.label}</span>
                                    {item.badge !== null && (
                                        <span className={`text-[11px] px-2 py-0.5 rounded-full font-mono tabular-nums font-bold ${item.badgeClass}`}>
                                            {item.badge}
                                        </span>
                                    )}
                                </button>
                            );
                        })}
                    </nav>

                    <div className="mt-5 pt-4 border-t border-slate-100">
                        <button
                            type="button"
                            onClick={() => handleOpenVarianceModal()}
                            className="w-full py-2.5 px-3 rounded-xl bg-slate-900 hover:bg-slate-800 text-white text-xs font-bold uppercase tracking-wider transition-colors"
                        >
                            + Log CAPA Variance
                        </button>
                    </div>
                </aside>

                {/* MAIN WORKSPACE */}
                <main className="flex-1 min-w-0 space-y-5">
                    {toast && (
                        <div className="rounded-xl bg-emerald-50 border border-emerald-200 px-4 py-3 text-xs font-bold text-emerald-900">
                            {toast}
                        </div>
                    )}

                    {activeTab === 'overview' && (
                        <QmoOverviewPanel
                            overview={overview}
                            wards={wards}
                            filters={filters}
                            loading={loadingAnalytics}
                            onFilterChange={handleFilterChange}
                            onFlagVariance={handleOpenVarianceModal}
                            onNavigateTab={setActiveTab}
                        />
                    )}

                    {activeTab === 'scorecards' && (
                        <QmoScorecardsPanel overview={overview} filters={filters} />
                    )}

                    {activeTab === 'audit' && (
                        <QmoAuditFeedPanel onFlagVariance={handleOpenVarianceModal} />
                    )}

                    {activeTab === 'variances' && (
                        <QmoVariancesPanel
                            options={varianceOptions}
                            refreshTick={varianceRefreshTick}
                            onCreateNew={() => handleOpenVarianceModal()}
                            onEditVariance={(v) => handleOpenVarianceModal(v)}
                            onSummaryChange={(s) => setOpenVarianceCount((s.open ?? 0) + (s.under_review ?? 0))}
                        />
                    )}

                    {activeTab === 'archives' && (
                        <QmoArchivesPanel
                            wards={wards}
                            onFlagVariance={handleOpenVarianceModal}
                        />
                    )}

                    {activeTab === 'routing' && (
                        <div className="space-y-4">
                            <div className="bg-white rounded-xl border border-slate-200 shadow-sm p-5 flex flex-wrap items-center justify-between gap-3">
                                <div>
                                    <h1 className="text-lg font-extrabold text-slate-900 tracking-tight">
                                        Live Routing Monitor (Read-Only)
                                    </h1>
                                    <p className="text-xs text-slate-500 mt-0.5">
                                        Real-time station sign-off visibility across active discharges
                                    </p>
                                </div>
                                <div className="flex flex-wrap gap-2">
                                    <input
                                        type="text"
                                        value={routingSearch}
                                        onChange={(e) => setRoutingSearch(e.target.value)}
                                        placeholder="Search patient, Hosp #, enccode..."
                                        className="rounded-lg border-slate-300 bg-slate-50 text-xs focus:border-teal-500 focus:ring-teal-500"
                                    />
                                    <select
                                        value={routingWard}
                                        onChange={(e) => setRoutingWard(e.target.value)}
                                        className="rounded-lg border-slate-300 bg-slate-50 text-xs font-bold focus:border-teal-500 focus:ring-teal-500"
                                    >
                                        <option value="all">All Wards</option>
                                        {wards.map((w) => (
                                            <option key={w} value={w}>{w}</option>
                                        ))}
                                    </select>
                                </div>
                            </div>

                            {filteredRouted.length === 0 ? (
                                <div className="bg-white rounded-xl border border-slate-200 p-8 text-center text-xs text-slate-400 italic">
                                    No active patients in routing queue matching these filters.
                                </div>
                            ) : (
                                <div className="space-y-3">
                                    {filteredRouted.map((p) => (
                                        <div key={p.enccode} className="bg-white rounded-xl border border-slate-200 shadow-sm p-4 space-y-3">
                                            <div className="flex flex-wrap items-start justify-between gap-2">
                                                <div>
                                                    <div className="flex items-center gap-2 flex-wrap">
                                                        <span className="text-sm font-extrabold text-slate-900">{p.patient_name}</span>
                                                        <span className="text-xs font-mono text-slate-500">#{p.hospital_number}</span>
                                                        <span className="text-[11px] font-mono px-2 py-0.5 rounded-full bg-amber-50 text-amber-800 border border-amber-200 font-bold">
                                                            Elapsed: {p.elapsed_formatted}
                                                        </span>
                                                        <span className="text-[11px] font-mono px-2 py-0.5 rounded-full bg-slate-100 text-slate-700 border border-slate-200 font-bold">
                                                            {p.cleared_stations}/{p.total_stations} cleared
                                                        </span>
                                                    </div>
                                                    <div className="text-xs text-slate-600 mt-0.5">
                                                        {p.room_ward} &middot; Disposition: {p.disposition || 'Unspecified'} &middot;{' '}
                                                        <span className="font-mono text-[11px]">{p.enccode}</span>
                                                    </div>
                                                </div>

                                                <button
                                                    type="button"
                                                    onClick={() => handleOpenVarianceModal({
                                                        enccode: p.enccode,
                                                        hospital_number: p.hospital_number,
                                                        patient_name: p.patient_name,
                                                        room_ward: p.room_ward,
                                                        department: (p.stations || []).find((s) => s.status !== 'Cleared')?.department || p.room_ward,
                                                        category: 'SLA Breach',
                                                        severity: p.elapsed_minutes >= 120 ? 'High' : 'Medium',
                                                        summary: `Active queue review for ${p.patient_name} (${p.elapsed_formatted})`,
                                                    })}
                                                    className="px-3 py-1.5 rounded-lg border border-slate-300 bg-white text-[11px] font-bold text-slate-700 hover:bg-slate-50"
                                                >
                                                    Flag CAPA
                                                </button>
                                            </div>

                                            <div className="flex flex-wrap gap-2">
                                                {(p.stations || []).map((st) => {
                                                    const isCleared = st.status === 'Cleared';
                                                    return (
                                                        <div
                                                            key={st.department}
                                                            className={`px-2.5 py-1.5 rounded-lg border text-[11px] ${
                                                                isCleared
                                                                    ? 'bg-emerald-50 border-emerald-200 text-emerald-900'
                                                                    : 'bg-amber-50 border-amber-200 text-amber-900'
                                                            }`}
                                                        >
                                                            <div className="font-bold">
                                                                {st.department} &middot;{' '}
                                                                <span className="font-mono">
                                                                    {isCleared ? st.duration_formatted : st.waiting_formatted}
                                                                </span>
                                                            </div>
                                                            {st.pending_remark?.remarks && (
                                                                <div className="text-[11px] text-amber-800 italic mt-0.5">
                                                                    {st.pending_remark.remarks}
                                                                </div>
                                                            )}
                                                        </div>
                                                    );
                                                })}
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            )}
                        </div>
                    )}

                    {activeTab === 'reports' && (
                        <BillingReportsPanel liveSyncTick={liveSyncTick} />
                    )}

                    {activeTab === 'may_go_home' && (
                        <HeadBillingMayGoHomePanel />
                    )}
                </main>
            </div>

            <QmoVarianceModal
                show={varianceModalOpen}
                initialData={varianceInitialData}
                options={varianceOptions}
                departments={allDepartments}
                onClose={() => setVarianceModalOpen(false)}
                onSaved={handleVarianceSaved}
            />
        </PortalLayout>
    );
}
