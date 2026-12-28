import { useState, useEffect, useMemo } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import axios from 'axios';

function StatusDot({ ok, label }) {
    const tone = ok === true
        ? 'bg-emerald-50 text-emerald-800 border-emerald-200'
        : ok === false
            ? 'bg-rose-50 text-rose-800 border-rose-200'
            : 'bg-slate-100 text-slate-700 border-slate-200';
    return (
        <span className={`inline-flex items-center px-2 py-0.5 rounded-full border text-[11px] font-bold ${tone}`}>
            {label}
        </span>
    );
}

export default function IctOperationsPanel({
    initialHealth = null,
    initialAnnouncement = null,
    departments = [],
    onOpenDepartments,
    onToast,
}) {
    const { ictDemo } = usePage().props;
    const isDemoActive = Boolean(ictDemo?.active);
    const demoMaintenance = ictDemo?.maintenance || {
        active: false,
        scope: 'all',
        departments: [],
        title: '',
        message: '',
        eta: '',
    };

    const [health, setHealth] = useState(initialHealth);
    const [refreshing, setRefreshing] = useState(false);
    const [runningPing, setRunningPing] = useState(false);

    const [maintenanceForm, setMaintenanceForm] = useState({
        active: Boolean(demoMaintenance.active),
        scope: demoMaintenance.scope === 'selected' ? 'selected' : 'all',
        departments: Array.isArray(demoMaintenance.departments) ? demoMaintenance.departments : [],
        title: demoMaintenance.title || 'Scheduled System Maintenance',
        message: demoMaintenance.message || 'RMPH Clearance is temporarily paused while ICT performs system and iHOMIS maintenance.',
        eta: demoMaintenance.eta || '',
    });
    const [maintenanceError, setMaintenanceError] = useState('');
    const [savingMaintenance, setSavingMaintenance] = useState(false);
    const [togglingDemoForMaintenance, setTogglingDemoForMaintenance] = useState(false);

    const [bannerForm, setBannerForm] = useState({
        is_active: Boolean(initialAnnouncement?.is_active),
        tone: initialAnnouncement?.tone || 'info',
        title: initialAnnouncement?.title || '',
        message: initialAnnouncement?.message || '',
        expires_at: initialAnnouncement?.expires_at || '',
    });
    const [savingBanner, setSavingBanner] = useState(false);
    const [bannerError, setBannerError] = useState('');

    useEffect(() => {
        if (initialHealth) setHealth(initialHealth);
    }, [initialHealth]);

    useEffect(() => {
        if (initialAnnouncement) {
            setBannerForm({
                is_active: Boolean(initialAnnouncement.is_active),
                tone: initialAnnouncement.tone || 'info',
                title: initialAnnouncement.title || '',
                message: initialAnnouncement.message || '',
                expires_at: initialAnnouncement.expires_at || '',
            });
        }
    }, [initialAnnouncement]);

    useEffect(() => {
        setMaintenanceForm({
            active: Boolean(demoMaintenance.active),
            scope: demoMaintenance.scope === 'selected' ? 'selected' : 'all',
            departments: Array.isArray(demoMaintenance.departments) ? demoMaintenance.departments : [],
            title: demoMaintenance.title || 'Scheduled System Maintenance',
            message: demoMaintenance.message || 'RMPH Clearance is temporarily paused while ICT performs system and iHOMIS maintenance.',
            eta: demoMaintenance.eta || '',
        });
        setMaintenanceError('');
    }, [
        demoMaintenance.active,
        demoMaintenance.scope,
        JSON.stringify(demoMaintenance.departments || []),
        demoMaintenance.title,
        demoMaintenance.message,
        demoMaintenance.eta,
    ]);

    const groupedMaintenanceDepartments = useMemo(() => {
        const groups = {
            Ward: [],
            'Cost Center': [],
            Management: [],
        };
        const seen = new Set();
        const addDept = (name, category) => {
            const clean = (name || '').trim();
            if (!clean || clean === 'ICT / Admin') return;
            const key = clean.toLowerCase();
            if (seen.has(key)) return;
            seen.add(key);
            const bucket = groups[category] ? category : 'Management';
            groups[bucket].push(clean);
        };

        departments.forEach((d) => addDept(d.name, d.category));
        ['Billing & Claims', 'Quality Management Office', 'Supervisor'].forEach((name) => addDept(name, 'Management'));

        return [
            { label: 'Clinical Wards & Stations', items: groups.Ward },
            { label: 'Cost Centers / Ancillary', items: groups['Cost Center'] },
            { label: 'Billing & Oversight Portals', items: groups.Management },
        ].filter((g) => g.items.length > 0);
    }, [departments]);

    const allSelectableDepartmentNames = useMemo(
        () => groupedMaintenanceDepartments.flatMap((g) => g.items),
        [groupedMaintenanceDepartments]
    );

    const toggleMaintenanceDepartment = (deptName) => {
        setMaintenanceError('');
        setMaintenanceForm((prev) => {
            const exists = prev.departments.includes(deptName);
            const next = exists
                ? prev.departments.filter((d) => d !== deptName)
                : [...prev.departments, deptName];
            return { ...prev, departments: next };
        });
    };

    const submitDemoMaintenance = (nextActive) => {
        if (!isDemoActive || savingMaintenance) return;
        setMaintenanceError('');
        if (nextActive && maintenanceForm.scope === 'selected' && maintenanceForm.departments.length === 0) {
            setMaintenanceError('Select at least one department or choose All Departments.');
            return;
        }
        setSavingMaintenance(true);
        router.post('/admin/demo/maintenance', {
            active: nextActive,
            scope: maintenanceForm.scope,
            departments: maintenanceForm.departments,
            title: maintenanceForm.title,
            message: maintenanceForm.message,
            eta: maintenanceForm.eta,
        }, {
            preserveScroll: true,
            onSuccess: () => {
                onToast?.(
                    nextActive
                        ? (maintenanceForm.scope === 'selected'
                            ? `Demo Maintenance Mode enabled for ${maintenanceForm.departments.length} department(s).`
                            : 'Demo Maintenance Mode enabled across all simulated stations.')
                        : 'Demo Maintenance Mode turned off.'
                );
            },
            onError: (errors) => {
                const msg = Object.values(errors || {}).flat().find(Boolean);
                setMaintenanceError(msg || 'Failed to update Demo Maintenance Mode.');
                onToast?.(msg || 'Failed to update Demo Maintenance Mode.', true);
            },
            onFinish: () => setSavingMaintenance(false),
        });
    };

    const handleEnterDemoForMaintenance = () => {
        if (togglingDemoForMaintenance) return;
        setTogglingDemoForMaintenance(true);
        router.post('/admin/demo/enable', {}, {
            preserveScroll: true,
            onSuccess: () => onToast?.('Demo mode enabled. You can now test Maintenance Mode safely.'),
            onError: () => onToast?.('Failed to enable Demo Mode.', true),
            onFinish: () => setTogglingDemoForMaintenance(false),
        });
    };

    const handleRefreshHealth = async () => {
        setRefreshing(true);
        try {
            const res = await axios.get('/admin/system-health');
            setHealth(res.data);
            onToast?.('System health refreshed.');
        } catch {
            onToast?.('Failed to refresh system health.', true);
        } finally {
            setRefreshing(false);
        }
    };

    const handleDiagnosticsPing = async () => {
        setRunningPing(true);
        try {
            const res = await axios.post('/admin/diagnostics/ping');
            if (res.data?.health) {
                setHealth(res.data.health);
            }
            onToast?.('Non-disruptive diagnostics ping completed. Live queues were not affected.');
        } catch {
            onToast?.('Diagnostics check failed.', true);
        } finally {
            setRunningPing(false);
        }
    };

    const handleBackupDownloadClick = () => {
        const refreshOnFocus = () => {
            handleRefreshHealth();
        };
        window.addEventListener('focus', refreshOnFocus, { once: true });
        setTimeout(() => {
            window.removeEventListener('focus', refreshOnFocus);
            handleRefreshHealth();
        }, 2500);
    };

    const handleSaveBanner = (e) => {
        e.preventDefault();
        setBannerError('');
        setSavingBanner(true);
        router.post('/admin/announcement', bannerForm, {
            preserveScroll: true,
            onSuccess: () => {
                onToast?.(
                    bannerForm.is_active
                        ? 'System announcement banner published.'
                        : 'System announcement banner cleared.'
                );
            },
            onError: (errors) => {
                const msg = Object.values(errors || {}).flat().find(Boolean);
                setBannerError(msg || 'Failed to update announcement banner.');
            },
            onFinish: () => setSavingBanner(false),
        });
    };

    const unmappedWards = health?.unmapped_ihomis_wards || [];

    return (
        <div className="space-y-6">
            {/* Maintenance Mode (Demo Only) */}
            <section className={`rounded-xl border shadow-sm p-5 ${
                isDemoActive && demoMaintenance.active
                    ? 'bg-amber-50/70 border-amber-300'
                    : 'bg-white border-slate-200'
            }`}>
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <div className="flex items-center gap-2 flex-wrap">
                            <h2 className="text-base font-bold text-slate-900 tracking-tight">
                                Maintenance Mode
                            </h2>
                            <span className="inline-flex items-center px-2 py-0.5 rounded bg-amber-100 border border-amber-300 text-[11px] font-black uppercase tracking-wider text-amber-900">
                                Demo Only
                            </span>
                            {isDemoActive && (
                                <span className={`inline-flex items-center px-2.5 py-0.5 rounded-full border text-[11px] font-bold ${
                                    demoMaintenance.active
                                        ? 'bg-rose-600 border-rose-600 text-white'
                                        : 'bg-slate-100 border-slate-200 text-slate-700'
                                }`}>
                                    {demoMaintenance.active
                                        ? (demoMaintenance.scope === 'selected'
                                            ? `Active (${demoMaintenance.departments?.length || 0} Dept${demoMaintenance.departments?.length === 1 ? '' : 's'})`
                                            : 'Active (All Departments)')
                                        : 'Off'}
                                </span>
                            )}
                        </div>
                        <p className="text-xs text-slate-600 mt-1">
                            Simulates pausing all stations or only selected departments during ICT maintenance while keeping this ICT Portal accessible.
                        </p>
                    </div>

                    {!isDemoActive && (
                        <button
                            type="button"
                            disabled={togglingDemoForMaintenance}
                            onClick={handleEnterDemoForMaintenance}
                            className="px-3.5 py-2 min-h-[36px] rounded-lg bg-teal-600 hover:bg-teal-700 text-white text-xs font-bold transition-colors disabled:opacity-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600"
                        >
                            {togglingDemoForMaintenance ? 'Starting Demo...' : 'Enter Demo Mode to Try'}
                        </button>
                    )}
                </div>

                {isDemoActive && (
                    <div className="mt-4 pt-4 border-t border-slate-200 space-y-4">
                        {maintenanceError && (
                            <div role="alert" className="rounded-lg bg-rose-50 border border-rose-200 px-3 py-2 text-xs font-bold text-rose-900">
                                {maintenanceError}
                            </div>
                        )}

                        <div className="rounded-lg bg-slate-50 border border-slate-200 p-3.5 space-y-3">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <span className="text-[11px] font-bold uppercase tracking-wider text-slate-700">
                                    Maintenance Scope
                                </span>
                                <div className="inline-flex rounded-lg bg-slate-200/80 p-0.5 border border-slate-300 text-xs font-bold" role="group" aria-label="Demo maintenance scope">
                                    <button
                                        type="button"
                                        aria-pressed={maintenanceForm.scope === 'all'}
                                        onClick={() => {
                                            setMaintenanceError('');
                                            setMaintenanceForm((prev) => ({ ...prev, scope: 'all' }));
                                        }}
                                        className={`px-3 py-1 rounded-md transition-colors ${
                                            maintenanceForm.scope === 'all'
                                                ? 'bg-white text-slate-900 shadow-sm'
                                                : 'text-slate-600 hover:text-slate-900'
                                        }`}
                                    >
                                        All Departments
                                    </button>
                                    <button
                                        type="button"
                                        aria-pressed={maintenanceForm.scope === 'selected'}
                                        onClick={() => {
                                            setMaintenanceError('');
                                            setMaintenanceForm((prev) => ({ ...prev, scope: 'selected' }));
                                        }}
                                        className={`px-3 py-1 rounded-md transition-colors ${
                                            maintenanceForm.scope === 'selected'
                                                ? 'bg-white text-slate-900 shadow-sm'
                                                : 'text-slate-600 hover:text-slate-900'
                                        }`}
                                    >
                                        Selected Departments ({maintenanceForm.departments.length})
                                    </button>
                                </div>
                            </div>

                            {maintenanceForm.scope === 'selected' && (
                                <div className="space-y-3 pt-2 border-t border-slate-200">
                                    <div className="flex flex-wrap items-center justify-between gap-2 text-xs">
                                        <span className="text-slate-600 font-medium">
                                            Choose which stations are paused during Demo Maintenance Mode:
                                        </span>
                                        <div className="flex items-center gap-2">
                                            <button
                                                type="button"
                                                onClick={() => {
                                                    setMaintenanceError('');
                                                    setMaintenanceForm((prev) => ({
                                                        ...prev,
                                                        departments: allSelectableDepartmentNames,
                                                    }));
                                                }}
                                                className="font-bold text-teal-700 hover:text-teal-900 underline"
                                            >
                                                Select All
                                            </button>
                                            <span className="text-slate-300">|</span>
                                            <button
                                                type="button"
                                                onClick={() => {
                                                    setMaintenanceError('');
                                                    setMaintenanceForm((prev) => ({ ...prev, departments: [] }));
                                                }}
                                                className="font-bold text-slate-600 hover:text-slate-900 underline"
                                            >
                                                Clear
                                            </button>
                                        </div>
                                    </div>

                                    <div className="grid grid-cols-1 lg:grid-cols-3 gap-3">
                                        {groupedMaintenanceDepartments.map((group) => (
                                            <div key={group.label} className="bg-white rounded-lg border border-slate-200 p-3 space-y-2">
                                                <div className="text-[11px] font-bold uppercase tracking-wider text-slate-500">
                                                    {group.label}
                                                </div>
                                                <div className="flex flex-wrap gap-1.5">
                                                    {group.items.map((deptName) => {
                                                        const checked = maintenanceForm.departments.includes(deptName);
                                                        return (
                                                            <button
                                                                key={deptName}
                                                                type="button"
                                                                aria-pressed={checked}
                                                                onClick={() => toggleMaintenanceDepartment(deptName)}
                                                                className={`px-2.5 py-1 rounded-md border text-xs font-bold transition-colors ${
                                                                    checked
                                                                        ? 'bg-rose-600 text-white border-rose-600 shadow-sm'
                                                                        : 'bg-slate-50 hover:bg-slate-100 text-slate-700 border-slate-200'
                                                                }`}
                                                            >
                                                                {deptName}
                                                            </button>
                                                        );
                                                    })}
                                                </div>
                                            </div>
                                        ))}
                                    </div>
                                </div>
                            )}
                        </div>

                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label htmlFor="demo-maint-title" className="block text-[11px] font-bold uppercase tracking-wider text-slate-600 mb-1">
                                    Maintenance Title
                                </label>
                                <input
                                    id="demo-maint-title"
                                    type="text"
                                    maxLength={120}
                                    value={maintenanceForm.title}
                                    onChange={(e) => setMaintenanceForm({ ...maintenanceForm, title: e.target.value })}
                                    placeholder="Scheduled System Maintenance"
                                    className="w-full rounded-lg border-slate-300 bg-slate-50 focus:bg-white text-sm text-slate-900 focus:border-teal-600 focus:ring-teal-600"
                                />
                            </div>
                            <div>
                                <label htmlFor="demo-maint-eta" className="block text-[11px] font-bold uppercase tracking-wider text-slate-600 mb-1">
                                    Expected Return / Window (Optional)
                                </label>
                                <input
                                    id="demo-maint-eta"
                                    type="text"
                                    maxLength={80}
                                    value={maintenanceForm.eta}
                                    onChange={(e) => setMaintenanceForm({ ...maintenanceForm, eta: e.target.value })}
                                    placeholder="e.g. Back online at 11:30 PM"
                                    className="w-full rounded-lg border-slate-300 bg-slate-50 focus:bg-white text-sm text-slate-900 focus:border-teal-600 focus:ring-teal-600"
                                />
                            </div>
                        </div>

                        <div>
                            <label htmlFor="demo-maint-message" className="block text-[11px] font-bold uppercase tracking-wider text-slate-600 mb-1">
                                Staff Maintenance Message
                            </label>
                            <textarea
                                id="demo-maint-message"
                                rows={2}
                                maxLength={500}
                                value={maintenanceForm.message}
                                onChange={(e) => setMaintenanceForm({ ...maintenanceForm, message: e.target.value })}
                                placeholder="Short guidance shown to Ward, Cost Center, and Billing staff"
                                className="w-full rounded-lg border-slate-300 bg-slate-50 focus:bg-white text-sm text-slate-900 focus:border-teal-600 focus:ring-teal-600"
                            />
                        </div>

                        <div className="flex flex-wrap items-center justify-between gap-3">
                            <Link
                                href="/admin/demo/maintenance-preview"
                                className="px-3.5 py-2 min-h-[36px] inline-flex items-center rounded-lg border border-slate-300 bg-white hover:bg-slate-50 text-slate-800 text-xs font-bold transition-colors"
                            >
                                Preview Staff Screen
                            </Link>

                            <div className="flex flex-wrap items-center gap-2">
                                {demoMaintenance.active ? (
                                    <>
                                        <button
                                            type="button"
                                            disabled={savingMaintenance}
                                            onClick={() => submitDemoMaintenance(true)}
                                            className="px-3.5 py-2 min-h-[36px] rounded-lg border border-amber-400 bg-amber-100 hover:bg-amber-200 text-amber-950 text-xs font-bold transition-colors disabled:opacity-50"
                                        >
                                            {savingMaintenance ? 'Saving...' : 'Update Message'}
                                        </button>
                                        <button
                                            type="button"
                                            disabled={savingMaintenance}
                                            onClick={() => submitDemoMaintenance(false)}
                                            className="px-4 py-2 min-h-[36px] rounded-lg bg-slate-900 hover:bg-slate-800 text-white text-xs font-bold transition-colors disabled:opacity-50"
                                        >
                                            {savingMaintenance ? 'Updating...' : 'Turn Off Maintenance Mode'}
                                        </button>
                                    </>
                                ) : (
                                    <button
                                        type="button"
                                        disabled={savingMaintenance}
                                        onClick={() => submitDemoMaintenance(true)}
                                        className="px-4 py-2 min-h-[36px] rounded-lg bg-rose-600 hover:bg-rose-700 text-white text-xs font-bold transition-colors disabled:opacity-50"
                                    >
                                        {savingMaintenance ? 'Enabling...' : 'Turn On Maintenance Mode (Demo)'}
                                    </button>
                                )}
                            </div>
                        </div>
                    </div>
                )}
            </section>

            {/* System Health & Integration Monitor */}
            <section className="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
                <div className="px-5 py-4 border-b border-slate-200 flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <div className="flex items-center gap-2.5 flex-wrap">
                            <h1 className="text-xl font-bold text-slate-900 tracking-tight">
                                System Health &amp; Integration Monitor
                            </h1>
                            {(refreshing || runningPing) && (
                                <span
                                    role="status"
                                    aria-live="polite"
                                    className="inline-flex items-center px-2 py-0.5 rounded-full bg-teal-50 border border-teal-200 text-[11px] font-bold text-teal-800"
                                >
                                    {runningPing ? 'Running diagnostics...' : 'Refreshing health...'}
                                </span>
                            )}
                        </div>
                        <p className="text-xs text-slate-600 mt-0.5 font-mono tabular-nums">
                            Read-only infrastructure checks &middot; Checked at {health?.checked_at || '-'}
                        </p>
                    </div>
                    <div className="flex flex-wrap gap-2">
                        <button
                            type="button"
                            onClick={handleDiagnosticsPing}
                            disabled={runningPing}
                            className="px-3.5 py-2 min-h-[36px] rounded-lg border border-teal-200 bg-teal-50 hover:bg-teal-100 text-teal-800 text-xs font-bold transition-colors disabled:opacity-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600"
                        >
                            {runningPing ? 'Running Ping...' : 'Run Safe Diagnostics Ping'}
                        </button>
                        <button
                            type="button"
                            onClick={handleRefreshHealth}
                            disabled={refreshing}
                            className="px-3.5 py-2 min-h-[36px] rounded-lg border border-slate-300 bg-white hover:bg-slate-50 text-slate-700 text-xs font-bold transition-colors disabled:opacity-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600"
                        >
                            {refreshing ? 'Refreshing...' : 'Refresh Health'}
                        </button>
                    </div>
                </div>

                <div className="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 divide-y sm:divide-y-0 sm:divide-x divide-slate-200">
                    {/* Local DB */}
                    <div className="p-4 space-y-1.5">
                        <div className="flex items-center justify-between">
                            <span className="text-[11px] font-bold uppercase tracking-wider text-slate-600">Local Database</span>
                            <StatusDot
                                ok={health?.local_db?.status === 'ok'}
                                label={health?.local_db?.status === 'ok' ? 'Connected' : 'Error'}
                            />
                        </div>
                        <div className="text-lg font-extrabold text-slate-900 font-mono tabular-nums">
                            {health?.local_db?.latency_ms !== null && health?.local_db?.latency_ms !== undefined
                                ? `${health.local_db.latency_ms} ms`
                                : '-'}
                        </div>
                        <div className="text-xs text-slate-600 font-mono tabular-nums">
                            Driver: {health?.local_db?.driver || '-'}
                        </div>
                    </div>

                    {/* iHOMIS DB */}
                    <div className="p-4 space-y-1.5">
                        <div className="flex items-center justify-between">
                            <span className="text-[11px] font-bold uppercase tracking-wider text-slate-600">iHOMIS Connection</span>
                            <StatusDot
                                ok={health?.ihomis_db?.status === 'ok' ? true : health?.ihomis_db?.status === 'demo' ? null : false}
                                label={
                                    health?.ihomis_db?.status === 'ok'
                                        ? 'Reachable'
                                        : health?.ihomis_db?.status === 'demo'
                                            ? 'Demo Sandbox'
                                            : 'Unreachable'
                                }
                            />
                        </div>
                        <div className="text-lg font-extrabold text-slate-900 font-mono tabular-nums">
                            {health?.ihomis_db?.latency_ms !== null && health?.ihomis_db?.latency_ms !== undefined
                                ? `${health.ihomis_db.latency_ms} ms`
                                : '-'}
                        </div>
                        <div className="text-xs text-slate-600 font-mono tabular-nums truncate" title={health?.ihomis_db?.error || ''}>
                            {health?.ihomis_db?.error
                                ? health.ihomis_db.error
                                : `${health?.ihomis_db?.active_ward_count ?? 0} active hward codes`}
                        </div>
                    </div>

                    {/* Queue & Broadcaster */}
                    <div className="p-4 space-y-1.5">
                        <div className="flex items-center justify-between">
                            <span className="text-[11px] font-bold uppercase tracking-wider text-slate-600">Queue &amp; Broadcast</span>
                            <StatusDot
                                ok={
                                    health?.queue?.failed_jobs > 0
                                        ? false
                                        : health?.broadcast?.reverb_reachable === false
                                            ? false
                                            : true
                                }
                                label={health?.queue?.failed_jobs > 0 ? `${health.queue.failed_jobs} Failed` : 'Healthy'}
                            />
                        </div>
                        <div className="text-lg font-extrabold text-slate-900 font-mono tabular-nums">
                            {health?.queue?.pending_jobs ?? 0} pending
                        </div>
                        <div className="text-xs text-slate-600 font-mono tabular-nums">
                            Broadcast: {health?.broadcast?.driver || 'log'} &middot; Sessions (30m): {health?.sessions?.active_30m ?? 0}
                        </div>
                    </div>

                    {/* Runtime & Storage */}
                    <div className="p-4 space-y-1.5">
                        <div className="flex items-center justify-between">
                            <span className="text-[11px] font-bold uppercase tracking-wider text-slate-600">Server Storage</span>
                            <StatusDot ok={true} label={`PHP ${health?.runtime?.php_version || ''}`} />
                        </div>
                        <div className="text-lg font-extrabold text-slate-900 font-mono tabular-nums">
                            {health?.runtime?.disk_free_gb !== null && health?.runtime?.disk_free_gb !== undefined
                                ? `${health.runtime.disk_free_gb} GB free`
                                : '-'}
                        </div>
                        <div className="text-xs text-slate-600 font-mono tabular-nums">
                            Log size: {health?.runtime?.log_size_kb ?? 0} KB &middot; Env: {health?.runtime?.app_env || 'local'}
                        </div>
                    </div>
                </div>
            </section>

            {/* Unmapped Active iHOMIS Wards Alert */}
            <section className="bg-white rounded-xl border border-slate-200 shadow-sm p-5">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h2 className="text-base font-bold text-slate-900 tracking-tight">
                            iHOMIS Ward Alignment Check
                        </h2>
                        <p className="text-xs text-slate-600 mt-0.5">
                            Detects active iHOMIS <code className="font-mono text-slate-800">hward</code> codes not mapped to any RMPH ward
                        </p>
                    </div>
                    {unmappedWards.length > 0 && onOpenDepartments && (
                        <button
                            type="button"
                            onClick={onOpenDepartments}
                            className="px-3.5 py-2 min-h-[36px] rounded-lg bg-amber-600 hover:bg-amber-700 text-white text-xs font-bold transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-amber-600 focus-visible:ring-offset-2"
                        >
                            Map in Departments &amp; Wards
                        </button>
                    )}
                </div>

                {unmappedWards.length === 0 ? (
                    <div className="mt-3 rounded-lg bg-emerald-50 border border-emerald-200 px-4 py-3 text-xs font-semibold text-emerald-900">
                        All active iHOMIS ward codes are mapped or handled by built-in special ward rules (ER, OPD, ICU, NICU).
                    </div>
                ) : (
                    <div className="mt-3 rounded-lg bg-amber-50 border border-amber-200 p-3.5 space-y-2">
                        <div className="text-xs font-bold text-amber-900">
                            {unmappedWards.length} active iHOMIS ward{unmappedWards.length === 1 ? '' : 's'} currently unmapped:
                        </div>
                        <div className="flex flex-wrap gap-2">
                            {unmappedWards.map((w) => (
                                <span key={w.wardcode} className="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full bg-white border border-amber-300 text-xs">
                                    <span className="font-mono tabular-nums font-bold text-amber-900">{w.wardcode}</span>
                                    <span className="text-slate-700">{w.wardname}</span>
                                </span>
                            ))}
                        </div>
                    </div>
                )}
            </section>

            {/* Split: System Announcement Banner + Read-Only Backup Snapshot */}
            <div className="grid grid-cols-1 xl:grid-cols-12 gap-6 items-start">
                {/* System Announcement Banner */}
                <section className="xl:col-span-7 bg-white rounded-xl border border-slate-200 shadow-sm p-5">
                    <div className="mb-4">
                        <h2 className="text-base font-bold text-slate-900 tracking-tight">
                            System-Wide Operational Banner
                        </h2>
                        <p className="text-xs text-slate-600 mt-0.5">
                            Displays a non-blocking notice on internal staff portals (never shown on public /tv-queue and never blocks live routing)
                        </p>
                    </div>

                    {bannerError && (
                        <div role="alert" className="mb-3 rounded-lg bg-rose-50 border border-rose-200 px-3 py-2 text-xs font-bold text-rose-900">
                            {bannerError}
                        </div>
                    )}

                    <form onSubmit={handleSaveBanner} className="space-y-4">
                        <div className="flex flex-wrap items-center justify-between gap-3 bg-slate-50 rounded-lg border border-slate-200 px-3.5 py-2.5">
                            <label htmlFor="ict-banner-active" className="flex items-center gap-2.5 cursor-pointer text-xs font-bold text-slate-800">
                                <input
                                    id="ict-banner-active"
                                    type="checkbox"
                                    checked={bannerForm.is_active}
                                    onChange={(e) => setBannerForm({ ...bannerForm, is_active: e.target.checked })}
                                    className="rounded border-slate-300 text-teal-600 focus:ring-teal-500"
                                />
                                <span>Show banner across staff portals</span>
                            </label>

                            <select
                                aria-label="Banner tone"
                                value={bannerForm.tone}
                                onChange={(e) => setBannerForm({ ...bannerForm, tone: e.target.value })}
                                className="rounded-lg border-slate-300 bg-white text-sm font-semibold text-slate-800 focus:border-teal-600 focus:ring-teal-600"
                            >
                                <option value="info">Info (Blue)</option>
                                <option value="warning">Maintenance Warning (Amber)</option>
                                <option value="alert">Urgent Notice (Rose)</option>
                            </select>
                        </div>

                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label htmlFor="ict-banner-title" className="block text-[11px] font-bold uppercase tracking-wider text-slate-600 mb-1">
                                    Title
                                </label>
                                <input
                                    id="ict-banner-title"
                                    type="text"
                                    maxLength={120}
                                    value={bannerForm.title}
                                    onChange={(e) => setBannerForm({ ...bannerForm, title: e.target.value })}
                                    placeholder="e.g. Scheduled iHOMIS Maintenance"
                                    className="w-full rounded-lg border-slate-300 bg-slate-50 focus:bg-white text-sm text-slate-900 focus:border-teal-600 focus:ring-teal-600"
                                />
                            </div>
                            <div>
                                <label htmlFor="ict-banner-expires" className="block text-[11px] font-bold uppercase tracking-wider text-slate-600 mb-1">
                                    Auto-Expire (Optional)
                                </label>
                                <input
                                    id="ict-banner-expires"
                                    type="datetime-local"
                                    value={bannerForm.expires_at}
                                    onChange={(e) => setBannerForm({ ...bannerForm, expires_at: e.target.value })}
                                    className="w-full rounded-lg border-slate-300 bg-slate-50 focus:bg-white text-sm text-slate-900 focus:border-teal-600 focus:ring-teal-600"
                                />
                            </div>
                        </div>

                        <div>
                            <label htmlFor="ict-banner-message" className="block text-[11px] font-bold uppercase tracking-wider text-slate-600 mb-1">
                                Message
                            </label>
                            <textarea
                                id="ict-banner-message"
                                rows={2}
                                maxLength={500}
                                value={bannerForm.message}
                                onChange={(e) => setBannerForm({ ...bannerForm, message: e.target.value })}
                                placeholder="Short operational guidance for ward, cost center, and billing staff"
                                className="w-full rounded-lg border-slate-300 bg-slate-50 focus:bg-white text-sm text-slate-900 focus:border-teal-600 focus:ring-teal-600"
                            />
                        </div>

                        <div className="flex justify-end">
                            <button
                                type="submit"
                                disabled={savingBanner}
                                className="px-4 py-2 min-h-[36px] rounded-lg bg-teal-600 hover:bg-teal-700 text-white text-xs font-bold uppercase tracking-wider transition-colors disabled:opacity-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600 focus-visible:ring-offset-2"
                            >
                                {savingBanner ? 'Saving...' : 'Save Banner Settings'}
                            </button>
                        </div>
                    </form>
                </section>

                {/* Read-Only Database Backup Snapshot */}
                <section className="xl:col-span-5 bg-white rounded-xl border border-slate-200 shadow-sm p-5 space-y-4">
                    <div>
                        <h2 className="text-base font-bold text-slate-900 tracking-tight">
                            Database Snapshot &amp; Backup
                        </h2>
                        <p className="text-xs text-slate-600 mt-0.5">
                            Downloads a read-only JSON archive of local clearance tables, logs, discharge slips, and CAPA records without locking live transactions
                        </p>
                    </div>

                    <div className="rounded-lg bg-slate-50 border border-slate-200 p-3.5 text-xs space-y-1.5">
                        <div className="flex justify-between gap-2">
                            <span className="text-slate-600 font-semibold">Last Exported</span>
                            <span className="font-mono tabular-nums font-bold text-slate-900">
                                {health?.last_backup?.exported_at || 'Not yet exported'}
                            </span>
                        </div>
                        {health?.last_backup?.actor && (
                            <div className="flex justify-between gap-2">
                                <span className="text-slate-600 font-semibold">Exported By</span>
                                <span className="font-semibold text-slate-800">{health.last_backup.actor}</span>
                            </div>
                        )}
                        <div className="flex justify-between gap-2">
                            <span className="text-slate-600 font-semibold">Last Diagnostics Ping</span>
                            <span className="font-mono tabular-nums text-slate-700">
                                {health?.last_diagnostics_ping?.ran_at || '-'}
                            </span>
                        </div>
                    </div>

                    <a
                        href="/admin/backup/download"
                        onClick={handleBackupDownloadClick}
                        className="w-full inline-flex items-center justify-center gap-2 px-4 py-2.5 min-h-[38px] rounded-lg border border-slate-300 bg-white hover:bg-slate-50 text-slate-800 text-xs font-bold uppercase tracking-wider transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600"
                    >
                        Download Read-Only Backup (JSON)
                    </a>
                </section>
            </div>
        </div>
    );
}
