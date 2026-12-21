import { useState, useEffect, useMemo, useCallback, useRef } from 'react';
import { Head, router, usePage } from '@inertiajs/react';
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

const VALID_QMO_TABS = ['overview', 'scorecards', 'audit', 'variances', 'archives', 'routing', 'reports', 'may_go_home'];

export default function QualityManagement({
    overview: initialOverview,
    routedPatients = [],
    wards = [],
    costCentersList = [],
    varianceOptions = { categories: [], severities: [], statuses: [] },
}) {
    const { ictDemo } = usePage().props;
    const isDemoActive = Boolean(ictDemo?.active);
    const demoRenderKey = isDemoActive ? `demo-${ictDemo?.version ?? 0}` : 'live';

    const [activeTab, setActiveTab] = useState(() => {
        if (typeof window === 'undefined') return 'overview';
        const requested = new URLSearchParams(window.location.search).get('tab');
        return VALID_QMO_TABS.includes(requested) ? requested : 'overview';
    });
    const [overview, setOverview] = useState(initialOverview);
    const [filters, setFilters] = useState(
        initialOverview?.filters || { days: 30, sla_target: 30, e2e_sla: 60, ward: 'all' }
    );
    const [loadingAnalytics, setLoadingAnalytics] = useState(false);
    const [analyticsError, setAnalyticsError] = useState('');

    // Live queue filters
    const [routingSearch, setRoutingSearch] = useState('');
    const [routingWard, setRoutingWard] = useState('all');
    const [liveSyncTick, setLiveSyncTick] = useState(0);
    const [liveSyncPulse, setLiveSyncPulse] = useState(false);
    const reloadTimerRef = useRef(null);
    const pulseTimerRef = useRef(null);

    // CAPA Variance modal state
    const [varianceModalOpen, setVarianceModalOpen] = useState(false);
    const [varianceInitialData, setVarianceInitialData] = useState(null);
    const [varianceRefreshTick, setVarianceRefreshTick] = useState(0);
    const [openVarianceCount, setOpenVarianceCount] = useState(
        (initialOverview?.kpis?.variances?.open ?? 0) + (initialOverview?.kpis?.variances?.under_review ?? 0)
    );
    const [toast, setToast] = useState(null);
    const toastTimerRef = useRef(null);

    useEffect(() => {
        setOverview(initialOverview);
        const v = initialOverview?.kpis?.variances;
        if (v) {
            setOpenVarianceCount((v.open ?? 0) + (v.under_review ?? 0));
        }
    }, [initialOverview]);

    // Real-time clearance updates listener (debounced to prevent burst reloads)
    useEffect(() => {
        if (!window.Echo) return undefined;
        const channel = window.Echo.channel('clearance-updates');
        const handler = () => {
            setLiveSyncTick((t) => t + 1);
            setLiveSyncPulse(true);
            clearTimeout(pulseTimerRef.current);
            pulseTimerRef.current = setTimeout(() => setLiveSyncPulse(false), 1600);

            clearTimeout(reloadTimerRef.current);
            reloadTimerRef.current = setTimeout(() => {
                router.reload({ only: ['routedPatients'], preserveScroll: true, preserveState: true });
            }, 600);
        };
        channel.listen('.ClearanceUpdated', handler);
        return () => {
            clearTimeout(reloadTimerRef.current);
            clearTimeout(pulseTimerRef.current);
            channel.stopListening('.ClearanceUpdated', handler);
        };
    }, []);

    useEffect(() => {
        return () => clearTimeout(toastTimerRef.current);
    }, []);

    const fetchAnalytics = useCallback(async (nextFilters) => {
        setLoadingAnalytics(true);
        setAnalyticsError('');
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
        } catch {
            setAnalyticsError('Unable to refresh QMO analytics right now. Your previous view is still shown.');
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
        clearTimeout(toastTimerRef.current);
        toastTimerRef.current = setTimeout(() => setToast(null), 4500);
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

    const navGroups = [
        {
            heading: 'Quality Oversight',
            items: [
                { key: 'overview', label: 'QMO Overview', badge: null },
                { key: 'scorecards', label: 'Scorecards', badge: null },
                { key: 'audit', label: 'Audit Trail', badge: null },
                {
                    key: 'variances',
                    label: 'CAPA / Variances',
                    badge: openVarianceCount > 0 ? openVarianceCount : null,
                    badgeClass: 'bg-rose-600 text-white',
                },
            ],
        },
        {
            heading: 'Monitoring & Reports',
            items: [
                { key: 'archives', label: 'Archives & Sampling', badge: null },
                {
                    key: 'routing',
                    label: 'Live Queue (Read-Only)',
                    badge: routedPatients.length > 0 ? routedPatients.length : null,
                    badgeClass: 'bg-amber-600 text-white',
                },
                { key: 'reports', label: 'Routed Reports', badge: null },
                { key: 'may_go_home', label: 'May Go Home', badge: null },
            ],
        },
    ];

    const allNavItems = navGroups.flatMap((g) => g.items);

    const allDepartments = useMemo(
        () => Array.from(new Set([...costCentersList, ...wards, 'Billing & Claims', 'Ward Nursing'])),
        [costCentersList, wards]
    );

    const showAnalyticsHeader = activeTab === 'overview' || activeTab === 'scorecards';
    const scorecardCsvHref = `/qmo/scorecards/csv?days=${filters.days}&sla_target=${filters.sla_target}&e2e_sla=${filters.e2e_sla}&ward=${encodeURIComponent(filters.ward)}`;

    return (
        <PortalLayout>
            <Head title="Quality Management Office Portal" />

            <div className="w-full flex-1 bg-slate-100 font-sans">
                <div className="flex flex-col lg:flex-row gap-6 w-full max-w-[1600px] mx-auto p-4 sm:p-6">
                    {/* MOBILE / TABLET HORIZONTAL NAV STRIP */}
                    <div className="lg:hidden bg-white rounded-xl border border-slate-200 shadow-sm p-3 space-y-2.5">
                        <div className="flex items-center justify-between gap-3">
                            <div className="min-w-0">
                                <div className="text-sm font-bold text-slate-900 truncate">
                                    Quality Management Office
                                </div>
                                <div className="text-xs text-slate-600 truncate">
                                    Turnaround, audit &amp; CAPA oversight
                                </div>
                            </div>
                            <button
                                type="button"
                                onClick={() => handleOpenVarianceModal()}
                                className="shrink-0 px-3 py-2 rounded-lg bg-teal-600 hover:bg-teal-700 text-white text-xs font-bold uppercase tracking-wider transition-colors duration-150 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600 focus-visible:ring-offset-2"
                            >
                                + Log CAPA
                            </button>
                        </div>

                        <nav className="flex items-center gap-1.5 overflow-x-auto pb-1" aria-label="QMO portal sections">
                            {allNavItems.map((item) => {
                                const active = activeTab === item.key;
                                return (
                                    <button
                                        key={item.key}
                                        type="button"
                                        onClick={() => setActiveTab(item.key)}
                                        aria-current={active ? 'page' : undefined}
                                        className={`shrink-0 inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-bold border transition-colors duration-150 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600 ${
                                            active
                                                ? 'bg-teal-50 text-teal-900 border-teal-200'
                                                : 'bg-slate-50 text-slate-700 border-slate-200 hover:bg-slate-100'
                                        }`}
                                    >
                                        <span>{item.label}</span>
                                        {item.badge !== null && (
                                            <span className={`text-[11px] px-1.5 py-0.5 rounded-full font-mono tabular-nums font-bold ${item.badgeClass}`}>
                                                {item.badge}
                                            </span>
                                        )}
                                    </button>
                                );
                            })}
                        </nav>
                    </div>

                    {/* DESKTOP LEFT SIDEBAR */}
                    <aside className="hidden lg:flex bg-white rounded-xl shadow-sm border border-slate-200 p-4 flex-col shrink-0 lg:w-64 lg:self-start lg:sticky lg:top-6">
                        <div className="mb-4 px-1 pt-1 border-b border-slate-100 pb-3.5">
                            <div className="text-base font-bold text-slate-900 leading-snug tracking-tight">
                                Quality Management Office
                            </div>
                            <p className="text-xs text-slate-600 font-medium mt-1">
                                Turnaround, audit &amp; CAPA oversight
                            </p>
                        </div>

                        <nav className="flex-1 space-y-4" aria-label="QMO portal sections">
                            {navGroups.map((group) => (
                                <div key={group.heading} className="space-y-1">
                                    <div className="px-3 text-[11px] font-bold uppercase tracking-wider text-slate-500">
                                        {group.heading}
                                    </div>
                                    <div className="space-y-1">
                                        {group.items.map((item) => {
                                            const active = activeTab === item.key;
                                            return (
                                                <button
                                                    key={item.key}
                                                    type="button"
                                                    onClick={() => setActiveTab(item.key)}
                                                    aria-current={active ? 'page' : undefined}
                                                    className={`w-full flex items-center justify-between px-3 py-2 rounded-lg text-xs font-bold transition-colors duration-150 border focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600 ${
                                                        active
                                                            ? 'bg-teal-50 text-teal-900 border-teal-200'
                                                            : 'text-slate-700 hover:bg-slate-50 border-transparent'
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
                                    </div>
                                </div>
                            ))}
                        </nav>

                        <div className="mt-5 pt-4 border-t border-slate-100">
                            <button
                                type="button"
                                onClick={() => handleOpenVarianceModal()}
                                className="w-full py-2.5 px-4 rounded-lg bg-teal-600 hover:bg-teal-700 text-white text-xs font-bold uppercase tracking-wider transition-colors duration-150 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600 focus-visible:ring-offset-2"
                            >
                                + Log CAPA Variance
                            </button>
                        </div>
                    </aside>

                    {/* WORKSPACE CONTENT (PortalLayout provides the page <main> landmark) */}
                    <div className="flex-1 min-w-0 space-y-6">
                        {showAnalyticsHeader && (
                            <section className="bg-white rounded-xl border border-slate-200 shadow-sm p-5 space-y-4">
                                <div className="flex flex-wrap items-start justify-between gap-4">
                                    <div className="min-w-0">
                                        <div className="flex items-center gap-2.5 flex-wrap">
                                            <h1 className="text-xl font-bold text-slate-900 tracking-tight">
                                                {activeTab === 'overview'
                                                    ? 'Quality Management Overview'
                                                    : 'Department & Ward Scorecards'}
                                            </h1>
                                            <span
                                                role="status"
                                                aria-live="polite"
                                                className={`inline-flex items-center px-2.5 py-0.5 rounded-full border text-[11px] font-bold transition-opacity duration-150 ${
                                                    loadingAnalytics
                                                        ? 'opacity-100 bg-teal-50 border-teal-200 text-teal-800'
                                                        : 'opacity-0 pointer-events-none border-transparent'
                                                }`}
                                            >
                                                {loadingAnalytics ? 'Updating analytics...' : ''}
                                            </span>
                                        </div>
                                        <p className="text-xs text-slate-600 mt-1">
                                            {activeTab === 'overview'
                                                ? 'Active stalled clearances, SLA compliance, discharge stage timing, and delay root causes'
                                                : `${filters.days}-day performance against ${filters.sla_target}m station SLA target, with period-over-period delta`}
                                        </p>
                                    </div>

                                    {activeTab === 'scorecards' && (
                                        <a
                                            href={scorecardCsvHref}
                                            className="inline-flex items-center gap-2 px-4 py-2 rounded-lg bg-teal-600 hover:bg-teal-700 text-white text-xs font-bold uppercase tracking-wider transition-colors duration-150 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600 focus-visible:ring-offset-2"
                                        >
                                            Export Scorecards CSV
                                        </a>
                                    )}
                                </div>

                                {analyticsError && (
                                    <div
                                        role="alert"
                                        className="rounded-lg bg-rose-50 border border-rose-200 px-3.5 py-2.5 flex flex-wrap items-center justify-between gap-2 text-xs font-semibold text-rose-900"
                                    >
                                        <span>{analyticsError}</span>
                                        <button
                                            type="button"
                                            onClick={() => fetchAnalytics(filters)}
                                            className="px-2.5 py-1 rounded-md border border-rose-300 bg-white text-[11px] font-bold text-rose-800 hover:bg-rose-100 transition-colors"
                                        >
                                            Retry
                                        </button>
                                    </div>
                                )}

                                <div className="grid grid-cols-2 md:grid-cols-4 gap-3 pt-3 border-t border-slate-100">
                                    <div>
                                        <label htmlFor="qmo-filter-window" className="block text-[11px] font-bold uppercase tracking-wider text-slate-600 mb-1">
                                            Window
                                        </label>
                                        <select
                                            id="qmo-filter-window"
                                            value={filters.days}
                                            onChange={(e) => handleFilterChange({ days: Number(e.target.value) })}
                                            className="w-full rounded-lg border-slate-300 bg-slate-50 focus:bg-white py-1.5 pl-3 pr-8 text-sm font-semibold text-slate-900 focus:border-teal-600 focus:ring-teal-600"
                                        >
                                            <option value={7}>Last 7 Days</option>
                                            <option value={14}>Last 14 Days</option>
                                            <option value={30}>Last 30 Days</option>
                                            <option value={90}>Last 90 Days</option>
                                        </select>
                                    </div>

                                    <div>
                                        <label htmlFor="qmo-filter-station-sla" className="block text-[11px] font-bold uppercase tracking-wider text-slate-600 mb-1">
                                            Station SLA
                                        </label>
                                        <select
                                            id="qmo-filter-station-sla"
                                            value={filters.sla_target}
                                            onChange={(e) => handleFilterChange({ sla_target: Number(e.target.value) })}
                                            className="w-full rounded-lg border-slate-300 bg-slate-50 focus:bg-white py-1.5 pl-3 pr-8 text-sm font-semibold text-slate-900 focus:border-teal-600 focus:ring-teal-600"
                                        >
                                            <option value={15}>15 mins</option>
                                            <option value={30}>30 mins</option>
                                            <option value={45}>45 mins</option>
                                            <option value={60}>60 mins</option>
                                        </select>
                                    </div>

                                    <div>
                                        <label htmlFor="qmo-filter-e2e-sla" className="block text-[11px] font-bold uppercase tracking-wider text-slate-600 mb-1">
                                            End-to-End SLA
                                        </label>
                                        <select
                                            id="qmo-filter-e2e-sla"
                                            value={filters.e2e_sla}
                                            onChange={(e) => handleFilterChange({ e2e_sla: Number(e.target.value) })}
                                            className="w-full rounded-lg border-slate-300 bg-slate-50 focus:bg-white py-1.5 pl-3 pr-8 text-sm font-semibold text-slate-900 focus:border-teal-600 focus:ring-teal-600"
                                        >
                                            <option value={45}>45 mins</option>
                                            <option value={60}>60 mins</option>
                                            <option value={90}>90 mins</option>
                                            <option value={120}>120 mins</option>
                                        </select>
                                    </div>

                                    <div>
                                        <label htmlFor="qmo-filter-ward" className="block text-[11px] font-bold uppercase tracking-wider text-slate-600 mb-1">
                                            Originating Ward
                                        </label>
                                        <select
                                            id="qmo-filter-ward"
                                            value={filters.ward}
                                            onChange={(e) => handleFilterChange({ ward: e.target.value })}
                                            className="w-full rounded-lg border-slate-300 bg-slate-50 focus:bg-white py-1.5 pl-3 pr-8 text-sm font-semibold text-slate-900 focus:border-teal-600 focus:ring-teal-600"
                                        >
                                            <option value="all">All Wards</option>
                                            {wards.map((w) => (
                                                <option key={w} value={w}>{w}</option>
                                            ))}
                                        </select>
                                    </div>
                                </div>
                            </section>
                        )}

                        <div key={activeTab} className="animate-fade-in motion-reduce:animate-none">
                            {activeTab === 'overview' && (
                                <QmoOverviewPanel
                                    overview={overview}
                                    filters={filters}
                                    loading={loadingAnalytics}
                                    onFlagVariance={handleOpenVarianceModal}
                                    onNavigateTab={setActiveTab}
                                />
                            )}

                            {activeTab === 'scorecards' && (
                                <QmoScorecardsPanel
                                    overview={overview}
                                    filters={filters}
                                    loading={loadingAnalytics}
                                />
                            )}

                            {activeTab === 'audit' && (
                                <QmoAuditFeedPanel key={demoRenderKey} onFlagVariance={handleOpenVarianceModal} />
                            )}

                            {activeTab === 'variances' && (
                                <QmoVariancesPanel
                                    key={demoRenderKey}
                                    options={varianceOptions}
                                    refreshTick={varianceRefreshTick}
                                    onCreateNew={() => handleOpenVarianceModal()}
                                    onEditVariance={(v) => handleOpenVarianceModal(v)}
                                    onSummaryChange={(s) => setOpenVarianceCount((s.open ?? 0) + (s.under_review ?? 0))}
                                />
                            )}

                            {activeTab === 'archives' && (
                                <QmoArchivesPanel
                                    key={demoRenderKey}
                                    wards={wards}
                                    onFlagVariance={handleOpenVarianceModal}
                                />
                            )}

                            {activeTab === 'routing' && (
                                <div className="space-y-4">
                                    <div
                                        className={`bg-white rounded-xl border shadow-sm p-5 flex flex-wrap items-center justify-between gap-3 transition-colors duration-300 ${
                                            liveSyncPulse ? 'border-teal-400 ring-1 ring-teal-200' : 'border-slate-200'
                                        }`}
                                    >
                                        <div>
                                            <div className="flex items-center gap-2.5 flex-wrap">
                                                <h1 className="text-xl font-bold text-slate-900 tracking-tight">
                                                    Live Routing Monitor (Read-Only)
                                                </h1>
                                                <span
                                                    role="status"
                                                    aria-live="polite"
                                                    className={`inline-flex items-center px-2 py-0.5 rounded-full border text-[11px] font-bold transition-colors duration-300 ${
                                                        liveSyncPulse
                                                            ? 'bg-teal-50 border-teal-200 text-teal-800'
                                                            : 'bg-slate-50 border-slate-200 text-slate-600'
                                                    }`}
                                                >
                                                    {liveSyncPulse ? 'Synced just now' : 'Live feed active'}
                                                </span>
                                            </div>
                                            <p className="text-xs text-slate-600 mt-1">
                                                Real-time station sign-off visibility across active discharges
                                            </p>
                                        </div>

                                        <div className="flex flex-wrap gap-2">
                                            <label htmlFor="qmo-routing-search" className="sr-only">
                                                Search active routed patients
                                            </label>
                                            <input
                                                id="qmo-routing-search"
                                                type="text"
                                                value={routingSearch}
                                                onChange={(e) => setRoutingSearch(e.target.value)}
                                                placeholder="Search patient, Hosp #, enccode..."
                                                className="rounded-lg border-slate-300 bg-slate-50 focus:bg-white text-sm focus:border-teal-600 focus:ring-teal-600"
                                            />
                                            <label htmlFor="qmo-routing-ward" className="sr-only">
                                                Filter active queue by ward
                                            </label>
                                            <select
                                                id="qmo-routing-ward"
                                                value={routingWard}
                                                onChange={(e) => setRoutingWard(e.target.value)}
                                                className="rounded-lg border-slate-300 bg-slate-50 focus:bg-white text-sm font-semibold text-slate-900 focus:border-teal-600 focus:ring-teal-600"
                                            >
                                                <option value="all">All Wards</option>
                                                {wards.map((w) => (
                                                    <option key={w} value={w}>{w}</option>
                                                ))}
                                            </select>
                                        </div>
                                    </div>

                                    {filteredRouted.length === 0 ? (
                                        <div className="bg-white rounded-xl border border-slate-200 p-8 text-center text-sm text-slate-600 italic">
                                            No active patients in routing queue matching these filters.
                                        </div>
                                    ) : (
                                        <div className="space-y-3">
                                            {filteredRouted.map((p) => (
                                                <div key={p.enccode} className="bg-white rounded-xl border border-slate-200 shadow-sm p-4 space-y-3">
                                                    <div className="flex flex-wrap items-start justify-between gap-2">
                                                        <div>
                                                            <div className="flex items-center gap-2 flex-wrap">
                                                                <span className="text-base font-bold text-slate-900">{p.patient_name}</span>
                                                                <span className="text-xs font-mono tabular-nums text-slate-600">#{p.hospital_number}</span>
                                                                <span className="text-[11px] font-mono tabular-nums px-2 py-0.5 rounded-full bg-amber-50 text-amber-800 border border-amber-200 font-bold">
                                                                    Elapsed: {p.elapsed_formatted}
                                                                </span>
                                                                <span className="text-[11px] font-mono tabular-nums px-2 py-0.5 rounded-full bg-slate-100 text-slate-700 border border-slate-200 font-bold">
                                                                    {p.cleared_stations}/{p.total_stations} cleared
                                                                </span>
                                                            </div>
                                                            <div className="text-xs text-slate-600 mt-1">
                                                                {p.room_ward} &middot; Disposition: {p.disposition || 'Unspecified'} &middot;{' '}
                                                                <span className="font-mono tabular-nums text-[11px]">{p.enccode}</span>
                                                            </div>
                                                        </div>

                                                        <button
                                                            type="button"
                                                            aria-label={`Flag CAPA for ${p.patient_name}`}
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
                                                            className="px-3 py-1.5 min-h-[32px] rounded-lg border border-slate-300 bg-white text-xs font-bold text-slate-700 hover:bg-teal-50 hover:text-teal-800 hover:border-teal-300 transition-colors duration-150 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600"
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
                                                                        <span className="font-mono tabular-nums">
                                                                            {isCleared ? st.duration_formatted : st.waiting_formatted}
                                                                        </span>
                                                                    </div>
                                                                    {st.pending_remark?.remarks && (
                                                                        <div className="text-[11px] text-amber-900 italic mt-0.5">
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
                                <BillingReportsPanel key={demoRenderKey} liveSyncTick={liveSyncTick} />
                            )}

                            {activeTab === 'may_go_home' && (
                                <HeadBillingMayGoHomePanel key={demoRenderKey} />
                            )}
                        </div>
                    </div>
                </div>
            </div>

            {toast && (
                <div
                    role="status"
                    aria-live="polite"
                    className="fixed bottom-5 right-5 z-40 max-w-sm rounded-xl bg-emerald-50 border border-emerald-300 shadow-lg px-4 py-3 flex items-center justify-between gap-3 text-xs font-bold text-emerald-900 animate-slide-in-top motion-reduce:animate-none"
                >
                    <span>{toast}</span>
                    <button
                        type="button"
                        onClick={() => setToast(null)}
                        aria-label="Dismiss notification"
                        className="px-2 py-1 rounded text-emerald-800 hover:bg-emerald-100 transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-emerald-600"
                    >
                        Dismiss
                    </button>
                </div>
            )}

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
