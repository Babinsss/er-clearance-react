import { useState, useEffect, useCallback, useRef } from 'react';
import { Head, Link, usePage } from '@inertiajs/react';
import axios from 'axios';
import PortalLayout from '@/Layouts/PortalLayout';
import CohPrintableSheet from '@/Components/CohPrintableSheet';

const PERIOD_OPTIONS = [
    { key: 'today', label: 'Today' },
    { key: '7d', label: 'Last 7 Days' },
    { key: 'month', label: 'This Month' },
    { key: 'custom', label: 'Custom Range' },
];

const FOCUS_RING =
    'focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-500 focus-visible:ring-offset-1';

function getDispositionBadgeClass(label) {
    const lower = (label || '').toLowerCase();
    if (lower.includes('improved') || lower.includes('discharged')) {
        return 'bg-teal-50 text-teal-800 border-teal-200';
    }
    if (lower.includes('hama') || lower.includes('dama')) {
        return 'bg-amber-50 text-amber-900 border-amber-300';
    }
    if (lower.includes('transfer')) {
        return 'bg-sky-50 text-sky-800 border-sky-200';
    }
    if (lower.includes('died') || lower.includes('expir')) {
        return 'bg-slate-100 text-slate-800 border-slate-300';
    }
    if (lower.includes('absc')) {
        return 'bg-rose-50 text-rose-800 border-rose-200';
    }
    return 'bg-slate-100 text-slate-700 border-slate-200';
}

