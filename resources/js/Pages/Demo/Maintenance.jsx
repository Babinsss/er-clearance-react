import { useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import PortalLayout from '@/Layouts/PortalLayout';

export default function DemoMaintenance({
    maintenance = {},
    attemptedPath = null,
    currentDemoWard = null,
    demoWardOptions = [],
    isPreview = false,
}) {
    const [turningOff, setTurningOff] = useState(false);
    const [switchingWard, setSwitchingWard] = useState(false);
    const isActive = Boolean(maintenance?.active);
    const isSelectedScope = maintenance?.scope === 'selected';
    const selectedDepartments = Array.isArray(maintenance?.departments) ? maintenance.departments : [];

    const handleTurnOff = () => {
        if (turningOff) return;
        setTurningOff(true);
        router.post('/admin/demo/maintenance', {
            active: false,
            scope: maintenance?.scope || 'all',
            departments: selectedDepartments,
            title: maintenance?.title || '',
            message: maintenance?.message || '',
            eta: maintenance?.eta || '',
        }, {
            preserveScroll: true,
            onSuccess: () => {
                if (attemptedPath) {
                    router.visit(attemptedPath);
                } else {
                    router.visit('/admin?tab=operations');
                }
            },
            onFinish: () => setTurningOff(false),
        });
    };

    const handleSwitchWard = (nextWard) => {
        if (!nextWard || switchingWard) return;
        setSwitchingWard(true);
        router.post('/admin/demo/ward', { ward: nextWard }, {
            preserveScroll: true,
            onFinish: () => setSwitchingWard(false),
        });
    };

    return (
        <PortalLayout>
            <Head title="Maintenance Mode (Demo)" />

            <div className="flex-1 w-full bg-slate-100 flex items-center justify-center p-6 font-sans">
                <div className="max-w-xl w-full bg-white rounded-2xl shadow-sm border border-amber-300 overflow-hidden">
                    <div className="bg-slate-900 px-6 py-4 flex items-center justify-between gap-3 border-b-4 border-amber-400">
                        <div className="flex items-center gap-2.5">
                            <span className="inline-flex items-center px-2.5 py-0.5 rounded bg-amber-400 text-slate-950 text-[11px] font-black uppercase tracking-wider">
                                Demo Only
                            </span>
                            <span className="text-sm font-bold text-white">
                                Staff Maintenance Screen Preview
                            </span>
                        </div>
                        <span className={`text-[11px] font-bold px-2 py-0.5 rounded-full border ${
                            isActive
                                ? 'bg-rose-500/20 text-rose-200 border-rose-400/40'
                                : 'bg-slate-700 text-slate-200 border-slate-600'
                        }`}>
                            {isActive ? 'Maintenance Active' : 'Currently Inactive'}
                        </span>
                    </div>

                    <div className="p-6 sm:p-8 space-y-5 text-center">
                        <div className="mx-auto w-14 h-14 rounded-2xl bg-amber-100 border border-amber-300 flex items-center justify-center text-amber-800">
                            <svg className="w-7 h-7" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                            </svg>
                        </div>

                        <div className="space-y-2">
                            <h1 className="text-2xl font-extrabold text-slate-900 tracking-tight">
                                {maintenance?.title || 'Scheduled System Maintenance'}
                            </h1>
                            <p className="text-sm text-slate-600 leading-relaxed max-w-md mx-auto">
                                {maintenance?.message || 'RMPH Clearance is temporarily paused while ICT performs system and iHOMIS maintenance.'}
                            </p>
                        </div>

                        <div className="rounded-xl bg-slate-50 border border-slate-200 p-4 text-left text-xs space-y-2.5">
                            {attemptedPath && (
                                <div className="flex items-center justify-between gap-2">
                                    <span className="font-semibold text-slate-600">Blocked Demo Route</span>
                                    <span className="font-mono font-bold text-rose-700">{attemptedPath}</span>
                                </div>
                            )}
                            <div className="flex items-start justify-between gap-3">
                                <span className="font-semibold text-slate-600 shrink-0">Affected Scope</span>
                                {isSelectedScope && selectedDepartments.length > 0 ? (
                                    <div className="flex flex-wrap justify-end gap-1">
                                        {selectedDepartments.map((dept) => (
                                            <span
                                                key={dept}
                                                className="inline-flex items-center px-2 py-0.5 rounded bg-rose-50 text-rose-800 border border-rose-200 text-[11px] font-bold"
                                            >
                                                {dept}
                                            </span>
                                        ))}
                                    </div>
                                ) : (
                                    <span className="font-bold text-slate-900">All Hospital Departments</span>
                                )}
                            </div>
                            <div className="flex items-center justify-between gap-2">
                                <span className="font-semibold text-slate-600">Expected Return</span>
                                <span className="font-bold text-slate-900">{maintenance?.eta || 'Until further notice'}</span>
                            </div>
                            {maintenance?.enabled_by && (
                                <div className="flex items-center justify-between gap-2">
                                    <span className="font-semibold text-slate-600">Enabled By</span>
                                    <span className="font-semibold text-slate-800">
                                        {maintenance.enabled_by}{maintenance.enabled_at ? ` (${maintenance.enabled_at})` : ''}
                                    </span>
                                </div>
                            )}
                            <div className="pt-2 border-t border-slate-200 text-[11px] text-slate-500">
                                {isPreview && !isActive
                                    ? 'Preview only: Demo Maintenance Mode is currently turned off. Live hospital stations are unaffected.'
                                    : 'Demo sandbox safeguard: Live Ward, Cost Center, Billing, iHOMIS, and /tv-queue remain untouched.'}
                            </div>
                        </div>

                        {attemptedPath === '/admin/demo/route-patient' && demoWardOptions.length > 0 && (
                            <div className="rounded-xl bg-teal-50/70 border border-teal-200 p-3.5 flex flex-wrap items-center justify-between gap-3 text-left">
                                <div className="text-xs">
                                    <div className="font-bold text-teal-950">Simulated Ward: {currentDemoWard}</div>
                                    <div className="text-[11px] text-teal-800">
                                        Switch to another station not under maintenance to test partial availability.
                                    </div>
                                </div>
                                <select
                                    aria-label="Switch simulated ward"
                                    disabled={switchingWard}
                                    value={currentDemoWard || ''}
                                    onChange={(e) => handleSwitchWard(e.target.value)}
                                    className="py-1.5 pl-3 pr-8 bg-white border border-teal-300 rounded-lg text-xs font-bold text-slate-800 focus:ring-2 focus:ring-teal-500 focus:border-teal-500"
                                >
                                    {demoWardOptions.map((opt) => (
                                        <option key={opt} value={opt}>{opt}</option>
                                    ))}
                                </select>
                            </div>
                        )}

                        <div className="flex flex-wrap items-center justify-center gap-3 pt-2">
                            <Link
                                href="/admin?tab=operations"
                                className="px-4 py-2.5 rounded-lg border border-slate-300 bg-white hover:bg-slate-50 text-slate-800 text-xs font-bold transition-colors"
                            >
                                Back to ICT System Tools
                            </Link>
                            {isActive && (
                                <button
                                    type="button"
                                    disabled={turningOff}
                                    onClick={handleTurnOff}
                                    className="px-4 py-2.5 rounded-lg bg-slate-900 hover:bg-slate-800 text-white text-xs font-bold transition-colors disabled:opacity-50"
                                >
                                    {turningOff ? 'Turning Off...' : 'Turn Off Maintenance Mode'}
                                </button>
                            )}
                        </div>
                    </div>
                </div>
            </div>
        </PortalLayout>
    );
}
