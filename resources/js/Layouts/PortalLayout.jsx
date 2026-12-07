import StaffChatWidget from '@/Components/StaffChatWidget';
import { Link, usePage } from '@inertiajs/react';

export default function PortalLayout({ children }) {
    const { props, url } = usePage();
    const { auth } = props;
    const isSupervisorPage = url.startsWith('/supervisor');
    const isDashboardPage = url === '/dashboard' || url === '/';

    return (
        <div className="min-h-screen bg-slate-50 font-sans flex flex-col">
            {/* Dark Top Navigation Bar */}
            <nav
                aria-label="Primary navigation"
                className="bg-[#0f172a] border-b-4 border-teal-500 text-white px-4 sm:px-6 py-3 flex flex-wrap justify-between items-center gap-3 shadow-md z-10"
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

                    {auth?.user?.department === 'ICT / Admin' && (
                        <Link
                            href="/supervisor"
                            aria-current={isSupervisorPage ? 'page' : undefined}
                            className={`text-sm font-bold transition-colors rounded focus:outline-none focus-visible:ring-2 focus-visible:ring-teal-400 focus-visible:ring-offset-2 focus-visible:ring-offset-[#0f172a] ${
                                isSupervisorPage ? 'text-teal-400' : 'text-slate-300 hover:text-teal-400'
                            }`}
                        >
                            Supervisor View
                        </Link>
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

            {/* Page Content */}
            <main className="flex-1 flex overflow-hidden">
                {children}
            </main>

            <StaffChatWidget currentUser={auth?.user} />
        </div>
    );
}
