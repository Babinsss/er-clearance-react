import { useState, useEffect, useCallback } from 'react';
import axios from 'axios';

const EVENT_TYPE_OPTIONS = [
    { key: 'all', label: 'All Exceptions' },
    { key: 'rerouted', label: 'Reroutes' },
    { key: 'cancelled', label: 'Cancelled' },
    { key: 'stalled', label: 'Stalled Active' },
    { key: 'admin_override', label: 'Admin Overrides' },
    { key: 'off_hours_cac', label: 'Off-Hours CAC' },
    { key: 'discharge_slip_exception', label: 'F01/F02 Exceptions' },
];

const EVENT_BADGE = {
    rerouted: 'bg-amber-50 text-amber-800 border-amber-200',
    cancelled: 'bg-rose-50 text-rose-800 border-rose-200',
    stalled: 'bg-rose-50 text-rose-900 border-rose-300',
    admin_override: 'bg-sky-50 text-sky-800 border-sky-200',
    off_hours_cac: 'bg-slate-100 text-slate-700 border-slate-300',
    discharge_slip_exception: 'bg-amber-50 text-amber-900 border-amber-200',
};

export default function QmoAuditFeedPanel({ onFlagVariance }) {
    const [eventType, setEventType] = useState('all');
    const [stalledHours, setStalledHours] = useState(2);
    const [dateFrom, setDateFrom] = useState('');
    const [dateTo, setDateTo] = useState('');
    const [search, setSearch] = useState('');
    const [loading, setLoading] = useState(true);
    const [events, setEvents] = useState([]);
    const [counts, setCounts] = useState({});
    const [error, setError] = useState('');

    const loadAuditFeed = useCallback(async () => {
        setLoading(true);
        setError('');
        try {
            const params = new URLSearchParams();
            params.set('event_type', eventType);
            params.set('stalled_hours', String(stalledHours));
            if (dateFrom) params.set('date_from', dateFrom);
            if (dateTo) params.set('date_to', dateTo);
            if (search.trim()) params.set('search', search.trim());

            const res = await axios.get(`/qmo/audit-feed?${params.toString()}`);
            setEvents(res.data?.events || []);
            setCounts(res.data?.counts || {});
        } catch {
            setError('Failed to load audit trail events.');
        } finally {
            setLoading(false);
        }
    }, [eventType, stalledHours, dateFrom, dateTo, search]);

    useEffect(() => {
        const timer = setTimeout(() => {
            loadAuditFeed();
        }, 200);
        return () => clearTimeout(timer);
    }, [loadAuditFeed]);

    return (
        <div className="space-y-5">
            <div className="bg-white rounded-xl border border-slate-200 shadow-sm p-5 space-y-4">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h1 className="text-lg font-extrabold text-slate-900 tracking-tight">
                            Exception &amp; Audit Trail Feed
                        </h1>
                        <p className="text-xs text-slate-500 mt-0.5">
                            Tracks reroutes, cancellations, stalled queues, admin overrides, off-hours CAC clears, and F01/F02 slip changes
                        </p>
                    </div>
                    <button
                        type="button"
                        onClick={loadAuditFeed}
                        className="px-3.5 py-2 rounded-lg border border-slate-300 bg-white text-xs font-bold text-slate-700 hover:bg-slate-50"
                    >
                        Refresh Feed
                    </button>
                </div>

                {/* Filter Chips */}
                <div className="flex flex-wrap gap-2">
                    {EVENT_TYPE_OPTIONS.map((opt) => {
                        const active = eventType === opt.key;
                        return (
                            <button
                                key={opt.key}
                                type="button"
                                onClick={() => setEventType(opt.key)}
                                className={`inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full text-xs font-bold border transition-colors ${
                                    active
                                        ? 'bg-slate-900 text-white border-slate-900'
                                        : 'bg-slate-50 text-slate-700 border-slate-200 hover:bg-slate-100'
                                }`}
                            >
                                <span>{opt.label}</span>
                                {counts[opt.key] !== undefined && (
                                    <span className={`px-1.5 py-0.2 rounded-full text-[10px] font-mono ${
                                        active ? 'bg-white/20 text-white' : 'bg-slate-200 text-slate-700'
                                    }`}>
                                        {counts[opt.key]}
                                    </span>
                                )}
                            </button>
                        );
                    })}
                </div>

                {/* Secondary Filters */}
                <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3 pt-2 border-t border-slate-100">
                    <div>
                        <label className="block text-[11px] font-bold uppercase tracking-wider text-slate-500 mb-1">
                            Search Patient / Actor / Code
                        </label>
                        <input
                            type="text"
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                            placeholder="Name, Hosp #, enccode, actor..."
                            className="w-full rounded-lg border-slate-300 bg-slate-50 text-xs focus:border-teal-500 focus:ring-teal-500"
                        />
                    </div>
                    <div>
                        <label className="block text-[11px] font-bold uppercase tracking-wider text-slate-500 mb-1">
                            From Date
                        </label>
                        <input
                            type="date"
                            value={dateFrom}
                            onChange={(e) => setDateFrom(e.target.value)}
                            className="w-full rounded-lg border-slate-300 bg-slate-50 text-xs focus:border-teal-500 focus:ring-teal-500"
                        />
                    </div>
                    <div>
                        <label className="block text-[11px] font-bold uppercase tracking-wider text-slate-500 mb-1">
                            To Date
                        </label>
                        <input
                            type="date"
                            value={dateTo}
                            onChange={(e) => setDateTo(e.target.value)}
                            className="w-full rounded-lg border-slate-300 bg-slate-50 text-xs focus:border-teal-500 focus:ring-teal-500"
                        />
                    </div>
                    <div>
                        <label className="block text-[11px] font-bold uppercase tracking-wider text-slate-500 mb-1">
                            Stalled Threshold
                        </label>
                        <select
                            value={stalledHours}
                            onChange={(e) => setStalledHours(Number(e.target.value))}
                            className="w-full rounded-lg border-slate-300 bg-slate-50 text-xs font-bold focus:border-teal-500 focus:ring-teal-500"
                        >
                            <option value={2}>2+ hours</option>
                            <option value={6}>6+ hours</option>
                            <option value={12}>12+ hours</option>
                            <option value={24}>24+ hours</option>
                        </select>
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
                                <th className="px-4 py-3 text-left">Timestamp</th>
                                <th className="px-3 py-3 text-left">Event</th>
                                <th className="px-3 py-3 text-left">Patient / Encounter</th>
                                <th className="px-3 py-3 text-left">Unit / Ward</th>
                                <th className="px-3 py-3 text-left">Actor</th>
                                <th className="px-3 py-3 text-left">Details</th>
                                <th className="px-4 py-3 text-right">Action</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100 bg-white">
                            {loading ? (
                                <tr>
                                    <td colSpan={7} className="px-4 py-8 text-center text-slate-400">
                                        Loading audit trail...
                                    </td>
                                </tr>
                            ) : events.length === 0 ? (
                                <tr>
                                    <td colSpan={7} className="px-4 py-8 text-center text-slate-400 italic">
                                        No exception events match the current filters.
                                    </td>
                                </tr>
                            ) : (
                                events.map((ev) => (
                                    <tr key={ev.id} className="hover:bg-slate-50/70 align-top">
                                        <td className="px-4 py-3 font-mono tabular-nums text-slate-600 whitespace-nowrap">
                                            {ev.occurred_at_formatted}
                                        </td>
                                        <td className="px-3 py-3 whitespace-nowrap">
                                            <span className={`inline-flex px-2.5 py-0.5 rounded-full border text-[11px] font-bold ${
                                                EVENT_BADGE[ev.event_type] || 'bg-slate-100 text-slate-700 border-slate-200'
                                            }`}>
                                                {ev.event_label}
                                            </span>
                                        </td>
                                        <td className="px-3 py-3">
                                            <div className="font-bold text-slate-900">{ev.patient_name}</div>
                                            <div className="font-mono text-[11px] text-slate-500">
                                                #{ev.hospital_number} &middot; {ev.enccode}
                                            </div>
                                        </td>
                                        <td className="px-3 py-3 text-slate-700">
                                            <div className="font-semibold">{ev.department}</div>
                                            <div className="text-[11px] text-slate-500">{ev.room_ward}</div>
                                        </td>
                                        <td className="px-3 py-3 font-semibold text-slate-800 whitespace-nowrap">
                                            {ev.actor}
                                        </td>
                                        <td className="px-3 py-3 text-slate-600 max-w-sm">
                                            {ev.details}
                                        </td>
                                        <td className="px-4 py-3 text-right whitespace-nowrap">
                                            <button
                                                type="button"
                                                onClick={() => onFlagVariance({
                                                    enccode: ev.enccode,
                                                    hospital_number: ev.hospital_number !== '—' ? ev.hospital_number : '',
                                                    patient_name: ev.patient_name,
                                                    room_ward: ev.room_ward !== '—' ? ev.room_ward : '',
                                                    department: ev.department,
                                                    category: ev.suggested_category,
                                                    severity: ev.severity_hint,
                                                    summary: `${ev.event_label}: ${ev.details}`.slice(0, 240),
                                                })}
                                                className="px-2.5 py-1 rounded-lg bg-white border border-slate-300 text-[11px] font-bold text-slate-700 hover:bg-teal-50 hover:text-teal-800 hover:border-teal-300"
                                            >
                                                Flag Variance
                                            </button>
                                        </td>
                                    </tr>
                                ))
                            )}
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    );
}
