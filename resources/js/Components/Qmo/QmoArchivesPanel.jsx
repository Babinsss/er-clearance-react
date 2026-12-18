import { Fragment, useState, useEffect, useCallback } from 'react';
import axios from 'axios';

export default function QmoArchivesPanel({ wards = [], onFlagVariance }) {
    const [status, setStatus] = useState('Archived');
    const [ward, setWard] = useState('all');
    const [dateFrom, setDateFrom] = useState('');
    const [dateTo, setDateTo] = useState('');
    const [search, setSearch] = useState('');
    const [page, setPage] = useState(1);
    const [randomSample, setRandomSample] = useState(false);
    const [sampleSize, setSampleSize] = useState(10);
    const [expanded, setExpanded] = useState({});

    const [loading, setLoading] = useState(true);
    const [records, setRecords] = useState([]);
    const [pagination, setPagination] = useState({ current_page: 1, last_page: 1, total: 0, from: 0, to: 0 });
    const [error, setError] = useState('');

    const fetchArchives = useCallback(async (overrideRandom = randomSample, overridePage = page) => {
        setLoading(true);
        setError('');
        try {
            const params = new URLSearchParams();
            params.set('status', status);
            params.set('ward', ward);
            params.set('page', String(overridePage));
            if (dateFrom) params.set('date_from', dateFrom);
            if (dateTo) params.set('date_to', dateTo);
            if (search.trim()) params.set('search', search.trim());
            if (overrideRandom) {
                params.set('random_sample', '1');
                params.set('sample_size', String(sampleSize));
            }

            const res = await axios.get(`/qmo/archives?${params.toString()}`);
            setRecords(res.data?.records || []);
            setPagination(res.data?.pagination || { current_page: 1, last_page: 1, total: 0, from: 0, to: 0 });
        } catch {
            setError('Failed to load archived records.');
        } finally {
            setLoading(false);
        }
    }, [status, ward, dateFrom, dateTo, search, page, randomSample, sampleSize]);

    useEffect(() => {
        const timer = setTimeout(() => {
            fetchArchives(randomSample, page);
        }, 200);
        return () => clearTimeout(timer);
    }, [fetchArchives, randomSample, page]);

    const handleDrawSample = () => {
        setRandomSample(true);
        setPage(1);
        fetchArchives(true, 1);
    };

    const handleClearSample = () => {
        setRandomSample(false);
        setPage(1);
    };

    return (
        <div className="space-y-5">
            <div className="bg-white rounded-xl border border-slate-200 shadow-sm p-5 space-y-4">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h1 className="text-lg font-extrabold text-slate-900 tracking-tight">
                            Archives &amp; Chart Audit Sampling (Read-Only)
                        </h1>
                        <p className="text-xs text-slate-500 mt-0.5">
                            Inspect completed F07 clearances, signatory timestamps, and draw random samples for DOH/ISO chart audits
                        </p>
                    </div>

                    <div className="flex flex-wrap items-center gap-2">
                        <select
                            value={sampleSize}
                            onChange={(e) => setSampleSize(Number(e.target.value))}
                            className="rounded-lg border-slate-300 bg-slate-50 text-xs font-bold focus:border-teal-500 focus:ring-teal-500"
                        >
                            <option value={10}>10 charts</option>
                            <option value={20}>20 charts</option>
                            <option value={30}>30 charts</option>
                        </select>
                        <button
                            type="button"
                            onClick={handleDrawSample}
                            className="px-3.5 py-2 rounded-lg bg-teal-600 hover:bg-teal-700 text-white text-xs font-bold uppercase tracking-wider transition-colors"
                        >
                            Draw Random Sample
                        </button>
                        {randomSample && (
                            <button
                                type="button"
                                onClick={handleClearSample}
                                className="px-3 py-2 rounded-lg border border-slate-300 bg-white text-xs font-bold text-slate-700 hover:bg-slate-50"
                            >
                                Exit Sample Mode
                            </button>
                        )}
                    </div>
                </div>

                {randomSample && (
                    <div className="rounded-lg bg-teal-50 border border-teal-200 px-3.5 py-2 text-xs font-bold text-teal-900">
                        Random Audit Sample Active: Showing {records.length} randomly drawn completed records matching your filters.
                    </div>
                )}

                <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3 pt-2 border-t border-slate-100">
                    <div>
                        <label className="block text-[11px] font-bold uppercase tracking-wider text-slate-500 mb-1">
                            Search
                        </label>
                        <input
                            type="text"
                            value={search}
                            onChange={(e) => { setSearch(e.target.value); setPage(1); }}
                            placeholder="Patient, Hosp #, enccode..."
                            className="w-full rounded-lg border-slate-300 bg-slate-50 text-xs focus:border-teal-500 focus:ring-teal-500"
                        />
                    </div>
                    <div>
                        <label className="block text-[11px] font-bold uppercase tracking-wider text-slate-500 mb-1">
                            Status
                        </label>
                        <select
                            value={status}
                            onChange={(e) => { setStatus(e.target.value); setPage(1); }}
                            className="w-full rounded-lg border-slate-300 bg-slate-50 text-xs font-bold focus:border-teal-500 focus:ring-teal-500"
                        >
                            <option value="Archived">Archived (Printed F07)</option>
                            <option value="Cleared">Cleared (Awaiting Billing)</option>
                            <option value="completed">All Completed</option>
                        </select>
                    </div>
                    <div>
                        <label className="block text-[11px] font-bold uppercase tracking-wider text-slate-500 mb-1">
                            Originating Ward
                        </label>
                        <select
                            value={ward}
                            onChange={(e) => { setWard(e.target.value); setPage(1); }}
                            className="w-full rounded-lg border-slate-300 bg-slate-50 text-xs font-bold focus:border-teal-500 focus:ring-teal-500"
                        >
                            <option value="all">All Wards</option>
                            {wards.map((w) => (
                                <option key={w} value={w}>{w}</option>
                            ))}
                        </select>
                    </div>
                    <div>
                        <label className="block text-[11px] font-bold uppercase tracking-wider text-slate-500 mb-1">
                            Routed From
                        </label>
                        <input
                            type="date"
                            value={dateFrom}
                            onChange={(e) => { setDateFrom(e.target.value); setPage(1); }}
                            className="w-full rounded-lg border-slate-300 bg-slate-50 text-xs focus:border-teal-500 focus:ring-teal-500"
                        />
                    </div>
                    <div>
                        <label className="block text-[11px] font-bold uppercase tracking-wider text-slate-500 mb-1">
                            Routed To
                        </label>
                        <input
                            type="date"
                            value={dateTo}
                            onChange={(e) => { setDateTo(e.target.value); setPage(1); }}
                            className="w-full rounded-lg border-slate-300 bg-slate-50 text-xs focus:border-teal-500 focus:ring-teal-500"
                        />
                    </div>
                </div>
            </div>

            {error && (
                <div className="bg-rose-50 border border-rose-200 text-rose-800 rounded-xl p-4 text-xs font-bold">
                    {error}
                </div>
            )}

            <div className="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
                <div className="overflow-x-auto">
                    <table className="min-w-full divide-y divide-slate-200 text-xs">
                        <thead className="bg-slate-50 text-[11px] font-bold uppercase tracking-wider text-slate-500">
                            <tr>
                                <th className="px-4 py-3 text-left">Patient / Encounter</th>
                                <th className="px-3 py-3 text-left">Ward &amp; Disposition</th>
                                <th className="px-3 py-3 text-left">Routed / Cleared</th>
                                <th className="px-3 py-3 text-left">Billing F07</th>
                                <th className="px-3 py-3 text-right">Routing TAT</th>
                                <th className="px-3 py-3 text-right">End-to-End</th>
                                <th className="px-4 py-3 text-right">Audit Actions</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100 bg-white">
                            {loading ? (
                                <tr>
                                    <td colSpan={7} className="px-4 py-8 text-center text-slate-400">
                                        Loading archived clearances...
                                    </td>
                                </tr>
                            ) : records.length === 0 ? (
                                <tr>
                                    <td colSpan={7} className="px-4 py-8 text-center text-slate-400 italic">
                                        No completed clearance records found.
                                    </td>
                                </tr>
                            ) : (
                                records.map((rec) => {
                                    const isOpen = !!expanded[rec.enccode];
                                    return (
                                        <Fragment key={rec.enccode}>
                                            <tr className="hover:bg-slate-50/70 align-top">
                                                <td className="px-4 py-3">
                                                    <div className="flex items-center gap-2">
                                                        <span className="font-bold text-slate-900">{rec.patient_name}</span>
                                                        {rec.reroute_count > 0 && (
                                                            <span className="px-1.5 py-0.5 rounded bg-amber-100 text-amber-800 text-[10px] font-bold">
                                                                Rerouted x{rec.reroute_count}
                                                            </span>
                                                        )}
                                                    </div>
                                                    <div className="font-mono text-[11px] text-slate-500">
                                                        #{rec.hospital_number} &middot; {rec.enccode}
                                                    </div>
                                                </td>
                                                <td className="px-3 py-3">
                                                    <div className="font-semibold text-slate-800">{rec.room_ward}</div>
                                                    <div className="text-[11px] text-slate-500">{rec.disposition}</div>
                                                </td>
                                                <td className="px-3 py-3 font-mono text-[11px] text-slate-600">
                                                    <div>In: {rec.routed_at_formatted}</div>
                                                    <div>Clr: {rec.cleared_at_formatted}</div>
                                                </td>
                                                <td className="px-3 py-3 text-[11px]">
                                                    <div className="font-semibold text-slate-800">{rec.billing_printed_by}</div>
                                                    <div className="font-mono text-slate-500">{rec.billing_printed_at_formatted}</div>
                                                </td>
                                                <td className="px-3 py-3 text-right font-mono tabular-nums font-bold text-slate-900">
                                                    {rec.routing_turnaround_formatted}
                                                </td>
                                                <td className="px-3 py-3 text-right font-mono tabular-nums font-bold text-teal-700">
                                                    {rec.total_turnaround_formatted}
                                                </td>
                                                <td className="px-4 py-3 text-right whitespace-nowrap space-x-1.5">
                                                    <button
                                                        type="button"
                                                        onClick={() => setExpanded((prev) => ({ ...prev, [rec.enccode]: !prev[rec.enccode] }))}
                                                        className="px-2.5 py-1 rounded-lg border border-slate-300 bg-white text-[11px] font-bold text-slate-700 hover:bg-slate-50"
                                                    >
                                                        {isOpen ? 'Hide Stations' : 'Stations'}
                                                    </button>
                                                    <a
                                                        href={`/print-clearance/document?enccode=${encodeURIComponent(rec.enccode)}`}
                                                        target="_blank"
                                                        rel="noreferrer"
                                                        className="inline-block px-2.5 py-1 rounded-lg border border-teal-200 bg-teal-50 text-[11px] font-bold text-teal-800 hover:bg-teal-100"
                                                    >
                                                        View F07
                                                    </a>
                                                    <button
                                                        type="button"
                                                        onClick={() => onFlagVariance({
                                                            enccode: rec.enccode,
                                                            hospital_number: rec.hospital_number,
                                                            patient_name: rec.patient_name,
                                                            room_ward: rec.room_ward,
                                                            department: rec.room_ward,
                                                            category: 'Documentation Gap',
                                                            severity: 'Medium',
                                                            summary: `Chart audit variance on ${rec.patient_name} (TAT ${rec.total_turnaround_formatted})`,
                                                        })}
                                                        className="px-2.5 py-1 rounded-lg border border-slate-300 bg-white text-[11px] font-bold text-slate-700 hover:bg-amber-50 hover:text-amber-900"
                                                    >
                                                        Flag
                                                    </button>
                                                </td>
                                            </tr>
                                            {isOpen && (
                                                <tr key={`${rec.enccode}-stations`} className="bg-slate-50/80">
                                                    <td colSpan={7} className="px-4 py-3">
                                                        <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-2">
                                                            {rec.stations.map((st) => (
                                                                <div key={st.department} className="bg-white rounded-lg border border-slate-200 px-3 py-2 flex items-center justify-between gap-2">
                                                                    <div className="min-w-0">
                                                                        <div className="font-bold text-slate-800 truncate">{st.department}</div>
                                                                        <div className="text-[11px] text-slate-500 truncate">
                                                                            {st.cleared_by || 'Pending'} {st.cleared_at_formatted ? `• ${st.cleared_at_formatted}` : ''}
                                                                        </div>
                                                                        {st.remarks && (
                                                                            <div className="text-[11px] text-amber-800 italic truncate">{st.remarks}</div>
                                                                        )}
                                                                    </div>
                                                                    <span className="font-mono font-bold text-emerald-700 shrink-0">
                                                                        {st.duration_formatted}
                                                                    </span>
                                                                </div>
                                                            ))}
                                                        </div>
                                                    </td>
                                                </tr>
                                            )}
                                        </Fragment>
                                    );
                                })
                            )}
                        </tbody>
                    </table>
                </div>

                {!randomSample && pagination.last_page > 1 && (
                    <div className="px-4 py-3 border-t border-slate-200 bg-slate-50 flex items-center justify-between text-xs">
                        <span className="text-slate-600 font-mono">
                            Showing {pagination.from}–{pagination.to} of {pagination.total}
                        </span>
                        <div className="flex gap-2">
                            <button
                                type="button"
                                disabled={pagination.current_page <= 1}
                                onClick={() => setPage((p) => Math.max(1, p - 1))}
                                className="px-3 py-1 rounded border border-slate-300 bg-white font-bold text-slate-700 disabled:opacity-50"
                            >
                                Previous
                            </button>
                            <button
                                type="button"
                                disabled={pagination.current_page >= pagination.last_page}
                                onClick={() => setPage((p) => p + 1)}
                                className="px-3 py-1 rounded border border-slate-300 bg-white font-bold text-slate-700 disabled:opacity-50"
                            >
                                Next
                            </button>
                        </div>
                    </div>
                )}
            </div>
        </div>
    );
}
