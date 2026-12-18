import { useState, useEffect, useCallback } from 'react';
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

    const [loading, setLoading] = useState(true);
    const [variances, setVariances] = useState([]);
    const [summary, setSummary] = useState({ total: 0, open: 0, under_review: 0, resolved: 0, overdue: 0 });
    const [deleteTarget, setDeleteTarget] = useState(null);
    const [deleting, setDeleting] = useState(false);

    const fetchVariances = useCallback(async () => {
        setLoading(true);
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
        try {
            await axios.delete(`/qmo/variances/${deleteTarget.id}`);
            setDeleteTarget(null);
            fetchVariances();
        } finally {
            setDeleting(false);
        }
    };

    return (
        <div className="space-y-5">
            <div className="bg-white rounded-xl border border-slate-200 shadow-sm p-5 space-y-4">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h1 className="text-lg font-extrabold text-slate-900 tracking-tight">
                            Variance &amp; CAPA Log
                        </h1>
                        <p className="text-xs text-slate-500 mt-0.5">
                            Track Non-Conformance notes, root causes, and Corrective &amp; Preventive Actions across hospital units
                        </p>
                    </div>

                    <div className="flex flex-wrap items-center gap-2">
                        <a
                            href="/qmo/variances/csv"
                            className="px-3.5 py-2 rounded-lg border border-slate-300 bg-white text-xs font-bold text-slate-700 hover:bg-slate-50"
                        >
                            Export CAPA CSV
                        </a>
                        <button
                            type="button"
                            onClick={() => onCreateNew()}
                            className="px-4 py-2 rounded-lg bg-teal-600 hover:bg-teal-700 text-white text-xs font-bold uppercase tracking-wider"
                        >
                            + Log Variance
                        </button>
                    </div>
                </div>

                {/* Summary KPI Strip */}
                <div className="grid grid-cols-2 sm:grid-cols-5 gap-3">
                    <div className="rounded-lg bg-slate-50 border border-slate-200 p-3">
                        <div className="text-[10px] font-bold uppercase tracking-wider text-slate-500">Total Logged</div>
                        <div className="text-xl font-extrabold text-slate-900 font-mono tabular-nums mt-0.5">{summary.total}</div>
                    </div>
                    <div className="rounded-lg bg-rose-50/60 border border-rose-200 p-3">
                        <div className="text-[10px] font-bold uppercase tracking-wider text-rose-700">Open</div>
                        <div className="text-xl font-extrabold text-rose-800 font-mono tabular-nums mt-0.5">{summary.open}</div>
                    </div>
                    <div className="rounded-lg bg-amber-50/60 border border-amber-200 p-3">
                        <div className="text-[10px] font-bold uppercase tracking-wider text-amber-700">Under Review</div>
                        <div className="text-xl font-extrabold text-amber-800 font-mono tabular-nums mt-0.5">{summary.under_review}</div>
                    </div>
                    <div className="rounded-lg bg-rose-50 border border-rose-300 p-3">
                        <div className="text-[10px] font-bold uppercase tracking-wider text-rose-800">Overdue</div>
                        <div className="text-xl font-extrabold text-rose-900 font-mono tabular-nums mt-0.5">{summary.overdue}</div>
                    </div>
                    <div className="rounded-lg bg-emerald-50/60 border border-emerald-200 p-3">
                        <div className="text-[10px] font-bold uppercase tracking-wider text-emerald-700">Resolved / Closed</div>
                        <div className="text-xl font-extrabold text-emerald-800 font-mono tabular-nums mt-0.5">{summary.resolved}</div>
                    </div>
                </div>

                {/* Filters */}
                <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3 pt-2 border-t border-slate-100">
                    <input
                        type="text"
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                        placeholder="Search ref code, patient, summary, owner..."
                        className="rounded-lg border-slate-300 bg-slate-50 text-xs focus:border-teal-500 focus:ring-teal-500"
                    />
                    <select
                        value={status}
                        onChange={(e) => setStatus(e.target.value)}
                        className="rounded-lg border-slate-300 bg-slate-50 text-xs font-bold focus:border-teal-500 focus:ring-teal-500"
                    >
                        <option value="all">All Statuses</option>
                        {options.statuses.map((st) => (
                            <option key={st} value={st}>{st}</option>
                        ))}
                    </select>
                    <select
                        value={severity}
                        onChange={(e) => setSeverity(e.target.value)}
                        className="rounded-lg border-slate-300 bg-slate-50 text-xs font-bold focus:border-teal-500 focus:ring-teal-500"
                    >
                        <option value="all">All Severities</option>
                        {options.severities.map((sv) => (
                            <option key={sv} value={sv}>{sv}</option>
                        ))}
                    </select>
                    <select
                        value={category}
                        onChange={(e) => setCategory(e.target.value)}
                        className="rounded-lg border-slate-300 bg-slate-50 text-xs font-bold focus:border-teal-500 focus:ring-teal-500"
                    >
                        <option value="all">All Categories</option>
                        {options.categories.map((c) => (
                            <option key={c} value={c}>{c}</option>
                        ))}
                    </select>
                </div>
            </div>

            <div className="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
                <div className="overflow-x-auto">
                    <table className="min-w-full divide-y divide-slate-200 text-xs">
                        <thead className="bg-slate-50 text-[11px] font-bold uppercase tracking-wider text-slate-500">
                            <tr>
                                <th className="px-4 py-3 text-left">Ref / Logged</th>
                                <th className="px-3 py-3 text-left">Severity &amp; Status</th>
                                <th className="px-3 py-3 text-left">Unit &amp; Category</th>
                                <th className="px-3 py-3 text-left">Variance &amp; CAPA</th>
                                <th className="px-3 py-3 text-left">Owner / Due</th>
                                <th className="px-4 py-3 text-right">Actions</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100 bg-white">
                            {loading ? (
                                <tr>
                                    <td colSpan={6} className="px-4 py-8 text-center text-slate-400">
                                        Loading CAPA variance log...
                                    </td>
                                </tr>
                            ) : variances.length === 0 ? (
                                <tr>
                                    <td colSpan={6} className="px-4 py-8 text-center text-slate-400 italic">
                                        No quality variances logged matching these filters.
                                    </td>
                                </tr>
                            ) : (
                                variances.map((v) => (
                                    <tr key={v.id} className="hover:bg-slate-50/70 align-top">
                                        <td className="px-4 py-3 whitespace-nowrap">
                                            <div className="font-mono font-bold text-slate-900">{v.reference_code}</div>
                                            <div className="text-[11px] text-slate-500">{v.created_at_formatted}</div>
                                            <div className="text-[11px] text-slate-400">by {v.created_by_name}</div>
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
                                                <div className="text-[11px] font-mono text-slate-500 mt-0.5">
                                                    {v.patient_name} {v.hospital_number ? `(#${v.hospital_number})` : ''}
                                                </div>
                                            )}
                                        </td>
                                        <td className="px-3 py-3 max-w-md space-y-1">
                                            <div className="font-bold text-slate-900">{v.summary}</div>
                                            {v.root_cause && (
                                                <div className="text-[11px] text-slate-600">
                                                    <span className="font-bold text-slate-700">Root Cause:</span> {v.root_cause}
                                                </div>
                                            )}
                                            {v.corrective_action && (
                                                <div className="text-[11px] text-teal-800">
                                                    <span className="font-bold">CAPA:</span> {v.corrective_action}
                                                </div>
                                            )}
                                            {v.resolution_notes && (
                                                <div className="text-[11px] text-emerald-800">
                                                    <span className="font-bold">Resolution:</span> {v.resolution_notes}
                                                </div>
                                            )}
                                        </td>
                                        <td className="px-3 py-3 whitespace-nowrap">
                                            <div className="font-semibold text-slate-800">{v.assigned_to || 'Unassigned'}</div>
                                            {v.due_date && (
                                                <div className={`text-[11px] font-mono ${v.is_overdue ? 'text-rose-700 font-bold' : 'text-slate-500'}`}>
                                                    Due: {v.due_date}{v.is_overdue ? ' (Overdue)' : ''}
                                                </div>
                                            )}
                                        </td>
                                        <td className="px-4 py-3 text-right whitespace-nowrap space-x-1.5">
                                            <button
                                                type="button"
                                                onClick={() => onEditVariance(v)}
                                                className="px-2.5 py-1 rounded-lg border border-slate-300 bg-white text-[11px] font-bold text-slate-700 hover:bg-slate-50"
                                            >
                                                Edit
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() => setDeleteTarget(v)}
                                                className="px-2.5 py-1 rounded-lg border border-rose-200 bg-rose-50 text-[11px] font-bold text-rose-700 hover:bg-rose-100"
                                            >
                                                Delete
                                            </button>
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
