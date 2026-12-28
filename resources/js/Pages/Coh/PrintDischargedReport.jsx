import { useEffect, useRef } from 'react';
import { Head, Link } from '@inertiajs/react';
import CohPrintableSheet from '@/Components/CohPrintableSheet';

export default function PrintDischargedReport({
    report = {},
    generatedBy = '',
    generatedDepartment = '',
}) {
    const hasTriggeredPrint = useRef(false);

    useEffect(() => {
        if (hasTriggeredPrint.current) {
            return undefined;
        }
        hasTriggeredPrint.current = true;

        const timer = setTimeout(() => {
            window.focus();
            window.print();
        }, 600);

        return () => clearTimeout(timer);
    }, []);

    const filters = report.filters || {};
    const philhealthLabel = filters.philhealth === 'philhealth'
        ? 'PhilHealth Only'
        : filters.philhealth === 'non_philhealth'
            ? 'Non-PhilHealth Only'
            : 'All (PhilHealth & Non-PhilHealth)';

    return (
        <div className="min-h-screen bg-slate-200 print:bg-white font-sans text-slate-900">
            <Head title={`COH II Discharged Patients Report (${report.range_label || ''})`} />
            <style>{`
                @media print {
                    @page { size: 8.5in 11in landscape; margin: 0.3in; }
                    html, body { background: #ffffff !important; margin: 0 !important; padding: 0 !important; }
                    .no-print { display: none !important; }
                    .report-sheet-wrap { padding: 0 !important; }
                    .report-sheet { border: none !important; box-shadow: none !important; padding: 0 !important; max-width: none !important; }
                    thead { display: table-header-group; }
                    tr { break-inside: avoid; page-break-inside: avoid; }
                }
            `}</style>

            <div className="no-print bg-slate-900 border-b-4 border-teal-500 text-white px-6 py-3 flex flex-wrap items-center justify-between gap-3 shadow-md">
                <div className="flex items-center gap-3">
                    <Link
                        href="/coh"
                        className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-slate-800 hover:bg-slate-700 border border-slate-700 text-xs font-bold text-slate-100"
                    >
                        Back to COH II Portal
                    </Link>
                    <span className="text-xs text-slate-300 font-semibold">
                        {report.range_label} · {philhealthLabel}
                    </span>
                </div>
                <button
                    type="button"
                    onClick={() => window.print()}
                    className="px-4 py-1.5 rounded-lg bg-teal-600 hover:bg-teal-500 text-white text-xs font-bold shadow-sm"
                >
                    Print / Save PDF
                </button>
            </div>

            <div className="report-sheet-wrap p-4 sm:p-8">
                <CohPrintableSheet
                    report={report}
                    generatedBy={generatedBy}
                    generatedDepartment={generatedDepartment}
                />
            </div>
        </div>
    );
}
