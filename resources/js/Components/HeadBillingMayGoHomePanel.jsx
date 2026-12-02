import React, { useState, useEffect, useCallback, useRef } from 'react';
import axios from 'axios';

const PERIOD_OPTIONS = [
    { key: 'active', label: 'Active MGH' },
    { key: 'today', label: 'Today' },
    { key: '7d', label: 'Last 7 Days' },
    { key: 'all', label: 'All Time' },
];

function getPhilHealthBadgeClass(isPhilHealth) {
    return isPhilHealth
        ? 'bg-emerald-50 text-emerald-800 border-emerald-200'
        : 'bg-slate-100 text-slate-700 border-slate-300';
}

function getDispositionBadgeStyle(disposition, source) {
    const lower = (disposition || '').toLowerCase();
    if (source === 'pending' || lower.includes('pending')) {
        return {
            badge: 'bg-amber-50 text-amber-800 border-amber-200',
            dot: 'bg-amber-500',
        };
    }
    if (lower.includes('improved') || lower.includes('discharged')) {
        return {
            badge: 'bg-teal-50 text-teal-800 border-teal-200',
            dot: 'bg-teal-600',
        };
    }
    if (lower.includes('hama') || lower.includes('dama')) {
        return {
            badge: 'bg-amber-50 text-amber-900 border-amber-300',
            dot: 'bg-amber-600',
        };
    }
    if (lower.includes('transfer')) {
        return {
            badge: 'bg-sky-50 text-sky-800 border-sky-200',
            dot: 'bg-sky-600',
        };
    }
    if (lower.includes('died') || lower.includes('expir')) {
        return {
            badge: 'bg-slate-100 text-slate-800 border-slate-300',
            dot: 'bg-slate-600',
        };
    }
    if (lower.includes('absc')) {
        return {
            badge: 'bg-rose-50 text-rose-800 border-rose-200',
            dot: 'bg-rose-600',
        };
    }
    return {
        badge: 'bg-slate-100 text-slate-700 border-slate-200',
        dot: 'bg-slate-500',
    };
}

function getClearanceBadgeClass(status) {
    if (status === 'Cleared') return 'bg-emerald-50 text-emerald-800 border-emerald-200';
    if (status === 'Routing in Progress') return 'bg-amber-50 text-amber-800 border-amber-200';
    if (status === 'Archived') return 'bg-slate-100 text-slate-700 border-slate-300';
    return 'bg-slate-50 text-slate-600 border-slate-200';
}

const FOCUS_RING =
    'focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-500 focus-visible:ring-offset-1';

