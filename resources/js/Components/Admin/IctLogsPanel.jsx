import { useState, useEffect, useCallback } from 'react';
import axios from 'axios';

const LEVEL_BADGE = {
    ERROR: 'bg-rose-50 text-rose-800 border-rose-200',
    CRITICAL: 'bg-rose-600 text-white border-rose-600',
    WARNING: 'bg-amber-50 text-amber-800 border-amber-200',
    INFO: 'bg-sky-50 text-sky-800 border-sky-200',
    DEBUG: 'bg-slate-100 text-slate-600 border-slate-200',
};

export default function IctLogsPanel() {
    const [subTab, setSubTab] = useState('audit'); // 'audit' | 'error'

    // Audit Logs
    const [auditAction, setAuditAction] = useState('all');
    const [auditSearch, setAuditSearch] = useState('');
    const [auditLogs, setAuditLogs] = useState([]);
    const [loadingAudit, setLoadingAudit] = useState(true);

    // Error Logs
    const [errorLevel, setErrorLevel] = useState('all');
    const [errorLogs, setErrorLogs] = useState([]);
    const [logFileSizeKb, setLogFileSizeKb] = useState(0);
    const [loadingErrors, setLoadingErrors] = useState(false);

    const fetchAuditLogs = useCallback(async () => {
        setLoadingAudit(true);
        try {
            const params = new URLSearchParams();
            if (auditAction !== 'all') params.set('action', auditAction);
            if (auditSearch.trim()) params.set('search', auditSearch.trim());
            const res = await axios.get(`/admin/audit-logs?${params.toString()}`);
            setAuditLogs(res.data?.logs || []);
        } finally {
            setLoadingAudit(false);
        }
    }, [auditAction, auditSearch]);

    const fetchErrorLogs = useCallback(async () => {
        setLoadingErrors(true);
        try {
            const params = new URLSearchParams({ level: errorLevel, limit: '100' });
            const res = await axios.get(`/admin/error-logs?${params.toString()}`);
            setErrorLogs(res.data?.entries || []);
            setLogFileSizeKb(res.data?.file_size_kb || 0);
        } finally {
            setLoadingErrors(false);
        }
    }, [errorLevel]);

    useEffect(() => {
        if (subTab !== 'audit') return undefined;
        const timer = setTimeout(fetchAuditLogs, 180);
        return () => clearTimeout(timer);
    }, [subTab, fetchAuditLogs]);

    useEffect(() => {
        if (subTab !== 'error') return;
        fetchErrorLogs();
    }, [subTab, fetchErrorLogs]);

    return (
        <div className="space-y-5">
            <div className="bg-white rounded-xl border border-slate-200 shadow-sm p-5 flex flex-wrap items-center justify-between gap-4">
                <div>
                    <h1 className="text-lg font-extrabold text-slate-900 tracking-tight">
                        ICT Audit &amp; Application Logs
                    </h1>
                    <p className="text-xs text-slate-500 mt-0.5">
                        Tracks ICT security/configuration changes and reads recent server log entries without shell access
                    </p>
                </div>

                <div className="inline-flex p-1 bg-slate-100 rounded-lg border border-slate-200">
                    <button
                        type="button"
                        onClick={() => setSubTab('audit')}
                        className={`px-3.5 py-1.5 rounded-md text-xs font-bold transition-colors ${
                            subTab === 'audit' ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-600 hover:text-slate-900'
                        }`}
                    >
                        ICT Security Audit Log
                    </button>
                    <button
                        type="button"
                        onClick={() => setSubTab('error')}
                        className={`px-3.5 py-1.5 rounded-md text-xs font-bold transition-colors ${
                            subTab === 'error' ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-600 hover:text-slate-900'
                        }`}
                    >
                        Laravel Error Log
                    </button>
                </div>
            </div>

            {subTab === 'audit' ? (
                <div className="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
                    <div className="p-4 bg-slate-50 border-b border-slate-200 flex flex-wrap items-center justify-between gap-3">
                        <div className="flex flex-wrap gap-2">
                            <select
                                aria-label="Filter audit action category"
                                value={auditAction}
                                onChange={(e) => setAuditAction(e.target.value)}
                                className="rounded-lg border-slate-300 bg-white text-xs font-bold text-slate-700 focus:border-teal-500 focus:ring-teal-500"
                            >
                                <option value="all">All Actions</option>
                                <option value="user.">User &amp; Session Changes</option>
                                <option value="department.">Department &amp; Ward Config</option>
                                <option value="holiday.">Holiday Config</option>
                                <option value="transaction.">Transaction Overrides</option>
                                <option value="announcement.">Banner Updates</option>
                                <option value="backup.">Backup Exports</option>
                            </select>
                            <input
                                type="text"
                                value={auditSearch}
                                onChange={(e) => setAuditSearch(e.target.value)}
                                placeholder="Search actor, summary, target, IP..."
                                className="w-64 rounded-lg border-slate-300 bg-white text-xs focus:border-teal-500 focus:ring-teal-500"
                            />
                        </div>
                        <button
                            type="button"
                            onClick={fetchAuditLogs}
                            className="px-3 py-1.5 rounded-lg border border-slate-300 bg-white text-xs font-bold text-slate-700 hover:bg-slate-50"
                        >
                            Refresh
                        </button>
                    </div>

                    <div className="overflow-x-auto">
                        <table className="min-w-full divide-y divide-slate-200 text-xs">
                            <thead className="bg-slate-50 text-[11px] font-bold uppercase tracking-wider text-slate-500">
                                <tr>
                                    <th className="px-4 py-3 text-left">Timestamp</th>
                                    <th className="px-3 py-3 text-left">Actor &amp; IP</th>
                                    <th className="px-3 py-3 text-left">Action</th>
                                    <th className="px-4 py-3 text-left">Summary</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100 bg-white">
                                {loadingAudit ? (
                                    <tr>
                                        <td colSpan={4} className="px-4 py-8 text-center text-slate-500">
                                            Loading ICT audit trail...
                                        </td>
                                    </tr>
                                ) : auditLogs.length === 0 ? (
                                    <tr>
                                        <td colSpan={4} className="px-4 py-8 text-center text-slate-500 italic">
                                            No ICT audit events recorded yet.
                                        </td>
                                    </tr>
                                ) : (
                                    auditLogs.map((log) => (
                                        <tr key={log.id} className="hover:bg-slate-50/70 align-top">
                                            <td className="px-4 py-3 font-mono tabular-nums text-slate-600 whitespace-nowrap">
                                                {log.created_at_formatted}
                                            </td>
                                            <td className="px-3 py-3 whitespace-nowrap">
                                                <div className="font-bold text-slate-900">{log.actor_name}</div>
                                                <div className="font-mono text-[11px] text-slate-500">{log.ip_address || '—'}</div>
                                            </td>
                                            <td className="px-3 py-3 whitespace-nowrap">
                                                <span className="inline-flex px-2 py-0.5 rounded bg-slate-100 border border-slate-200 font-mono text-[11px] font-bold text-slate-700">
                                                    {log.action}
                                                </span>
                                            </td>
                                            <td className="px-4 py-3 text-slate-700">{log.summary}</td>
                                        </tr>
                                    ))
                                )}
                            </tbody>
                        </table>
                    </div>
                </div>
            ) : (
                <div className="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
                    <div className="p-4 bg-slate-50 border-b border-slate-200 flex flex-wrap items-center justify-between gap-3">
                        <div className="flex items-center gap-3">
                            <select
                                aria-label="Filter log level"
                                value={errorLevel}
                                onChange={(e) => setErrorLevel(e.target.value)}
                                className="rounded-lg border-slate-300 bg-white text-xs font-bold text-slate-700 focus:border-teal-500 focus:ring-teal-500"
                            >
                                <option value="all">All Levels</option>
                                <option value="ERROR">Errors Only</option>
                                <option value="WARNING">Warnings Only</option>
                                <option value="INFO">Info Only</option>
                            </select>
                            <span className="text-xs text-slate-500 font-mono">
                                laravel.log: {logFileSizeKb} KB (showing trailing entries)
                            </span>
                        </div>
                        <button
                            type="button"
                            onClick={fetchErrorLogs}
                            className="px-3 py-1.5 rounded-lg border border-slate-300 bg-white text-xs font-bold text-slate-700 hover:bg-slate-50"
                        >
                            Refresh
                        </button>
                    </div>

                    <div className="divide-y divide-slate-100 max-h-[520px] overflow-y-auto">
                        {loadingErrors ? (
                            <div className="p-8 text-center text-xs text-slate-500">
                                Reading laravel.log tail...
                            </div>
                        ) : errorLogs.length === 0 ? (
                            <div className="p-8 text-center text-xs text-slate-500 italic">
                                No matching entries in trailing log buffer.
                            </div>
                        ) : (
                            errorLogs.map((entry, idx) => (
                                <div key={`${entry.timestamp}-${idx}`} className="p-3.5 hover:bg-slate-50/70 space-y-1">
                                    <div className="flex flex-wrap items-center gap-2">
                                        <span className={`px-2 py-0.5 rounded-full border text-[11px] font-bold ${
                                            LEVEL_BADGE[entry.level] || LEVEL_BADGE.DEBUG
                                        }`}>
                                            {entry.level}
                                        </span>
                                        <span className="font-mono text-[11px] text-slate-600">{entry.timestamp}</span>
                                        <span className="font-mono text-[11px] text-slate-500">({entry.env})</span>
                                    </div>
                                    <div className="text-xs font-mono text-slate-800 break-words">
                                        {entry.message}
                                    </div>
                                </div>
                            ))
                        )}
                    </div>
                </div>
            )}
        </div>
    );
}