export default function CohDischargedReport({
    initialReport = {},
    initialError = null,
    isAdminUser = false,
}) {
    const { auth } = usePage().props;
    const initialFilters = initialReport.filters || {};
    const [period, setPeriod] = useState(initialFilters.period || 'month');
    const [dateFrom, setDateFrom] = useState(initialFilters.date_from || '');
    const [dateTo, setDateTo] = useState(initialFilters.date_to || '');
    const [philhealth, setPhilhealth] = useState(initialFilters.philhealth || 'all');
    const [ward, setWard] = useState(initialFilters.ward || 'all');
    const [disposition, setDisposition] = useState(initialFilters.disposition || 'all');
    const [searchInput, setSearchInput] = useState(initialFilters.search || '');
    const [debouncedSearch, setDebouncedSearch] = useState(initialFilters.search || '');
    const [currentPage, setCurrentPage] = useState(initialFilters.page || 1);
    const [activeSection, setActiveSection] = useState('patients'); // 'patients' | 'wards'

    const [report, setReport] = useState(initialReport);
    const [printReport, setPrintReport] = useState(initialReport);
    const [isPreparingPrint, setIsPreparingPrint] = useState(false);
    const [printTriggerTick, setPrintTriggerTick] = useState(0);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState(initialError || '');

    const didMountRef = useRef(false);
    const fetchSeqRef = useRef(0);

    useEffect(() => {
        const timer = setTimeout(() => {
            setDebouncedSearch(searchInput.trim());
            setCurrentPage(1);
        }, 300);
        return () => clearTimeout(timer);
    }, [searchInput]);

    const fetchReport = useCallback(async (params) => {
        const seq = ++fetchSeqRef.current;
        setLoading(true);
        setError('');

        try {
            const res = await axios.get('/coh/discharged-patients', { params });
            if (seq !== fetchSeqRef.current) return;
            setReport(res.data || {});
        } catch (err) {
            if (seq !== fetchSeqRef.current) return;
            setError(
                err?.response?.data?.message ||
                    'Could not load discharged patients from iHOMIS. Please try again.'
            );
        } finally {
            if (seq === fetchSeqRef.current) {
                setLoading(false);
            }
        }
    }, []);

    useEffect(() => {
        if (!didMountRef.current) {
            didMountRef.current = true;
            return;
        }

        fetchReport({
            period,
            ...(period === 'custom' ? { date_from: dateFrom, date_to: dateTo } : {}),
            philhealth,
            ward,
            disposition,
            search: debouncedSearch,
            page: currentPage,
        });
    }, [period, dateFrom, dateTo, philhealth, ward, disposition, debouncedSearch, currentPage, fetchReport]);

    const handlePeriodChange = (nextPeriod) => {
        setPeriod(nextPeriod);
        setWard('all');
        setDisposition('all');
        setCurrentPage(1);
    };

    const handleResetFilters = () => {
        setPhilhealth('all');
        setWard('all');
        setDisposition('all');
        setSearchInput('');
        setDebouncedSearch('');
        setCurrentPage(1);
    };

    const handleManualRefresh = () => {
        fetchReport({
            period,
            ...(period === 'custom' ? { date_from: dateFrom, date_to: dateTo } : {}),
            philhealth,
            ward,
            disposition,
            search: debouncedSearch,
            page: currentPage,
        });
    };

    const activeFiltersQuery = new URLSearchParams({
        period,
        ...(period === 'custom' && dateFrom ? { date_from: dateFrom } : {}),
        ...(period === 'custom' && dateTo ? { date_to: dateTo } : {}),
        philhealth,
        ward,
        disposition,
        ...(debouncedSearch ? { search: debouncedSearch } : {}),
    }).toString();

    useEffect(() => {
        if (printTriggerTick === 0) return undefined;

        const timer = setTimeout(() => {
            window.focus();
            window.print();
        }, 80);

        return () => clearTimeout(timer);
    }, [printTriggerTick]);

    const handlePrintReport = async () => {
        if (isPreparingPrint) return;

        const needsFullFetch = Boolean(pagination.has_next || pagination.current_page > 1);
        if (!needsFullFetch) {
            setPrintReport(report);
            setPrintTriggerTick((t) => t + 1);
            return;
        }

        setIsPreparingPrint(true);
        setError('');
        try {
            const res = await axios.get('/coh/discharged-patients', {
                params: {
                    period,
                    ...(period === 'custom' ? { date_from: dateFrom, date_to: dateTo } : {}),
                    philhealth,
                    ward,
                    disposition,
                    search: debouncedSearch,
                    all: 1,
                },
            });
            setPrintReport(res.data || report);
            setPrintTriggerTick((t) => t + 1);
        } catch (err) {
            setError(
                err?.response?.data?.message ||
                    'Could not load full discharged report for printing. Please try again.'
            );
        } finally {
            setIsPreparingPrint(false);
        }
    };

    const csvHref = `/coh/discharged-patients/csv?${activeFiltersQuery}`;

    const summary = report.summary || {
        total: 0,
        philhealth: 0,
        non_philhealth: 0,
        philhealth_pct: 0,
        non_philhealth_pct: 0,
        nbb: 0,
        oecb: 0,
        dispositions: [],
    };
    const filteredSummary = report.filtered_summary || summary;
    const records = report.records || [];
    const wardBreakdown = report.ward_breakdown || [];
    const availableWards = report.available_wards || [];
    const availableDispositions = report.available_dispositions || [];
    const pagination = report.pagination || {
        current_page: 1,
        per_page: 50,
        has_prev: false,
        has_next: false,
        total: 0,
        last_page: 1,
        from: 0,
        to: 0,
    };

    const hasActiveSubFilters =
        philhealth !== 'all' ||
        ward !== 'all' ||
        disposition !== 'all' ||
        searchInput.trim() !== '';

    return (
        <PortalLayout>
            <Head title="COH II Discharged Patients Report" />
            <style>{`
                @media print {
                    @page { size: 8.5in 11in landscape; margin: 0.3in; }
                    html, body { background: #ffffff !important; margin: 0 !important; padding: 0 !important; }
                    .report-sheet { border: none !important; box-shadow: none !important; padding: 0 !important; max-width: none !important; }
                    thead { display: table-header-group; }
                    tr { break-inside: avoid; page-break-inside: avoid; }
                }
            `}</style>

            <div className="w-full flex-1 bg-slate-100 font-sans print:hidden">
                <div className="max-w-[1600px] mx-auto p-4 sm:p-6 space-y-5">
                    {/* Executive Header */}
                    <div className="bg-white rounded-xl border border-slate-200 shadow-sm px-5 py-4 flex flex-col lg:flex-row lg:items-center justify-between gap-4">
                        <div className="min-w-0">
                            <div className="flex flex-wrap items-center gap-2">
                                <span className="inline-flex items-center px-2.5 py-0.5 rounded-full text-[11px] font-extrabold uppercase tracking-wider bg-teal-50 text-teal-800 border border-teal-200">
                                    COH II (Chief of Hospital II)
                                </span>
                                <span className="inline-flex items-center px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-slate-100 text-slate-700 border border-slate-200">
                                    Read-Only iHOMIS Report
                                </span>
                            </div>
                            <h1 className="text-xl font-extrabold text-slate-900 tracking-tight mt-1.5">
                                Discharged Patients Report (PhilHealth &amp; Non-PhilHealth)
                            </h1>
                            <p className="text-xs text-slate-600 mt-0.5">
                                Coverage period: <span className="font-bold text-slate-800">{report.range_label || '-'}</span>
                                {report.synced_at ? ` · Synced ${report.synced_at}` : ''}
                            </p>
                        </div>

                        <div className="flex flex-wrap items-center gap-2.5 shrink-0">
                            {isAdminUser && (
                                <Link
                                    href="/admin"
                                    className={`inline-flex items-center gap-1.5 h-9 px-3 rounded-lg border border-slate-300 bg-white hover:bg-slate-50 text-xs font-bold text-slate-700 transition-colors ${FOCUS_RING}`}
                                >
                                    Back to ICT Portal
                                </Link>
                            )}
                            <button
                                type="button"
                                onClick={handleManualRefresh}
                                disabled={loading}
                                className={`inline-flex items-center gap-1.5 h-9 px-3.5 rounded-lg border border-slate-300 bg-white hover:bg-slate-50 disabled:opacity-60 text-slate-700 text-xs font-bold shadow-sm transition-colors ${FOCUS_RING}`}
                            >
                                <svg
                                    className={`w-3.5 h-3.5 text-teal-700 ${loading ? 'animate-spin' : ''}`}
                                    fill="none"
                                    stroke="currentColor"
                                    viewBox="0 0 24 24"
                                >
                                    <path
                                        strokeLinecap="round"
                                        strokeLinejoin="round"
                                        strokeWidth="2"
                                        d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"
                                    />
                                </svg>
                                <span>{loading ? 'Refreshing...' : 'Refresh'}</span>
                            </button>
                            <a
                                href={csvHref}
                                className={`inline-flex items-center gap-1.5 h-9 px-3.5 rounded-lg border border-slate-300 bg-white hover:bg-slate-50 text-slate-800 text-xs font-bold shadow-sm transition-colors ${FOCUS_RING}`}
                            >
                                Export CSV
                            </a>
                            <button
                                type="button"
                                onClick={handlePrintReport}
                                disabled={isPreparingPrint || loading}
                                className={`inline-flex items-center gap-1.5 h-9 px-4 rounded-lg bg-teal-600 hover:bg-teal-700 disabled:opacity-60 text-white text-xs font-bold shadow-sm transition-colors ${FOCUS_RING}`}
                            >
                                <span>{isPreparingPrint ? 'Preparing Print...' : 'Print Report'}</span>
                            </button>
                        </div>
                    </div>

                    {report.is_demo_active && (
                        <div className="rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-xs font-semibold text-amber-900">
                            ICT Demo Mode is currently active. Live iHOMIS discharged patient queries are paused while Demo Mode is enabled.
                        </div>
                    )}

                    {/* KPI Summary Cards */}
                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                        <div className="bg-white rounded-xl border border-slate-200 shadow-sm p-4">
                            <div className="text-[11px] font-bold uppercase tracking-wider text-slate-500">
                                Total Discharged (Period)
                            </div>
                            <div className="text-2xl font-extrabold text-slate-900 tabular-nums mt-1">
                                {(summary.total ?? 0).toLocaleString()}
                            </div>
                            <div className="text-xs text-slate-500 mt-1 tabular-nums">
                                Filtered view: {(filteredSummary.total ?? 0).toLocaleString()} patients
                            </div>
                        </div>

                        <div className="bg-white rounded-xl border border-emerald-200 shadow-sm p-4">
                            <div className="text-[11px] font-bold uppercase tracking-wider text-emerald-700">
                                PhilHealth Discharged
                            </div>
                            <div className="flex items-baseline gap-2 mt-1">
                                <span className="text-2xl font-extrabold text-emerald-900 tabular-nums">
                                    {(summary.philhealth ?? 0).toLocaleString()}
                                </span>
                                <span className="text-xs font-bold text-emerald-700 tabular-nums">
                                    ({summary.philhealth_pct ?? 0}%)
                                </span>
                            </div>
                            <div className="text-xs text-slate-600 mt-1 tabular-nums">
                                NBB: {(summary.nbb ?? 0).toLocaleString()} · OECB: {(summary.oecb ?? 0).toLocaleString()}
                            </div>
                        </div>

                        <div className="bg-white rounded-xl border border-slate-200 shadow-sm p-4">
                            <div className="text-[11px] font-bold uppercase tracking-wider text-slate-500">
                                Non-PhilHealth Discharged
                            </div>
                            <div className="flex items-baseline gap-2 mt-1">
                                <span className="text-2xl font-extrabold text-slate-900 tabular-nums">
                                    {(summary.non_philhealth ?? 0).toLocaleString()}
                                </span>
                                <span className="text-xs font-bold text-slate-600 tabular-nums">
                                    ({summary.non_philhealth_pct ?? 0}%)
                                </span>
                            </div>
                            <div className="text-xs text-slate-500 mt-1">
                                Direct / non-PHIC inpatient discharges
                            </div>
                        </div>

                        <div className="bg-white rounded-xl border border-slate-200 shadow-sm p-4">
                            <div className="text-[11px] font-bold uppercase tracking-wider text-slate-500">
                                Top Dispositions
                            </div>
                            <div className="mt-1.5 space-y-1">
                                {(filteredSummary.dispositions || []).slice(0, 3).map((d) => (
                                    <div key={d.label} className="flex items-center justify-between text-xs">
                                        <span className="text-slate-700 font-medium truncate pr-2">{d.label}</span>
                                        <span className="font-bold text-slate-900 tabular-nums">{d.total.toLocaleString()}</span>
                                    </div>
                                ))}
                                {(filteredSummary.dispositions || []).length === 0 && (
                                    <div className="text-xs text-slate-400">No discharges in range</div>
                                )}
                            </div>
                        </div>
                    </div>

                    {/* Filters & Table Panel */}
                    <div className="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden flex flex-col">
                        <div className="px-5 py-4 border-b border-slate-200 space-y-4">
                            {/* Row 1: Period & PhilHealth */}
                            <div className="flex flex-col xl:flex-row xl:items-end justify-between gap-4">
                                <div className="flex flex-wrap items-end gap-3">
                                    <div>
                                        <span className="block text-[11px] font-bold uppercase tracking-wider text-slate-500 mb-1.5">
                                            Discharge Period
                                        </span>
                                        <div
                                            className="inline-flex flex-wrap rounded-lg bg-slate-100 p-1 border border-slate-200"
                                            role="group"
                                            aria-label="Filter by discharge period"
                                        >
                                            {PERIOD_OPTIONS.map((opt) => (
                                                <button
                                                    key={opt.key}
                                                    type="button"
                                                    onClick={() => handlePeriodChange(opt.key)}
                                                    aria-pressed={period === opt.key}
                                                    className={`px-3 py-1.5 rounded-md text-xs font-bold transition-colors ${FOCUS_RING} ${
                                                        period === opt.key
                                                            ? 'bg-white text-slate-900 shadow-sm'
                                                            : 'text-slate-600 hover:text-slate-900'
                                                    }`}
                                                >
                                                    {opt.label}
                                                </button>
                                            ))}
                                        </div>
                                    </div>

                                    {period === 'custom' && (
                                        <div className="flex flex-wrap items-end gap-2">
                                            <div>
                                                <label htmlFor="coh-date-from" className="block text-[11px] font-bold uppercase tracking-wider text-slate-500 mb-1">
                                                    From
                                                </label>
                                                <input
                                                    id="coh-date-from"
                                                    type="date"
                                                    value={dateFrom}
                                                    onChange={(e) => {
                                                        setDateFrom(e.target.value);
                                                        setCurrentPage(1);
                                                    }}
                                                    className="h-9 px-3 text-xs rounded-lg border border-slate-300 text-slate-800 font-semibold focus:ring-2 focus:ring-teal-500 focus:border-teal-500"
                                                />
                                            </div>
                                            <div>
                                                <label htmlFor="coh-date-to" className="block text-[11px] font-bold uppercase tracking-wider text-slate-500 mb-1">
                                                    To
                                                </label>
                                                <input
                                                    id="coh-date-to"
                                                    type="date"
                                                    value={dateTo}
                                                    onChange={(e) => {
                                                        setDateTo(e.target.value);
                                                        setCurrentPage(1);
                                                    }}
                                                    className="h-9 px-3 text-xs rounded-lg border border-slate-300 text-slate-800 font-semibold focus:ring-2 focus:ring-teal-500 focus:border-teal-500"
                                                />
                                            </div>
                                        </div>
                                    )}
                                </div>

                                <div>
                                    <span className="block text-[11px] font-bold uppercase tracking-wider text-slate-500 mb-1.5">
                                        PhilHealth Classification
                                    </span>
                                    <div
                                        className="inline-flex flex-wrap rounded-lg bg-slate-100 p-1 border border-slate-200"
                                        role="group"
                                        aria-label="Filter by PhilHealth coverage"
                                    >
                                        <button
                                            type="button"
                                            onClick={() => {
                                                setPhilhealth('all');
                                                setCurrentPage(1);
                                            }}
                                            aria-pressed={philhealth === 'all'}
                                            className={`px-3 py-1.5 rounded-md text-xs font-bold transition-colors tabular-nums ${FOCUS_RING} ${
                                                philhealth === 'all'
                                                    ? 'bg-white text-slate-900 shadow-sm'
                                                    : 'text-slate-600 hover:text-slate-900'
                                            }`}
                                        >
                                            All ({(summary.total ?? 0).toLocaleString()})
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => {
                                                setPhilhealth('philhealth');
                                                setCurrentPage(1);
                                            }}
                                            aria-pressed={philhealth === 'philhealth'}
                                            className={`px-3 py-1.5 rounded-md text-xs font-bold transition-colors tabular-nums inline-flex items-center gap-1.5 ${FOCUS_RING} ${
                                                philhealth === 'philhealth'
                                                    ? 'bg-white text-emerald-900 shadow-sm'
                                                    : 'text-slate-600 hover:text-slate-900'
                                            }`}
                                        >
                                            <span className="w-2 h-2 rounded-full bg-emerald-600 shrink-0" aria-hidden="true"></span>
                                            <span>PhilHealth ({(summary.philhealth ?? 0).toLocaleString()})</span>
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => {
                                                setPhilhealth('non_philhealth');
                                                setCurrentPage(1);
                                            }}
                                            aria-pressed={philhealth === 'non_philhealth'}
                                            className={`px-3 py-1.5 rounded-md text-xs font-bold transition-colors tabular-nums inline-flex items-center gap-1.5 ${FOCUS_RING} ${
                                                philhealth === 'non_philhealth'
                                                    ? 'bg-white text-slate-900 shadow-sm'
                                                    : 'text-slate-600 hover:text-slate-900'
                                            }`}
                                        >
                                            <span className="w-2 h-2 rounded-full bg-slate-500 shrink-0" aria-hidden="true"></span>
                                            <span>Non-PhilHealth ({(summary.non_philhealth ?? 0).toLocaleString()})</span>
                                        </button>
                                    </div>
                                </div>
                            </div>

                            {/* Row 2: Search, Ward, Disposition */}
                            <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-12 gap-3 items-end">
                                <div className="sm:col-span-2 lg:col-span-5">
                                    <label htmlFor="coh-search" className="block text-[11px] font-bold uppercase tracking-wider text-slate-500 mb-1">
                                        Search Patient
                                    </label>
                                    <input
                                        id="coh-search"
                                        type="text"
                                        value={searchInput}
                                        onChange={(e) => setSearchInput(e.target.value)}
                                        placeholder="Search patient name, hospital no., encounter, or ward..."
                                        className="w-full h-9 px-3 text-xs rounded-lg border border-slate-300 text-slate-800 placeholder-slate-400 focus:ring-2 focus:ring-teal-500 focus:border-teal-500"
                                    />
                                </div>

                                <div className="lg:col-span-3">
                                    <label htmlFor="coh-ward" className="block text-[11px] font-bold uppercase tracking-wider text-slate-500 mb-1">
                                        Ward
                                    </label>
                                    <select
                                        id="coh-ward"
                                        value={ward}
                                        onChange={(e) => {
                                            setWard(e.target.value);
                                            setCurrentPage(1);
                                        }}
                                        className="w-full h-9 py-1.5 px-3 text-xs rounded-lg border border-slate-300 text-slate-700 font-semibold focus:ring-2 focus:ring-teal-500 focus:border-teal-500"
                                    >
                                        <option value="all">All Wards ({availableWards.length})</option>
                                        {availableWards.map((w) => (
                                            <option key={w} value={w}>{w}</option>
                                        ))}
                                    </select>
                                </div>

                                <div className={hasActiveSubFilters ? 'lg:col-span-3' : 'lg:col-span-4'}>
                                    <label htmlFor="coh-disposition" className="block text-[11px] font-bold uppercase tracking-wider text-slate-500 mb-1">
                                        Disposition
                                    </label>
                                    <select
                                        id="coh-disposition"
                                        value={disposition}
                                        onChange={(e) => {
                                            setDisposition(e.target.value);
                                            setCurrentPage(1);
                                        }}
                                        className="w-full h-9 py-1.5 px-3 text-xs rounded-lg border border-slate-300 text-slate-700 font-semibold focus:ring-2 focus:ring-teal-500 focus:border-teal-500"
                                    >
                                        <option value="all">All Dispositions</option>
                                        {availableDispositions.map((d) => (
                                            <option key={d} value={d}>{d}</option>
                                        ))}
                                    </select>
                                </div>

                                {hasActiveSubFilters && (
                                    <div className="lg:col-span-1">
                                        <button
                                            type="button"
                                            onClick={handleResetFilters}
                                            className={`w-full h-9 px-3 rounded-lg border border-slate-300 bg-slate-50 hover:bg-slate-100 text-xs font-bold text-slate-700 transition-colors ${FOCUS_RING}`}
                                        >
                                            Reset
                                        </button>
                                    </div>
                                )}
                            </div>

                            {/* Section Toggle */}
                            <div className="flex flex-wrap items-center justify-between gap-3 pt-2 border-t border-slate-100">
                                <div className="inline-flex rounded-lg bg-slate-100 p-1 border border-slate-200">
                                    <button
                                        type="button"
                                        onClick={() => setActiveSection('patients')}
                                        className={`px-3 py-1 rounded-md text-xs font-bold transition-colors ${
                                            activeSection === 'patients'
                                                ? 'bg-white text-slate-900 shadow-sm'
                                                : 'text-slate-600 hover:text-slate-900'
                                        }`}
                                    >
                                        Patient List ({pagination.total.toLocaleString()})
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => setActiveSection('wards')}
                                        className={`px-3 py-1 rounded-md text-xs font-bold transition-colors ${
                                            activeSection === 'wards'
                                                ? 'bg-white text-slate-900 shadow-sm'
                                                : 'text-slate-600 hover:text-slate-900'
                                        }`}
                                    >
                                        Ward Breakdown ({wardBreakdown.length})
                                    </button>
                                </div>

                                <span className="text-xs font-semibold text-slate-600 tabular-nums">
                                    {pagination.from > 0
                                        ? `Showing ${pagination.from}-${pagination.to} of ${pagination.total.toLocaleString()} discharged patients`
                                        : '0 matching records'}
                                </span>
                            </div>
                        </div>

                        {error && (
                            <div className="m-5 p-4 rounded-xl border border-rose-200 bg-rose-50 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                                <p className="text-xs font-semibold text-rose-800">{error}</p>
                                <button
                                    type="button"
                                    onClick={handleManualRefresh}
                                    className="px-3.5 py-2 rounded-lg bg-rose-600 hover:bg-rose-700 text-white text-xs font-bold shrink-0"
                                >
                                    Retry
                                </button>
                            </div>
                        )}

                        {activeSection === 'wards' ? (
                            <div className="overflow-x-auto">
                                <table className="min-w-full divide-y divide-slate-200 bg-white">
                                    <thead className="bg-slate-50 border-b border-slate-200">
                                        <tr>
                                            <th className="pl-6 pr-3 py-3 text-left text-[11px] font-extrabold text-slate-500 uppercase tracking-wider">Ward</th>
                                            <th className="px-3.5 py-3 text-right text-[11px] font-extrabold text-slate-500 uppercase tracking-wider">Total Discharged</th>
                                            <th className="px-3.5 py-3 text-right text-[11px] font-extrabold text-emerald-700 uppercase tracking-wider">PhilHealth</th>
                                            <th className="px-3.5 py-3 text-right text-[11px] font-extrabold text-slate-500 uppercase tracking-wider">NBB</th>
                                            <th className="pl-3.5 pr-6 py-3 text-right text-[11px] font-extrabold text-slate-500 uppercase tracking-wider">Non-PhilHealth</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-slate-200">
                                        {wardBreakdown.length === 0 ? (
                                            <tr>
                                                <td colSpan="5" className="px-6 py-10 text-center text-xs text-slate-500">
                                                    No ward records match the current filters.
                                                </td>
                                            </tr>
                                        ) : (
                                            wardBreakdown.map((row) => (
                                                <tr key={row.ward} className="hover:bg-slate-50/80">
                                                    <td className="pl-6 pr-3 py-3 text-xs font-bold text-slate-900">{row.ward}</td>
                                                    <td className="px-3.5 py-3 text-xs font-extrabold text-slate-900 text-right tabular-nums">{row.total.toLocaleString()}</td>
                                                    <td className="px-3.5 py-3 text-xs font-bold text-emerald-800 text-right tabular-nums">{row.philhealth.toLocaleString()}</td>
                                                    <td className="px-3.5 py-3 text-xs font-semibold text-amber-800 text-right tabular-nums">{row.nbb.toLocaleString()}</td>
                                                    <td className="pl-3.5 pr-6 py-3 text-xs font-bold text-slate-700 text-right tabular-nums">{row.non_philhealth.toLocaleString()}</td>
                                                </tr>
                                            ))
                                        )}
                                    </tbody>
                                </table>
                            </div>
                        ) : (
                            <div className="overflow-x-auto">
                                {records.length === 0 && !error ? (
                                    <div className="p-12 text-center">
                                        <p className="text-sm font-bold text-slate-700">No discharged patients match your filters</p>
                                        <p className="text-xs text-slate-500 mt-1">
                                            Try adjusting the discharge period, PhilHealth filter, ward, or search query.
                                        </p>
                                    </div>
                                ) : (
                                    <table className={`min-w-full divide-y divide-slate-200 bg-white ${loading ? 'opacity-60 transition-opacity' : ''}`}>
                                        <thead className="bg-slate-50 border-b border-slate-200">
                                            <tr>
                                                <th className="pl-6 pr-3 py-3 text-left text-[11px] font-extrabold text-slate-500 uppercase tracking-wider w-12">#</th>
                                                <th className="px-3.5 py-3 text-left text-[11px] font-extrabold text-slate-500 uppercase tracking-wider min-w-[200px]">Patient &amp; Encounter</th>
                                                <th className="px-3.5 py-3 text-left text-[11px] font-extrabold text-slate-500 uppercase tracking-wider whitespace-nowrap">Hospital No.</th>
                                                <th className="px-3.5 py-3 text-left text-[11px] font-extrabold text-slate-500 uppercase tracking-wider min-w-[160px]">Ward &amp; Service</th>
                                                <th className="px-3.5 py-3 text-left text-[11px] font-extrabold text-slate-500 uppercase tracking-wider min-w-[180px]">Admission &amp; Discharge</th>
                                                <th className="px-3.5 py-3 text-left text-[11px] font-extrabold text-slate-500 uppercase tracking-wider min-w-[150px]">Disposition</th>
                                                <th className="pl-3.5 pr-6 py-3 text-left text-[11px] font-extrabold text-slate-500 uppercase tracking-wider min-w-[150px]">PhilHealth</th>
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y divide-slate-200 bg-white">
                                            {records.map((row, idx) => {
                                                const rowNumber = (pagination.current_page - 1) * pagination.per_page + idx + 1;
                                                return (
                                                    <tr key={row.enccode} className="hover:bg-slate-50/80 transition-colors">
                                                        <td className="pl-6 pr-3 py-3.5 text-xs font-semibold text-slate-400 tabular-nums align-top">
                                                            {rowNumber}
                                                        </td>
                                                        <td className="px-3.5 py-3.5 align-top">
                                                            <div className="text-sm font-bold text-slate-900 leading-snug">{row.patient_name}</div>
                                                            <div className="text-[11px] font-mono text-slate-500 truncate max-w-[220px] mt-0.5" title={row.enccode}>
                                                                {row.enccode}
                                                            </div>
                                                        </td>
                                                        <td className="px-3.5 py-3.5 text-xs font-mono tabular-nums font-semibold text-slate-700 whitespace-nowrap align-top">
                                                            {row.hpercode}
                                                        </td>
                                                        <td className="px-3.5 py-3.5 align-top">
                                                            <div className="text-xs font-bold text-teal-800">{row.ward}</div>
                                                            <div className="text-[11px] text-slate-500 mt-0.5">
                                                                {[row.room_bed, row.service_type].filter(Boolean).join(' | ') || '-'}
                                                            </div>
                                                        </td>
                                                        <td className="px-3.5 py-3.5 align-top">
                                                            <div className="text-xs font-bold text-slate-900 tabular-nums whitespace-nowrap">
                                                                Disch: {row.disdate_formatted}
                                                            </div>
                                                            <div className="text-[11px] text-slate-500 mt-0.5 tabular-nums whitespace-nowrap">
                                                                Adm: {row.admdate_formatted}
                                                                {row.length_of_stay_days !== null ? ` · ${row.length_of_stay_days}d` : ''}
                                                            </div>
                                                        </td>
                                                        <td className="px-3.5 py-3.5 align-top">
                                                            <span className={`inline-flex items-center px-2.5 py-1 rounded-md text-xs font-bold border ${getDispositionBadgeClass(row.disposition)}`}>
                                                                {row.disposition}
                                                            </span>
                                                            {row.clearance_status && (
                                                                <div className="text-[11px] text-slate-500 mt-1">
                                                                    Clearance: {row.clearance_status}
                                                                </div>
                                                            )}
                                                        </td>
                                                        <td className="pl-3.5 pr-6 py-3.5 align-top">
                                                            <div className="flex flex-wrap items-center gap-1.5">
                                                                <span className={`inline-flex items-center px-2.5 py-1 rounded-md text-xs font-bold border ${
                                                                    row.is_philhealth
                                                                        ? 'bg-emerald-50 text-emerald-800 border-emerald-200'
                                                                        : 'bg-slate-100 text-slate-700 border-slate-300'
                                                                }`}>
                                                                    {row.philhealth_label}
                                                                </span>
                                                                {row.is_nbb && (
                                                                    <span className="inline-flex items-center px-2 py-0.5 rounded text-[11px] font-extrabold bg-amber-100 text-amber-900 border border-amber-300">
                                                                        NBB
                                                                    </span>
                                                                )}
                                                                {row.is_oecb && (
                                                                    <span className="inline-flex items-center px-2 py-0.5 rounded text-[11px] font-bold bg-sky-50 text-sky-800 border border-sky-200">
                                                                        OECB
                                                                    </span>
                                                                )}
                                                            </div>
                                                        </td>
                                                    </tr>
                                                );
                                            })}
                                        </tbody>
                                    </table>
                                )}
                            </div>
                        )}

                        {/* Pagination Footer */}
                        {activeSection === 'patients' && records.length > 0 && (
                            <div className="px-6 py-3 border-t border-slate-200 bg-slate-50/70 flex flex-wrap items-center justify-between gap-3">
                                <span className="text-xs font-semibold text-slate-600 tabular-nums">
                                    Showing {pagination.from}-{pagination.to} of {pagination.total.toLocaleString()} patients
                                </span>
                                {(pagination.has_prev || pagination.has_next) && (
                                    <div className="flex items-center gap-2">
                                        <button
                                            type="button"
                                            onClick={() => setCurrentPage((p) => Math.max(1, p - 1))}
                                            disabled={!pagination.has_prev || loading}
                                            className={`px-3 py-1.5 rounded-lg border border-slate-300 bg-white hover:bg-slate-50 disabled:opacity-40 text-xs font-bold text-slate-700 ${FOCUS_RING}`}
                                        >
                                            Previous
                                        </button>
                                        <span className="text-xs font-bold text-slate-700 tabular-nums px-1">
                                            Page {pagination.current_page} of {pagination.last_page}
                                        </span>
                                        <button
                                            type="button"
                                            onClick={() => setCurrentPage((p) => p + 1)}
                                            disabled={!pagination.has_next || loading}
                                            className={`px-3 py-1.5 rounded-lg border border-slate-300 bg-white hover:bg-slate-50 disabled:opacity-40 text-xs font-bold text-slate-700 ${FOCUS_RING}`}
                                        >
                                            Next
                                        </button>
                                    </div>
                                )}
                            </div>
                        )}
                    </div>
                </div>
            </div>

            <div className="hidden print:block w-full bg-white">
                <CohPrintableSheet
                    report={printReport}
                    generatedBy={auth?.user?.name || ''}
                    generatedDepartment={auth?.user?.department || ''}
                />
            </div>
        </PortalLayout>
    );
}