export default function HeadBillingMayGoHomePanel({ onActiveCountChange }) {
    const [period, setPeriod] = useState('active'); // 'active' | 'today' | '7d' | 'all'
    const [philhealthFilter, setPhilhealthFilter] = useState('all'); // 'all' | 'philhealth' | 'non_philhealth'
    const [wardFilter, setWardFilter] = useState('all');
    const [dispositionFilter, setDispositionFilter] = useState('all');
    const [searchInput, setSearchInput] = useState('');
    const [debouncedSearch, setDebouncedSearch] = useState('');
    const [currentPage, setCurrentPage] = useState(1);

    const [loading, setLoading] = useState(true);
    const [error, setError] = useState('');
    const [data, setData] = useState({
        records: [],
        summary: {
            total: 0,
            active_mgh: 0,
            discharged: 0,
            philhealth: 0,
            non_philhealth: 0,
            nbb: 0,
            is_paginated_all_time: false,
        },
        pagination: {
            current_page: 1,
            per_page: 50,
            has_prev: false,
            has_next: false,
            total: 0,
            last_page: 1,
            from: 0,
            to: 0,
        },
        availableWards: [],
        availableDispositions: [],
        syncedAt: '',
    });

    const fetchSeqRef = useRef(0);

    // Debounce search input before hitting server
    useEffect(() => {
        const timer = setTimeout(() => {
            setDebouncedSearch(searchInput.trim());
            setCurrentPage(1);
        }, 300);
        return () => clearTimeout(timer);
    }, [searchInput]);

    const fetchMayGoHome = useCallback(
        async ({ targetPeriod, targetPhilhealth, targetWard, targetDisposition, targetSearch, targetPage }) => {
            const seq = ++fetchSeqRef.current;
            setLoading(true);
            setError('');

            try {
                const res = await axios.get('/billing/may-go-home', {
                    params: {
                        period: targetPeriod,
                        philhealth: targetPhilhealth,
                        ward: targetWard,
                        disposition: targetDisposition,
                        search: targetSearch,
                        page: targetPage,
                    },
                });
                if (seq !== fetchSeqRef.current) return;

                const payload = res.data || {};
                setData({
                    records: payload.records || [],
                    summary: payload.summary || {
                        total: 0,
                        active_mgh: 0,
                        discharged: 0,
                        philhealth: 0,
                        non_philhealth: 0,
                        nbb: 0,
                        is_paginated_all_time: false,
                    },
                    pagination: payload.pagination || {
                        current_page: 1,
                        per_page: 50,
                        has_prev: false,
                        has_next: false,
                        total: 0,
                        last_page: 1,
                        from: 0,
                        to: 0,
                    },
                    availableWards: payload.availableWards || [],
                    availableDispositions: payload.availableDispositions || [],
                    syncedAt: payload.syncedAt || '',
                });

                if (
                    targetPeriod === 'active' &&
                    targetPhilhealth === 'all' &&
                    targetWard === 'all' &&
                    targetDisposition === 'all' &&
                    targetSearch === '' &&
                    typeof onActiveCountChange === 'function' &&
                    typeof payload.summary?.active_mgh === 'number'
                ) {
                    onActiveCountChange(payload.summary.active_mgh);
                }
            } catch (err) {
                if (seq !== fetchSeqRef.current) return;
                setError(
                    err?.response?.data?.message ||
                        'Could not load May Go Home patients from iHOMIS. Please try refreshing.'
                );
            } finally {
                if (seq === fetchSeqRef.current) {
                    setLoading(false);
                }
            }
        },
        [onActiveCountChange]
    );

    useEffect(() => {
        fetchMayGoHome({
            targetPeriod: period,
            targetPhilhealth: philhealthFilter,
            targetWard: wardFilter,
            targetDisposition: dispositionFilter,
            targetSearch: debouncedSearch,
            targetPage: currentPage,
        });
    }, [period, philhealthFilter, wardFilter, dispositionFilter, debouncedSearch, currentPage, fetchMayGoHome]);

    const handlePeriodChange = (nextPeriod) => {
        setPeriod(nextPeriod);
        setWardFilter('all');
        setDispositionFilter('all');
        setCurrentPage(1);
    };

    const handlePhilhealthChange = (nextVal) => {
        setPhilhealthFilter(nextVal);
        setCurrentPage(1);
    };

    const handleWardChange = (nextVal) => {
        setWardFilter(nextVal);
        setCurrentPage(1);
    };

    const handleDispositionChange = (nextVal) => {
        setDispositionFilter(nextVal);
        setCurrentPage(1);
    };

    const handleManualRefresh = () => {
        fetchMayGoHome({
            targetPeriod: period,
            targetPhilhealth: philhealthFilter,
            targetWard: wardFilter,
            targetDisposition: dispositionFilter,
            targetSearch: debouncedSearch,
            targetPage: currentPage,
        });
    };

    const hasActiveFilters =
        philhealthFilter !== 'all' ||
        wardFilter !== 'all' ||
        dispositionFilter !== 'all' ||
        searchInput.trim() !== '';

    const handleResetFilters = () => {
        setPhilhealthFilter('all');
        setWardFilter('all');
        setDispositionFilter('all');
        setSearchInput('');
        setDebouncedSearch('');
        setCurrentPage(1);
    };

    const isAllTime = period === 'all';
    const { pagination, summary, records } = data;

    return (
        <div className="flex-1 flex flex-col overflow-hidden">
            {/* Header Bar (aligned with BillingReportsPanel) */}
            <div className="px-6 py-4 border-b border-slate-200 bg-slate-50 flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4 shrink-0">
                <div className="flex items-start gap-2.5 min-w-0">
                    <div>
                        <h3 className="text-lg font-extrabold text-slate-900 tracking-tight">
                            May Go Home Patients (iHOMIS Read-Only)
                        </h3>
                        <p className="text-xs text-slate-600 font-medium mt-0.5">
                            Live iHOMIS discharge notices, disposition status, and PhilHealth vs. Non-PhilHealth coverage.
                        </p>
                    </div>
                    <span
                        className="relative inline-flex rounded-full h-2 w-2 bg-teal-500 mt-2 shrink-0"
                        title="iHOMIS Read-Only Connection Active"
                    ></span>
                </div>

                <div className="flex flex-wrap items-center gap-3 shrink-0">
                    {data.syncedAt && (
                        <span className="text-[11px] font-semibold text-slate-500 tabular-nums">
                            Synced: {data.syncedAt}
                        </span>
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
                        <span>{loading ? 'Refreshing...' : 'Refresh iHOMIS'}</span>
                    </button>
                </div>
            </div>

            {/* Filter & Segmentation Controls */}
            <div className="px-6 py-4 bg-white border-b border-slate-200 space-y-4 shrink-0">
                {/* Row 1: Primary Dimensions (Timeframe + PhilHealth Coverage) */}
                <div className="flex flex-col xl:flex-row xl:items-end justify-between gap-4">
                    <div>
                        <span className="block text-[11px] font-bold uppercase tracking-wider text-slate-500 mb-1.5">
                            Timeframe
                        </span>
                        <div
                            className="inline-flex flex-wrap rounded-lg bg-slate-100 p-1 border border-slate-200"
                            role="group"
                            aria-label="Filter by time period"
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

                    <div>
                        <span className="block text-[11px] font-bold uppercase tracking-wider text-slate-500 mb-1.5">
                            PhilHealth Coverage
                        </span>
                        <div
                            className="inline-flex flex-wrap rounded-lg bg-slate-100 p-1 border border-slate-200"
                            role="group"
                            aria-label="Filter by PhilHealth coverage"
                        >
                            <button
                                type="button"
                                onClick={() => handlePhilhealthChange('all')}
                                aria-pressed={philhealthFilter === 'all'}
                                className={`px-3 py-1.5 rounded-md text-xs font-bold transition-colors tabular-nums ${FOCUS_RING} ${
                                    philhealthFilter === 'all'
                                        ? 'bg-white text-slate-900 shadow-sm'
                                        : 'text-slate-600 hover:text-slate-900'
                                }`}
                            >
                                {summary.total !== null ? `All MGH (${summary.total.toLocaleString()})` : 'All MGH'}
                            </button>
                            <button
                                type="button"
                                onClick={() => handlePhilhealthChange('philhealth')}
                                aria-pressed={philhealthFilter === 'philhealth'}
                                className={`px-3 py-1.5 rounded-md text-xs font-bold transition-colors tabular-nums inline-flex items-center gap-1.5 ${FOCUS_RING} ${
                                    philhealthFilter === 'philhealth'
                                        ? 'bg-white text-emerald-900 shadow-sm'
                                        : 'text-slate-600 hover:text-slate-900'
                                }`}
                            >
                                <span className="w-2 h-2 rounded-full bg-emerald-600 shrink-0" aria-hidden="true"></span>
                                <span>
                                    {summary.philhealth !== null
                                        ? `PhilHealth (${summary.philhealth.toLocaleString()})`
                                        : 'PhilHealth'}
                                </span>
                                {summary.nbb !== null && summary.nbb > 0 && (
                                    <span className="px-1.5 py-0.5 rounded text-[10px] font-extrabold bg-emerald-100 text-emerald-800 border border-emerald-200 leading-none">
                                        {summary.nbb} NBB
                                    </span>
                                )}
                            </button>
                            <button
                                type="button"
                                onClick={() => handlePhilhealthChange('non_philhealth')}
                                aria-pressed={philhealthFilter === 'non_philhealth'}
                                className={`px-3 py-1.5 rounded-md text-xs font-bold transition-colors tabular-nums inline-flex items-center gap-1.5 ${FOCUS_RING} ${
                                    philhealthFilter === 'non_philhealth'
                                        ? 'bg-white text-slate-900 shadow-sm'
                                        : 'text-slate-600 hover:text-slate-900'
                                }`}
                            >
                                <span className="w-2 h-2 rounded-full bg-slate-500 shrink-0" aria-hidden="true"></span>
                                <span>
                                    {summary.non_philhealth !== null
                                        ? `Non-PhilHealth (${summary.non_philhealth.toLocaleString()})`
                                        : 'Non-PhilHealth'}
                                </span>
                            </button>
                        </div>
                    </div>
                </div>

                {/* Row 2: Search + Ward + Disposition (12-col aligned grid matching BillingReportsPanel) */}
                <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-12 gap-3 items-end">
                    <div className="sm:col-span-2 lg:col-span-5">
                        <label htmlFor="mgh-search" className="block text-[11px] font-bold uppercase tracking-wider text-slate-500 mb-1">
                            Search Patient
                        </label>
                        <div className="relative">
                            <svg
                                className="w-4 h-4 absolute left-3 top-2.5 text-slate-400 pointer-events-none"
                                fill="none"
                                stroke="currentColor"
                                viewBox="0 0 24 24"
                            >
                                <path
                                    strokeLinecap="round"
                                    strokeLinejoin="round"
                                    strokeWidth="2"
                                    d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"
                                />
                            </svg>
                            <input
                                id="mgh-search"
                                type="text"
                                value={searchInput}
                                onChange={(e) => setSearchInput(e.target.value)}
                                placeholder={
                                    isAllTime
                                        ? 'LASTNAME, FIRSTNAME, hospital no., or encounter...'
                                        : 'Search patient name, hospital no., encounter, or ward...'
                                }
                                className="w-full h-9 pl-9 pr-8 text-xs rounded-lg border border-slate-300 text-slate-800 placeholder-slate-400 focus:ring-2 focus:ring-teal-500 focus:border-teal-500"
                            />
                            {searchInput && (
                                <button
                                    type="button"
                                    onClick={() => {
                                        setSearchInput('');
                                        setDebouncedSearch('');
                                        setCurrentPage(1);
                                    }}
                                    aria-label="Clear search query"
                                    className={`absolute right-2 top-1.5 w-6 h-6 inline-flex items-center justify-center rounded text-slate-400 hover:text-slate-700 hover:bg-slate-100 ${FOCUS_RING}`}
                                >
                                    <svg className="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2.5" d="M6 18L18 6M6 6l12 12" />
                                    </svg>
                                </button>
                            )}
                        </div>
                    </div>

                    <div className="lg:col-span-3">
                        <label htmlFor="mgh-ward-filter" className="block text-[11px] font-bold uppercase tracking-wider text-slate-500 mb-1">
                            Ward
                        </label>
                        <select
                            id="mgh-ward-filter"
                            value={wardFilter}
                            onChange={(e) => handleWardChange(e.target.value)}
                            className="w-full h-9 py-1.5 px-3 text-xs rounded-lg border border-slate-300 text-slate-700 font-semibold focus:ring-2 focus:ring-teal-500 focus:border-teal-500"
                        >
                            <option value="all">All Wards ({data.availableWards.length})</option>
                            {data.availableWards.map((w) => (
                                <option key={w} value={w}>
                                    {w}
                                </option>
                            ))}
                        </select>
                    </div>

                    <div className={hasActiveFilters ? 'lg:col-span-3' : 'lg:col-span-4'}>
                        <label htmlFor="mgh-disposition-filter" className="block text-[11px] font-bold uppercase tracking-wider text-slate-500 mb-1">
                            Disposition
                        </label>
                        <select
                            id="mgh-disposition-filter"
                            value={dispositionFilter}
                            onChange={(e) => handleDispositionChange(e.target.value)}
                            className="w-full h-9 py-1.5 px-3 text-xs rounded-lg border border-slate-300 text-slate-700 font-semibold focus:ring-2 focus:ring-teal-500 focus:border-teal-500"
                        >
                            <option value="all">All Dispositions</option>
                            {data.availableDispositions.map((d) => (
                                <option key={d} value={d}>
                                    {d}
                                </option>
                            ))}
                        </select>
                    </div>

                    {hasActiveFilters && (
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

                {/* Row 3: Compact Summary & Context Strip */}
                <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-2 pt-2 border-t border-slate-100 text-[11px] text-slate-500">
                    <span>
                        {isAllTime
                            ? 'All-time iHOMIS May Go Home records sorted newest admission first (50 per page).'
                            : 'Active MGH patients show Pending Final Discharge until ward discharge is finalized in iHOMIS (or their Clearance disposition if already routed).'}
                    </span>
                    <div className="flex flex-wrap items-center gap-x-3 gap-y-1 font-semibold text-slate-700 tabular-nums shrink-0">
                        {!isAllTime && summary.total !== null && (
                            <span className="text-slate-500">
                                {summary.active_mgh.toLocaleString()} Active · {summary.discharged.toLocaleString()} Discharged
                            </span>
                        )}
                        <span>
                            {pagination.from > 0
                                ? pagination.total !== null
                                    ? `Showing ${pagination.from}–${pagination.to} of ${pagination.total.toLocaleString()}`
                                    : `Showing ${pagination.from}–${pagination.to} (Page ${pagination.current_page})`
                                : '0 matching records'}
                        </span>
                    </div>
                </div>
            </div>

            {/* Error State */}
            {error && (
                <div className="m-6 p-4 rounded-xl border border-rose-200 bg-rose-50 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                    <div className="flex items-start gap-2.5">
                        <svg className="w-5 h-5 text-rose-600 shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                        </svg>
                        <div>
                            <p className="text-sm font-bold text-rose-900">iHOMIS Query Failed</p>
                            <p className="text-xs text-rose-800 mt-0.5">{error}</p>
                        </div>
                    </div>
                    <button
                        type="button"
                        onClick={handleManualRefresh}
                        className={`px-3.5 py-2 rounded-lg bg-rose-600 hover:bg-rose-700 text-white text-xs font-bold shrink-0 transition-colors ${FOCUS_RING}`}
                    >
                        Retry Query
                    </button>
                </div>
            )}

            {/* Table Content */}
            <div className="flex-1 overflow-auto bg-slate-50/40 relative">
                {loading && records.length === 0 ? (
                    <div className="p-12 flex flex-col items-center justify-center text-slate-500">
                        <svg className="w-8 h-8 animate-spin text-teal-600 mb-3" fill="none" viewBox="0 0 24 24">
                            <circle className="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="4"></circle>
                            <path className="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path>
                        </svg>
                        <p className="text-sm font-bold text-slate-700">Querying iHOMIS May Go Home records...</p>
                        <p className="text-xs text-slate-500 mt-1">Reading admission, doctor order, and PhilHealth encounter records.</p>
                    </div>
                ) : records.length === 0 && !error ? (
                    <div className="p-12 text-center">
                        <svg className="w-10 h-10 text-slate-300 mx-auto mb-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="1.75" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                        </svg>
                        <p className="text-sm font-bold text-slate-700">No May Go Home patients match your filters</p>
                        <p className="text-xs text-slate-500 mt-1">
                            Try clearing your search or changing the timeframe, PhilHealth, ward, or disposition filters.
                        </p>
                        {hasActiveFilters && (
                            <button
                                type="button"
                                onClick={handleResetFilters}
                                className={`mt-4 px-3.5 py-2 rounded-lg bg-teal-600 hover:bg-teal-700 text-white text-xs font-bold transition-colors ${FOCUS_RING}`}
                            >
                                Clear All Filters
                            </button>
                        )}
                    </div>
                ) : (
                    <table className={`min-w-full divide-y divide-slate-200 bg-white ${loading ? 'opacity-60 transition-opacity' : ''}`}>
                        <thead className="bg-slate-50 sticky top-0 z-10 border-b border-slate-200">
                            <tr>
                                <th className="pl-6 pr-3 py-3 text-left text-[11px] font-extrabold text-slate-500 uppercase tracking-wider w-12">
                                    #
                                </th>
                                <th className="px-3.5 py-3 text-left text-[11px] font-extrabold text-slate-500 uppercase tracking-wider min-w-[200px]">
                                    Patient &amp; Encounter
                                </th>
                                <th className="px-3.5 py-3 text-left text-[11px] font-extrabold text-slate-500 uppercase tracking-wider whitespace-nowrap">
                                    Hospital No.
                                </th>
                                <th className="px-3.5 py-3 text-left text-[11px] font-extrabold text-slate-500 uppercase tracking-wider min-w-[160px]">
                                    Ward &amp; Service
                                </th>
                                <th className="px-3.5 py-3 text-left text-[11px] font-extrabold text-slate-500 uppercase tracking-wider min-w-[175px]">
                                    MGH Order &amp; Status
                                </th>
                                <th className="px-3.5 py-3 text-left text-[11px] font-extrabold text-slate-500 uppercase tracking-wider min-w-[170px]">
                                    Disposition
                                </th>
                                <th className="pl-3.5 pr-6 py-3 text-left text-[11px] font-extrabold text-slate-500 uppercase tracking-wider min-w-[140px]">
                                    PhilHealth
                                </th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-200 bg-white">
                            {records.map((row, idx) => {
                                const rowNumber = (pagination.current_page - 1) * pagination.per_page + idx + 1;
                                const dispStyle = getDispositionBadgeStyle(row.disposition, row.disposition_source);
                                const hasMghOrderTime = row.mgh_ordered_formatted && row.mgh_ordered_formatted !== '—';
                                return (
                                    <tr key={row.enccode} className="hover:bg-slate-50/80 transition-colors">
                                        <td className="pl-6 pr-3 py-3.5 text-xs font-semibold text-slate-400 tabular-nums align-top whitespace-nowrap">
                                            {rowNumber}
                                        </td>
                                        <td className="px-3.5 py-3.5 align-top">
                                            <div className="text-sm font-bold text-slate-900 leading-snug">
                                                {row.patient_name}
                                            </div>
                                            <div
                                                className="text-[11px] font-mono text-slate-500 truncate max-w-[220px] mt-0.5"
                                                title={row.enccode}
                                            >
                                                {row.enccode}
                                            </div>
                                        </td>
                                        <td className="px-3.5 py-3.5 text-xs font-mono tabular-nums font-semibold text-slate-700 whitespace-nowrap align-top">
                                            {row.hpercode}
                                        </td>
                                        <td className="px-3.5 py-3.5 align-top">
                                            <div className="text-xs font-bold text-teal-800 leading-snug">
                                                {row.ward}
                                            </div>
                                            <div className="text-[11px] text-slate-500 mt-0.5 leading-snug">
                                                {[row.room_bed, row.service_type].filter(Boolean).join(' · ') || '—'}
                                            </div>
                                        </td>
                                        <td className="px-3.5 py-3.5 align-top">
                                            <div className="text-xs font-semibold text-slate-800 tabular-nums whitespace-nowrap">
                                                {hasMghOrderTime
                                                    ? row.mgh_ordered_formatted
                                                    : `Adm: ${row.admdate_formatted}`}
                                            </div>
                                            <div className="flex flex-wrap items-center gap-1.5 mt-1.5">
                                                <span
                                                    className={`inline-flex items-center px-2 py-0.5 rounded text-[11px] font-bold border leading-tight ${
                                                        row.is_discharged
                                                            ? 'bg-slate-100 text-slate-700 border-slate-300'
                                                            : 'bg-teal-50 text-teal-800 border-teal-200'
                                                    }`}
                                                >
                                                    {row.admission_status}
                                                </span>
                                                {row.clearance_status && (
                                                    <span
                                                        className={`inline-flex items-center px-2 py-0.5 rounded text-[11px] font-bold border leading-tight ${getClearanceBadgeClass(
                                                            row.clearance_status
                                                        )}`}
                                                    >
                                                        Clearance: {row.clearance_status}
                                                    </span>
                                                )}
                                            </div>
                                        </td>
                                        <td className="px-3.5 py-3.5 align-top">
                                            <span
                                                className={`inline-flex items-center gap-1.5 px-2.5 py-1 rounded-md text-xs font-bold border leading-tight ${dispStyle.badge}`}
                                            >
                                                <span className={`w-1.5 h-1.5 rounded-full shrink-0 ${dispStyle.dot}`} aria-hidden="true"></span>
                                                <span>{row.disposition}</span>
                                            </span>
                                            {row.disdate_formatted && (
                                                <div className="text-[11px] text-slate-500 mt-1 tabular-nums whitespace-nowrap">
                                                    Discharged: {row.disdate_formatted}
                                                </div>
                                            )}
                                        </td>
                                        <td className="pl-3.5 pr-6 py-3.5 align-top">
                                            <div className="flex flex-wrap items-center gap-1.5">
                                                <span
                                                    className={`inline-flex items-center px-2.5 py-1 rounded-md text-xs font-bold border leading-tight ${getPhilHealthBadgeClass(
                                                        row.is_philhealth
                                                    )}`}
                                                >
                                                    {row.philhealth_label}
                                                </span>
                                                {row.is_nbb && (
                                                    <span className="inline-flex items-center px-2 py-0.5 rounded text-[11px] font-extrabold bg-amber-100 text-amber-900 border border-amber-300 leading-tight">
                                                        NBB
                                                    </span>
                                                )}
                                                {row.is_oecb && (
                                                    <span className="inline-flex items-center px-2 py-0.5 rounded text-[11px] font-bold bg-sky-50 text-sky-800 border border-sky-200 leading-tight">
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

            {/* Footer Bar (consistent bottom boundary + pagination) */}
            {records.length > 0 && (
                <div className="px-6 py-3 border-t border-slate-200 bg-slate-50/70 flex flex-wrap items-center justify-between gap-3 shrink-0">
                    <span className="text-xs font-semibold text-slate-600 tabular-nums">
                        {pagination.total !== null
                            ? `Showing ${pagination.from}–${pagination.to} of ${pagination.total.toLocaleString()} patients`
                            : `Showing ${pagination.from}–${pagination.to} (All Time)`}
                    </span>

                    {(pagination.has_prev || pagination.has_next) && (
                        <div className="flex items-center gap-2">
                            <button
                                type="button"
                                onClick={() => setCurrentPage((p) => Math.max(1, p - 1))}
                                disabled={!pagination.has_prev || loading}
                                className={`px-3 py-1.5 rounded-lg border border-slate-300 bg-white hover:bg-slate-50 disabled:opacity-40 disabled:cursor-not-allowed text-xs font-bold text-slate-700 transition-colors ${FOCUS_RING}`}
                            >
                                Previous
                            </button>
                            <span className="text-xs font-bold text-slate-700 tabular-nums px-1">
                                {pagination.last_page !== null
                                    ? `Page ${pagination.current_page} of ${pagination.last_page}`
                                    : `Page ${pagination.current_page}`}
                            </span>
                            <button
                                type="button"
                                onClick={() => setCurrentPage((p) => p + 1)}
                                disabled={!pagination.has_next || loading}
                                className={`px-3 py-1.5 rounded-lg border border-slate-300 bg-white hover:bg-slate-50 disabled:opacity-40 disabled:cursor-not-allowed text-xs font-bold text-slate-700 transition-colors ${FOCUS_RING}`}
                            >
                                Next
                            </button>
                        </div>
                    )}
                </div>
            )}
        </div>
    );
}
