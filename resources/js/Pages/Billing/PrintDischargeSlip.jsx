import { useEffect, useRef } from 'react';
import { Head, Link, usePage } from '@inertiajs/react';
import FormBcsF01 from '@/Components/Discharge/FormBcsF01';
import FormBcsF02 from '@/Components/Discharge/FormBcsF02';

export default function PrintDischargeSlip({ slip }) {
    const { auth } = usePage().props;
    const isAdmin = auth?.user?.department === 'ICT / Admin';
    const isCadaver = (slip?.form_type || 'F01') === 'F02';
    const hasAutoPrinted = useRef(false);

    useEffect(() => {
        const params = new URLSearchParams(window.location.search);
        if (params.get('autoprint') !== '1') {
            return undefined;
        }
        if (hasAutoPrinted.current || window.__rmphAutoPrinted) {
            return undefined;
        }
        hasAutoPrinted.current = true;

        const timer = setTimeout(() => {
            if (window.__rmphAutoPrinted) {
                return;
            }
            window.__rmphAutoPrinted = true;
            window.focus();
            window.print();
        }, 600);

        return () => clearTimeout(timer);
    }, []);

    return (
        <div className="min-h-screen bg-slate-200 print:bg-white font-sans">
            <Head title={`${isCadaver ? 'Cadaver Release Slip' : 'Discharge Slip'} - ${slip.slip_number}`} />
            <style>
                {isCadaver
                    ? '@page { size: 8.5in 13in; margin: 0.15in; }'
                    : '@page { size: 8.5in 11in; margin: 0.15in; }'}
            </style>

            <div className="no-print bg-slate-900 border-b-4 border-teal-500 text-white px-6 py-3 flex flex-wrap items-center justify-between gap-3 shadow-md">
                <div className="flex items-center gap-3">
                    <Link
                        href={isAdmin ? '/admin' : '/billing'}
                        className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-slate-800 hover:bg-slate-700 border border-slate-700 text-xs font-bold text-slate-100 transition-colors"
                    >
                        <svg className="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M15 19l-7-7 7-7" />
                        </svg>
                        <span>{isAdmin ? 'Back to ICT Portal' : 'Back to Billing'}</span>
                    </Link>
                    <div className="text-xs text-slate-300 tabular-nums">
                        <span className="font-mono font-bold text-teal-400">{slip.slip_number}</span>
                        <span className="mx-2 text-slate-600">·</span>
                        <span className="font-bold text-white">{slip.patient_name}</span>
                        <span className="ml-1.5 font-mono text-slate-400">({slip.hospital_number})</span>
                    </div>
                </div>

                <div className="flex items-center gap-2">
                    <span className="text-xs font-mono text-slate-300 bg-slate-800 border border-slate-700 px-2.5 py-1 rounded-md">
                        {isCadaver ? '3-Up Folio (8.5×13)' : '2-Up Short Bond (8.5×11)'}
                    </span>
                    <button
                        type="button"
                        onClick={() => {
                            window.focus();
                            window.print();
                        }}
                        className="inline-flex items-center gap-1.5 px-4 py-1.5 rounded-lg bg-teal-600 hover:bg-teal-500 text-white text-xs font-bold shadow-sm transition-colors"
                    >
                        <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z" />
                        </svg>
                        <span>{isCadaver ? 'Print 3-Up F02' : 'Print 2-Up F01'}</span>
                    </button>
                </div>
            </div>

            {isCadaver ? (
                <div className="bcs-print-stage p-6 flex flex-col items-center gap-2">
                    <FormBcsF02 slip={slip} />
                    <div className="bcs-cut-divider bcs-cadaver-divider" aria-hidden="true">
                        <span>CUT HERE</span>
                    </div>
                    <FormBcsF02 slip={slip} />
                    <div className="bcs-cut-divider bcs-cadaver-divider" aria-hidden="true">
                        <span>CUT HERE</span>
                    </div>
                    <FormBcsF02 slip={slip} />
                </div>
            ) : (
                <div className="bcs-print-stage p-6 flex flex-col items-center gap-3">
                    <FormBcsF01 slip={slip} />
                    <div className="bcs-cut-divider" aria-hidden="true">
                        <span>CUT HERE</span>
                    </div>
                    <FormBcsF01 slip={slip} />
                </div>
            )}
        </div>
    );
}
