import { useState, useEffect, useCallback, useMemo } from 'react';
import axios from 'axios';
import ConfirmDialog from '@/Components/ConfirmDialog';

const SEVERITY_BADGE = {
    Low: 'bg-slate-100 text-slate-700 border-slate-200',
    Medium: 'bg-amber-50 text-amber-800 border-amber-200',
    High: 'bg-rose-50 text-rose-800 border-rose-200',
    Critical: 'bg-rose-600 text-white border-rose-600',
};

const STATUS_BADGE = {
    Open: 'bg-rose-50 text-rose-800 border-rose-200',
    'Under Review': 'bg-amber-50 text-amber-800 border-amber-200',
    Resolved: 'bg-emerald-50 text-emerald-800 border-emerald-200',
    Closed: 'bg-slate-100 text-slate-700 border-slate-300',
};

export default function QmoVariancesPanel({
    options = { categories: [], severities: [], statuses: [] },
    refreshTick = 0,
    onCreateNew,
    onEditVariance,
    onSummaryChange,
}) {
    const [status, setStatus] = useState('all');
    const [severity, setSeverity] = useState('all');
    const [category, setCategory] = useState('all');
    const [search, setSearch] = useState('');
    const [quickFilter, setQuickFilter] = useState('all'); // 'all' | 'overdue' | 'resolved_closed'

    const [loading, setLoading] = useState(true);
    const [error, setError] = useState('');
    const [variances, setVariances] = useState([]);
    const [summary, setSummary] = useState({ total: 0, open: 0, under_review: 0, resolved: 0, overdue: 0 });
    const [deleteTarget, setDeleteTarget] = useState(null);
    const [deleting, setDeleting] = useState(false);

    const fetchVariances = useCallback(async () => {
        setLoading(true);
        setError('');
        try {
            const params = new URLSearchParams();
            if (status !== 'all') params.set('status', status);
            if (severity !== 'all') params.set('severity', severity);
            if (category !== 'all') params.set('category', category);
            if (search.trim()) params.set('search', search.trim());

            const res = await axios.get(`/qmo/variances?${params.toString()}`);
            setVariances(res.data?.variances || []);
            const nextSummary = res.data?.summary || { total: 0, open: 0, under_review: 0, resolved: 0, overdue: 0 };
            setSummary(nextSummary);
            onSummaryChange?.(nextSummary);
        } catch {
            setError('Failed to load CAPA variance records.');
        } finally {
            setLoading(false);
        }
    }, [status, severity, category, search, onSummaryChange]);

    useEffect(() => {
        const timer = setTimeout(() => {
            fetchVariances();
        }, 150);
        return () => clearTimeout(timer);
    }, [fetchVariances, refreshTick]);

    const handleDelete = async () => {
        if (!deleteTarget) return;
        setDeleting(true);
        setError('');
        try {
            await axios.delete(`/qmo/variances/${deleteTarget.id}`);
            setDeleteTarget(null);
            fetchVariances();
        } catch {
            setDeleteTarget(null);
            setError('Unable to delete that CAPA variance record. Please try again.');
        } finally {
            setDeleting(false);
        }
    };

    const displayedVariances = useMemo(() => {
        if (quickFilter === 'overdue') {
            return variances.filter((v) => v.is_overdue);
        }
        if (quickFilter === 'resolved_closed') {
            return variances.filter((v) => v.status === 'Resolved' || v.status === 'Closed');
        }
        return variances;
    }, [variances, quickFilter]);

    const handleTileClick = (mode) => {
        if (mode === 'all') {
            setQuickFilter('all');
            setStatus('all');
            return;
        }
        if (mode === 'Open' || mode === 'Under Review') {
            setQuickFilter('all');
            setStatus((prev) => (prev === mode ? 'all' : mode));
            return;
        }
        if (mode === 'overdue' || mode === 'resolved_closed') {
            setStatus('all');
            setQuickFilter((prev) => (prev === mode ? 'all' : mode));
        }
    };

    return (
        <div className="space-y-6">
            <div className="bg-white rounded-xl border border-slate-200 shadow-sm p-5 space-y-4">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h1 id="qmo-variances-heading" className="text-xl font-bold text-slate-900 tracking-tight">
                            Variance &amp; CAPA Log
                        </h1>
                        <p className="text-xs text-slate-600 mt-0.5">
                            Track Non-Conformance notes, root causes, and Corrective &amp; Preventive Actions across hospital units
                        </p>
                    </div>

                    <div className="flex flex-wrap items-center gap-2">
                        <a
                            href="/qmo/variances/csv"
                            className="px-3.5 py-2 min-h-[36px] inline-flex items-center rounded-lg border border-slate-300 bg-white text-xs font-bold text-slate-700 hover:bg-slate-50 transition-colors duration-150 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600"
                        >
                            Export CAPA CSV
                        </a>
                        <button
                            type="button"
                            onClick={() => onCreateNew()}
                            className="px-4 py-2 min-h-[36px] rounded-lg bg-teal-600 hover:bg-teal-700 text-white text-xs font-bold uppercase tracking-wider transition-colors duration-150 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600 focus-visible:ring-offset-2"
                        >
                            + Log Variance
                        </button>
                    </div>
                </div>

                {/* Interactive Summary KPI Strip */}
                <div className="grid grid-cols-2 sm:grid-cols-5 gap-3" role="group" aria-label="Quick CAPA status filters">
                    <button
                        type="button"
                        aria-pressed={status === 'all' && quickFilter === 'all'}
                        onClick={() => handleTileClick('all')}
                        className={`text-left rounded-lg bg-slate-50 border p-3 transition-colors duration-150 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600 ${
                            status === 'all' && quickFilter === 'all'
                                ? 'border-slate-400 ring-1 ring-slate-300'
                                : 'border-slate-200 hover:border-slate-300'
                        }`}
                    >
                        <div className="text-[11px] font-bold uppercase tracking-wider text-slate-600">Total Logged</div>
                        <div className="text-xl font-extrabold text-slate-900 font-mono tabular-nums mt-0.5">{summary.total}</div>
                    </button>

                    <button
                        type="button"
                        aria-pressed={status === 'Open'}
                        onClick={() => handleTileClick('Open')}
                        className={`text-left rounded-lg bg-rose-50/70 border p-3 transition-colors duration-150 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rose-600 ${
                            status === 'Open'
                                ? 'border-rose-400 ring-1 ring-rose-300'
                                : 'border-rose-200 hover:border-rose-300'
                        }`}
                    >
                        <div className="text-[11px] font-bold uppercase tracking-wider text-rose-800">Open</div>
                        <div className="text-xl font-extrabold text-rose-900 font-mono tabular-nums mt-0.5">{summary.open}</div>
                    </button>

                    <button
                        type="button"
                        aria-pressed={status === 'Under Review'}
                        onClick={() => handleTileClick('Under Review')}
                        className={`text-left rounded-lg bg-amber-50/70 border p-3 transition-colors duration-150 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-amber-600 ${
                            status === 'Under Review'
                                ? 'border-amber-400 ring-1 ring-amber-300'
                                : 'border-amber-200 hover:border-amber-300'
                        }`}
                    >
                        <div className="text-[11px] font-bold uppercase tracking-wider text-amber-800">Under Review</div>
                        <div className="text-xl font-extrabold text-amber-900 font-mono tabular-nums mt-0.5">{summary.under_review}</div>
                    </button>

                    <button
                        type="button"
                        aria-pressed={quickFilter === 'overdue'}
                        onClick={() => handleTileClick('overdue')}
                        className={`text-left rounded-lg bg-rose-50 border p-3 transition-colors duration-150 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rose-600 ${
                            quickFilter === 'overdue'
                                ? 'border-rose-500 ring-1 ring-rose-400'
                                : 'border-rose-300 hover:border-rose-400'
                        }`}
                    >
                        <div className="text-[11px] font-bold uppercase tracking-wider text-rose-800">Overdue</div>
                        <div className="text-xl font-extrabold text-rose-900 font-mono tabular-nums mt-0.5">{summary.overdue}</div>
                    </button>

                    <button
                        type="button"
                        aria-pressed={quickFilter === 'resolved_closed'}
                        onClick={() => handleTileClick('resolved_closed')}
                        className={`text-left rounded-lg bg-emerald-50/70 border p-3 transition-colors duration-150 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-emerald-600 ${
                            quickFilter === 'resolved_closed'
                                ? 'border-emerald-400 ring-1 ring-emerald-300'
                                : 'border-emerald-200 hover:border-emerald-300'
                        }`}
                    >
                        <div className="text-[11px] font-bold uppercase tracking-wider text-emerald-800">Resolved / Closed</div>
                        <div className="text-xl font-extrabold text-emerald-900 font-mono tabular-nums mt-0.5">{summary.resolved}</div>
                    </button>
                </div>

                {/* Filters */}
                <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3 pt-3 border-t border-slate-100">
                    <div>
                        <label htmlFor="qmo-var-search" className="sr-only">Search CAPA variances</label>
                        <input
                            id="qmo-var-search"
                            type="text"
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                            placeholder="Search ref code, patient, summary, owner..."
                            className="w-full rounded-lg border-slate-300 bg-slate-50 focus:bg-white text-sm text-slate-900 focus:border-teal-600 focus:ring-teal-600"
                        />
                    </div>
                    <div>
                        <label htmlFor="qmo-var-status" className="sr-only">Filter by status</label>
                        <select
                            id="qmo-var-status"
                            value={status}
                            onChange={(e) => {
                                setQuickFilter('all');
                                setStatus(e.target.value);
                            }}
                            className="w-full rounded-lg border-slate-300 bg-slate-50 focus:bg-white text-sm font-semibold text-slate-900 focus:border-teal-600 focus:ring-teal-600"
                        >
                            <option value="all">All Statuses</option>
                            {options.statuses.map((st) => (
                                <option key={st} value={st}>{st}</option>
                            ))}
                        </select>
                    </div>
                    <div>
                        <label htmlFor="qmo-var-severity" className="sr-only">Filter by severity</label>
                        <select
                            id="qmo-var-severity"
                            value={severity}
                            onChange={(e) => setSeverity(e.target.value)}
                            className="w-full rounded-lg border-slate-300 bg-slate-50 focus:bg-white text-sm font-semibold text-slate-900 focus:border-teal-600 focus:ring-teal-600"
                        >
                            <option value="all">All Severities</option>
                            {options.severities.map((sv) => (
                                <option key={sv} value={sv}>{sv}</option>
                            ))}
                        </select>
                    </div>
                    <div>
                        <label htmlFor="qmo-var-category" className="sr-only">Filter by category</label>
                        <select
                            id="qmo-var-category"
                            value={category}
                            onChange={(e) => setCategory(e.target.value)}
                            className="w-full rounded-lg border-slate-300 bg-slate-50 focus:bg-white text-sm font-semibold text-slate-900 focus:border-teal-600 focus:ring-teal-600"
                        >
                            <option value="all">All Categories</option>
                            {options.categories.map((c) => (
                                <option key={c} value={c}>{c}</option>
                            ))}
                        </select>
                    </div>
                </div>
            </div>

            {error && (
                <div role="alert" className="bg-rose-50 border border-rose-200 text-rose-900 rounded-xl p-4 flex items-center justify-between gap-3 text-xs font-bold">
                    <span>{error}</span>
                    <button
                        type="button"
                        onClick={fetchVariances}
                        className="px-3 py-1 rounded-lg border border-rose-300 bg-white text-xs font-bold text-rose-800 hover:bg-rose-100 transition-colors"
                    >
                        Retry
                    </button>
                </div>
            )}

            <div className="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
                <div className="overflow-x-auto">
                    <table aria-labelledby="qmo-variances-heading" className="min-w-full divide-y divide-slate-200 text-xs">
                        <thead className="bg-slate-50 text-[11px] font-bold uppercase tracking-wider text-slate-600">
                            <tr>
                                <th scope="col" className="px-4 py-3 text-left">Ref / Logged</th>
                                <th scope="col" className="px-3 py-3 text-left">Severity &amp; Status</th>
                                <th scope="col" className="px-3 py-3 text-left">Unit &amp; Category</th>
                                <th scope="col" className="px-3 py-3 text-left">Variance &amp; CAPA</th>
                                <th scope="col" className="px-3 py-3 text-left">Owner / Due</th>
                                <th scope="col" className="px-4 py-3 text-right">Actions</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100 bg-white">
                            {loading ? (
                                <tr>
                                    <td colSpan={6} className="px-4 py-8 text-center text-sm text-slate-600">
                                        Loading CAPA variance log...
                                    </td>
                                </tr>
                            ) : displayedVariances.length === 0 ? (
                                <tr>
                                    <td colSpan={6} className="px-4 py-8 text-center text-sm text-slate-600 italic">
                                        No quality variances logged matching these filters.
                                    </td>
                                </tr>
                            ) : (
                                displayedVariances.map((v) => (
                                    <tr key={v.id} className="hover:bg-slate-50/70 align-top">
                                        <td className="px-4 py-3 whitespace-nowrap">
                                            <div className="font-mono tabular-nums font-bold text-slate-900">{v.reference_code}</div>
                                            <div className="text-[11px] text-slate-600">{v.created_at_formatted}</div>
                                            <div className="text-[11px] text-slate-600">by {v.created_by_name}</div>
                                        </td>
                                        <td className="px-3 py-3 whitespace-nowrap space-y-1">
                                            <div>
                                                <span className={`inline-flex px-2 py-0.5 rounded-full border text-[11px] font-bold ${
                                                    SEVERITY_BADGE[v.severity] || SEVERITY_BADGE.Medium
                                                }`}>
                                                    {v.severity}
                                                </span>
                                            </div>
                                            <div>
                                                <span className={`inline-flex px-2 py-0.5 rounded-full border text-[11px] font-bold ${
                                                    STATUS_BADGE[v.status] || STATUS_BADGE.Open
                                                }`}>
                                                    {v.status}
                                                </span>
                                            </div>
                                        </td>
                                        <td className="px-3 py-3">
                                            <div className="font-bold text-slate-900">{v.department || v.room_ward || 'Hospital-wide'}</div>
                                            <div className="text-[11px] text-slate-600">{v.category}</div>
                                            {v.patient_name && (
                                                <div className="text-[11px] font-mono tabular-nums text-slate-600 mt-0.5">
                                                    {v.patient_name} {v.hospital_number ? `(#${v.hospital_number})` : ''}
                                                </div>
                                            )}
                                        </td>
                                        <td className="px-3 py-3 max-w-md space-y-1 text-sm leading-relaxed">
                                            <div className="font-bold text-slate-900">{v.summary}</div>
                                            {v.root_cause && (
                                                <div className="text-xs text-slate-700">
                                                    <span className="font-bold text-slate-800">Root Cause:</span> {v.root_cause}
                                                </div>
                                            )}
                                            {v.corrective_action && (
                                                <div className="text-xs text-teal-800">
                                                    <span className="font-bold">CAPA:</span> {v.corrective_action}
                                                </div>
                                            )}
                                            {v.resolution_notes && (
                                                <div className="text-xs text-emerald-800">
                                                    <span className="font-bold">Resolution:</span> {v.resolution_notes}
                                                </div>
                                            )}
                                        </td>
                                        <td className="px-3 py-3 whitespace-nowrap">
                                            <div className="font-semibold text-slate-800">{v.assigned_to || 'Unassigned'}</div>
                                            {v.due_date && (
                                                <div className={`text-[11px] font-mono tabular-nums ${v.is_overdue ? 'text-rose-700 font-bold' : 'text-slate-600'}`}>
                                                    Due: {v.due_date}{v.is_overdue ? ' (Overdue)' : ''}
                                                </div>
                                            )}
                                        </td>
                                        <td className="px-4 py-3 text-right whitespace-nowrap">
                                            <div className="inline-flex items-center gap-2">
                                                <button
                                                    type="button"
                                                    aria-label={`Edit variance ${v.reference_code}`}
                                                    onClick={() => onEditVariance(v)}
                                                    className="px-3 py-1.5 min-h-[32px] rounded-lg border border-slate-300 bg-white text-[11px] font-bold text-slate-700 hover:bg-slate-50 transition-colors duration-150 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600"
                                                >
                                                    Edit
                                                </button>
                                                <button
                                                    type="button"
                                                    aria-label={`Delete variance ${v.reference_code}`}
                                                    onClick={() => setDeleteTarget(v)}
                                                    className="px-3 py-1.5 min-h-[32px] rounded-lg border border-rose-200 bg-rose-50 text-[11px] font-bold text-rose-700 hover:bg-rose-100 transition-colors duration-150 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rose-600"
                                                >
                                                    Delete
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                ))
                            )}
                        </tbody>
                    </table>
                </div>
            </div>

            <ConfirmDialog
                show={Boolean(deleteTarget)}
                onClose={() => setDeleteTarget(null)}
                onConfirm={handleDelete}
                title="Delete CAPA Variance Record"
                message={`Delete ${deleteTarget?.reference_code || ''}? This only removes the QMO variance entry and does not affect patient clearance records.`}
                confirmLabel="Delete Variance"
                tone="danger"
                loading={deleting}
            />
        </div>
    );
}
