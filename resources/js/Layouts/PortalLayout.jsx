import { useState } from 'react';
import StaffChatWidget from '@/Components/StaffChatWidget';
import { Link, router, usePage } from '@inertiajs/react';

export default function PortalLayout({ children }) {
    const { props, url } = usePage();
    const { auth, ictDemo, systemAnnouncement } = props;
    const isDemoActive = Boolean(ictDemo?.active);
    const isDemoMaintenanceActive = Boolean(isDemoActive && ictDemo?.maintenance?.active);
    const [dismissedAnnouncementKey, setDismissedAnnouncementKey] = useState(null);
    const announcementKey = systemAnnouncement
        ? `${systemAnnouncement.id}-${systemAnnouncement.updated_at || ''}`
        : null;
    const showAnnouncement = Boolean(
        systemAnnouncement?.is_active || (systemAnnouncement?.title || systemAnnouncement?.message)
    ) && dismissedAnnouncementKey !== announcementKey;
    const [isDemoActionRunning, setIsDemoActionRunning] = useState(false);
    const isSupervisorPage = url.startsWith('/supervisor');
    const isQmoPage = url.startsWith('/qmo');
    const isCohPage = url.startsWith('/coh');
    const isDemoRoutePage = url.startsWith('/admin/demo/route-patient');
    const isDashboardPage = (url === '/dashboard' || url === '/' || url === '/admin' || isQmoPage || isCohPage) && !isDemoRoutePage;

    const handleResetDemo = () => {
        if (isDemoActionRunning) return;
        setIsDemoActionRunning(true);
        router.post('/admin/demo/reset', {}, {
            preserveScroll: true,
            onFinish: () => setIsDemoActionRunning(false),
        });
    };

    const handleExitDemo = () => {
        if (isDemoActionRunning) return;
        setIsDemoActionRunning(true);
        router.post('/admin/demo/disable', {}, {
            preserveScroll: true,
            onFinish: () => setIsDemoActionRunning(false),
        });
    };

    const handleDisableMaintenance = () => {
        if (isDemoActionRunning) return;
        setIsDemoActionRunning(true);
        router.post('/admin/demo/maintenance', {
            active: false,
            scope: ictDemo?.maintenance?.scope || 'all',
            departments: ictDemo?.maintenance?.departments || [],
            title: ictDemo?.maintenance?.title || '',
            message: ictDemo?.maintenance?.message || '',
            eta: ictDemo?.maintenance?.eta || '',
        }, {
            preserveScroll: true,
            onFinish: () => setIsDemoActionRunning(false),
        });
    };

    return (
        <div className="min-h-screen bg-slate-50 print:bg-white font-sans flex flex-col">
            {/* Dark Top Navigation Bar */}
            <nav
                aria-label="Primary navigation"
                className="print:hidden bg-[#0f172a] border-b-4 border-teal-500 text-white px-4 sm:px-6 py-3 flex flex-wrap justify-between items-center gap-3 shadow-md z-10"
            >
                {/* Logo Area */}
                <div className="flex items-center space-x-3 min-w-0">
                    <div className="flex space-x-2 shrink-0">
                        <div className="w-8 h-8 bg-white rounded-full flex items-center justify-center overflow-hidden border border-slate-700 relative">
                            <img 
                                src="/images/capiz.jpg" 
                                alt="Province of Capiz Logo" 
                                decoding="async"
                                className="w-full h-full object-contain p-0.5"
                                onError={(e) => {
                                    e.currentTarget.style.display = 'none';
                                    if (e.currentTarget.nextElementSibling) {
                                        e.currentTarget.nextElementSibling.style.display = 'flex';
                                    }
                                }}
                            />
                            <span className="hidden text-slate-900 text-[9px] font-bold text-center leading-none">CPZ</span>
                        </div>
                        <div className="w-8 h-8 bg-white rounded-full flex items-center justify-center overflow-hidden border border-slate-700 relative">
                            <img 
                                src="/images/rmph.jpg" 
                                alt="RMPH Logo" 
                                decoding="async"
                                className="w-full h-full object-contain p-0.5"
                                onError={(e) => {
                                    e.currentTarget.style.display = 'none';
                                    if (e.currentTarget.nextElementSibling) {
                                        e.currentTarget.nextElementSibling.style.display = 'flex';
                                    }
                                }}
                            />
                            <span className="hidden text-rose-600 text-[9px] font-bold text-center leading-none">RMPH</span>
                        </div>
                    </div>
                    
                    <span className="text-base sm:text-lg font-bold tracking-tight border-l border-slate-700 pl-3 truncate">
                        <span className="text-white">RMPH</span> <span className="text-teal-400">Clearance</span>
                    </span>
                </div>

                {/* Right Actions */}
                <div className="flex items-center flex-wrap gap-3 sm:gap-5">
                    <Link
                        href={route('dashboard')}
                        aria-current={isDashboardPage ? 'page' : undefined}
                        className={`text-sm font-bold transition-colors rounded focus:outline-none focus-visible:ring-2 focus-visible:ring-teal-400 focus-visible:ring-offset-2 focus-visible:ring-offset-[#0f172a] ${
                            isDashboardPage ? 'text-teal-400' : 'text-white hover:text-teal-400'
                        }`}
                    >
                        Dashboard
                    </Link>

                    {auth?.user?.department === 'ICT / Admin' && isDemoActive && (
                        <Link
                            href="/admin/demo/route-patient"
                            aria-current={isDemoRoutePage ? 'page' : undefined}
                            className={`text-sm font-bold transition-colors rounded focus:outline-none focus-visible:ring-2 focus-visible:ring-amber-400 focus-visible:ring-offset-2 focus-visible:ring-offset-[#0f172a] ${
                                isDemoRoutePage ? 'text-amber-300' : 'text-amber-200/90 hover:text-amber-300'
                            }`}
                        >
                            Route Patient (Demo)
                        </Link>
                    )}

                    {auth?.user?.department === 'ICT / Admin' && (
                        <>
                            <Link
                                href="/supervisor"
                                aria-current={isSupervisorPage ? 'page' : undefined}
                                className={`text-sm font-bold transition-colors rounded focus:outline-none focus-visible:ring-2 focus-visible:ring-teal-400 focus-visible:ring-offset-2 focus-visible:ring-offset-[#0f172a] ${
                                    isSupervisorPage ? 'text-teal-400' : 'text-slate-300 hover:text-teal-400'
                                }`}
                            >
                                Supervisor View
                            </Link>
                            <Link
                                href="/qmo"
                                aria-current={isQmoPage ? 'page' : undefined}
                                className={`text-sm font-bold transition-colors rounded focus:outline-none focus-visible:ring-2 focus-visible:ring-teal-400 focus-visible:ring-offset-2 focus-visible:ring-offset-[#0f172a] ${
                                    isQmoPage ? 'text-teal-400' : 'text-slate-300 hover:text-teal-400'
                                }`}
                            >
                                QMO Portal
                            </Link>
                            <Link
                                href="/coh"
                                aria-current={isCohPage ? 'page' : undefined}
                                className={`text-sm font-bold transition-colors rounded focus:outline-none focus-visible:ring-2 focus-visible:ring-teal-400 focus-visible:ring-offset-2 focus-visible:ring-offset-[#0f172a] ${
                                    isCohPage ? 'text-teal-400' : 'text-slate-300 hover:text-teal-400'
                                }`}
                            >
                                COH II Reports
                            </Link>
                        </>
                    )}
                    
                    <div className="flex items-center space-x-2.5 sm:space-x-3">
                        {/* User Badge */}
                        <div className="bg-slate-800 rounded-full px-3 sm:px-4 py-1.5 flex items-center border border-slate-700 max-w-[160px] sm:max-w-[220px]">
                            <span className="inline-flex shrink-0 rounded-full h-2 w-2 mr-2 bg-teal-400" aria-hidden="true"></span>
                            <span className="text-xs font-extrabold tracking-wide uppercase truncate" title={auth?.user?.name || 'Staff'}>
                                {auth?.user?.name || 'Staff'}
                            </span>
                        </div>

                        {/* Log Out */}
                        <Link 
                            href={route('logout')} 
                            method="post" 
                            as="button"
                            className="border border-slate-600 rounded px-3 sm:px-4 py-1.5 text-xs font-bold tracking-wide hover:bg-slate-800 transition-colors uppercase focus:outline-none focus-visible:ring-2 focus-visible:ring-teal-400 focus-visible:ring-offset-2 focus-visible:ring-offset-[#0f172a]"
                        >
                            Log Out
                        </Link>
                    </div>
                </div>
            </nav>

            {isDemoActive && (
                <div
                    role="region"
                    aria-label="ICT Demo Mode notice"
                    className="print:hidden bg-amber-400 text-slate-950 border-b border-amber-500 px-4 sm:px-6 py-2.5 flex flex-wrap items-center justify-between gap-3 shadow-sm z-10"
                >
                    <div className="flex flex-wrap items-center gap-2.5 text-xs sm:text-sm">
                        <span className="bg-slate-950 text-amber-300 text-[11px] font-black uppercase tracking-wider px-2.5 py-1 rounded">
                            Demo Mode Active
                        </span>
                        {isDemoMaintenanceActive && (
                            <span className="bg-rose-600 text-white text-[11px] font-black uppercase tracking-wider px-2.5 py-1 rounded">
                                {ictDemo?.maintenance?.scope === 'selected'
                                    ? `Maintenance: ${ictDemo?.maintenance?.departments?.length || 0} Dept${ictDemo?.maintenance?.departments?.length === 1 ? '' : 's'}`
                                    : 'Maintenance Mode On'}
                            </span>
                        )}
                        <span className="font-semibold">
                            Isolated sandbox only. Changes never touch live hospital records, queues, iHOMIS, or /tv-queue.
                        </span>
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                        {isDemoMaintenanceActive && (
                            <>
                                <Link
                                    href="/admin/demo/maintenance-preview"
                                    className="bg-white hover:bg-amber-50 text-slate-950 border border-amber-600/40 rounded px-3 py-1 text-xs font-bold transition-colors"
                                >
                                    Preview Staff Screen
                                </Link>
                                <button
                                    type="button"
                                    disabled={isDemoActionRunning}
                                    onClick={handleDisableMaintenance}
                                    className="bg-rose-600 hover:bg-rose-700 text-white rounded px-3 py-1 text-xs font-bold transition-colors disabled:opacity-50"
                                >
                                    Turn Off Maintenance
                                </button>
                            </>
                        )}
                        <button
                            type="button"
                            disabled={isDemoActionRunning}
                            onClick={handleResetDemo}
                            className="bg-amber-100 hover:bg-white text-slate-950 border border-amber-600/40 rounded px-3 py-1 text-xs font-bold transition-colors disabled:opacity-50"
                        >
                            Reset Demo Data
                        </button>
                        <button
                            type="button"
                            disabled={isDemoActionRunning}
                            onClick={handleExitDemo}
                            className="bg-slate-950 hover:bg-slate-800 text-white rounded px-3 py-1 text-xs font-bold transition-colors disabled:opacity-50"
                        >
                            Exit Demo Mode
                        </button>
                    </div>
                </div>
            )}

            {showAnnouncement && (
                <div
                    role="status"
                    aria-label="System announcement"
                    className={`print:hidden border-b px-4 sm:px-6 py-2.5 flex flex-wrap items-center justify-between gap-3 text-xs sm:text-sm ${
                        systemAnnouncement.tone === 'alert'
                            ? 'bg-rose-50 border-rose-200 text-rose-950'
                            : systemAnnouncement.tone === 'warning'
                                ? 'bg-amber-50 border-amber-200 text-amber-950'
                                : 'bg-sky-50 border-sky-200 text-sky-950'
                    }`}
                >
                    <div className="flex flex-wrap items-center gap-2 min-w-0">
                        <span className={`px-2 py-0.5 rounded text-[11px] font-extrabold uppercase tracking-wider shrink-0 ${
                            systemAnnouncement.tone === 'alert'
                                ? 'bg-rose-600 text-white'
                                : systemAnnouncement.tone === 'warning'
                                    ? 'bg-amber-500 text-slate-950'
                                    : 'bg-sky-600 text-white'
                        }`}>
                            {systemAnnouncement.title || 'ICT Notice'}
                        </span>
                        {systemAnnouncement.message && (
                            <span className="font-medium break-words">
                                {systemAnnouncement.message}
                            </span>
                        )}
                    </div>
                    <button
                        type="button"
                        onClick={() => setDismissedAnnouncementKey(announcementKey)}
                        className="text-xs font-bold underline opacity-80 hover:opacity-100 shrink-0"
                    >
                        Dismiss
                    </button>
                </div>
            )}

            {/* Page Content */}
            <main className="flex-1 flex overflow-hidden print:overflow-visible print:block">
                {children}
            </main>

            {!isDemoActive && (
                <div className="print:hidden">
                    <StaffChatWidget currentUser={auth?.user} />
                </div>
            )}
        </div>
    );
}
