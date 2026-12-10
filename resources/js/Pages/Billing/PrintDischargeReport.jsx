import { useEffect, useRef } from 'react';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { formatSlipDate, formatTime12Hour } from '@/utils/dischargeFormatters';

const PERIODS = [
    { key: 'today', label: 'Today' },
    { key: '7days', label: 'Last 7 Days' },
    { key: 'monthly', label: 'Monthly' },
];

function formatMembership(slip) {
    if ((slip.form_type || 'F01') === 'F02') {
        return 'CADAVER RELEASE (F02)';
    }
    if (!slip.is_philhealth) {
        return 'NON-PHILHEALTH';
    }
    if (slip.is_indigent) {
        return 'PHILHEALTH (INDIGENT)';
    }
    if (slip.is_member_dependent) {
        return 'PHILHEALTH (MEMBER/DEP.)';
    }
    return 'PHILHEALTH';
}

export default function PrintDischargeReport({ slips = [], meta = {}, dispositions = [], wards = [] }) {
    const { auth } = usePage().props;
    const user = auth?.user;
    const summary = meta.summary || {};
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

    const applyFilter = (next) => {
        router.get(
            '/discharge-slips/report',
            {
                period: next.period ?? meta.period ?? 'today',
                month: next.month ?? meta.month ?? '',
                philhealth: next.philhealth ?? meta.philhealth ?? 'all',
                disposition: next.disposition ?? meta.disposition ?? 'all',
                ward: next.ward ?? meta.ward ?? 'all',
                form_type: next.form_type ?? meta.form_type ?? 'all',
                search: next.search ?? meta.search ?? '',
            },
            { preserveState: true, preserveScroll: true },
        );
    };

    return (
        <div className="min-h-screen bg-slate-200 print:bg-white font-sans text-slate-900">
            <Head title={`Discharge Slips Report - ${meta.period_label || 'Today'}`} />
            <style>{`
                @media print {
                    @page { size: 8.5in 11in portrait; margin: 0.25in; }
                    html, body { background: #ffffff !important; margin: 0 !important; padding: 0 !important; }
                    .no-print { display: none !important; }
                    .report-sheet-wrap { padding: 0 !important; }
                    .report-sheet { border: none !important; box-shadow: none !important; padding: 0 !important; max-width: none !important; }
                    thead { display: table-header-group; }
                    tfoot { display: table-footer-group; }
                    tr { break-inside: avoid; page-break-inside: avoid; }
                }
            `}</style>

            {/* Non-Print Control Toolbar */}
            <div className="no-print bg-slate-900 border-b-4 border-teal-500 text-white px-6 py-3 flex flex-wrap items-center justify-between gap-3 shadow-md">
                <div className="flex flex-wrap items-center gap-3">
                    <Link
                        href={user?.department === 'ICT / Admin' ? '/admin' : '/billing'}
                        className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-slate-800 hover:bg-slate-700 border border-slate-700 text-xs font-bold text-slate-100 transition-colors"
                    >
                        <svg className="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M15 19l-7-7 7-7" />
                        </svg>
                        <span>{user?.department === 'ICT / Admin' ? 'Back to ICT Portal' : 'Back to Billing'}</span>
                    </Link>

                    <div className="inline-flex p-0.5 bg-slate-800 border border-slate-700 rounded-lg" role="group" aria-label="Report period">
                        {PERIODS.map((p) => (
                            <button
                                key={p.key}
                                type="button"
                                onClick={() => applyFilter({ period: p.key })}
                                aria-pressed={meta.period === p.key}
                                className={`px-3 py-1 rounded-md text-xs font-bold transition-colors ${
                                    meta.period === p.key ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-300 hover:text-white'
                                }`}
                            >
                                {p.label}
                            </button>
                        ))}
                    </div>

                    {meta.period === 'monthly' && (
                        <input
                            type="month"
                            aria-label="Select month"
                            value={meta.month || ''}
                            onChange={(e) => applyFilter({ period: 'monthly', month: e.target.value })}
                            className="px-2.5 py-1 rounded-lg bg-slate-800 border border-slate-700 text-xs font-bold text-white focus:ring-2 focus:ring-teal-500"
                        />
                    )}

                    <select
                        aria-label="Filter by form type"
                        value={meta.form_type || 'all'}
                        onChange={(e) => applyFilter({ form_type: e.target.value })}
                        className="px-2.5 py-1 rounded-lg bg-slate-800 border border-slate-700 text-xs font-bold text-white focus:ring-2 focus:ring-teal-500"
                    >
                        <option value="all">All Forms</option>
                        <option value="F01">F01 · Discharge Slip</option>
                        <option value="F02">F02 · Cadaver Release</option>
                    </select>

                    <select
                        aria-label="Filter by ward"
                        value={meta.ward || 'all'}
                        onChange={(e) => applyFilter({ ward: e.target.value })}
                        className="px-2.5 py-1 rounded-lg bg-slate-800 border border-slate-700 text-xs font-bold text-white focus:ring-2 focus:ring-teal-500"
                    >
                        <option value="all">All Wards</option>
                        {wards.map((w) => (
                            <option key={w} value={w}>
                                {w}
                            </option>
                        ))}
                    </select>

                    <select
                        aria-label="Filter by PhilHealth membership"
                        value={meta.philhealth || 'all'}
                        onChange={(e) => applyFilter({ philhealth: e.target.value })}
                        className="px-2.5 py-1 rounded-lg bg-slate-800 border border-slate-700 text-xs font-bold text-white focus:ring-2 focus:ring-teal-500"
                    >
                        <option value="all">All Membership</option>
                        <option value="philhealth">PhilHealth</option>
                        <option value="non_philhealth">Non-PhilHealth</option>
                    </select>

                    <select
                        aria-label="Filter by disposition"
                        value={meta.disposition || 'all'}
                        onChange={(e) => applyFilter({ disposition: e.target.value })}
                        className="px-2.5 py-1 rounded-lg bg-slate-800 border border-slate-700 text-xs font-bold text-white focus:ring-2 focus:ring-teal-500"
                    >
                        <option value="all">All Dispositions</option>
                        {dispositions.map((d) => (
                            <option key={d} value={d}>
                                {d}
                            </option>
                        ))}
                    </select>
                </div>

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
                    <span>Print Report ({summary.total ?? 0})</span>
                </button>
            </div>

            {/* Printable Report Sheet */}
            <div className="report-sheet-wrap p-6 flex justify-center">
                <article className="report-sheet w-full max-w-[8in] bg-white border border-slate-300 shadow-sm p-6 text-slate-900">
                    {/* Official Header */}
                    <header className="flex items-center justify-between gap-4 border-b-2 border-slate-900 pb-3 mb-3">
                        <img src="/images/capiz.jpg" alt="Province of Capiz Seal" className="w-14 h-14 object-contain shrink-0" />
                        <div className="text-center flex-1">
                            <div className="text-[11px] font-bold uppercase tracking-widest text-slate-600">
                                Roxas Memorial Provincial Hospital
                            </div>
                            <h1 className="text-base font-extrabold uppercase tracking-tight text-slate-900 mt-0.5">
                                Discharge Slips Summary Report
                            </h1>
                            <div className="text-xs text-slate-700 mt-0.5">
                                Billing &amp; Claims Section · <span className="font-bold">{meta.period_label}:</span>{' '}
                                <span className="font-semibold">{meta.range_label}</span>
                                {meta.form_type && meta.form_type !== 'all' && (
                                    <>
                                        {' · '}
                                        <span className="font-bold">Form:</span>{' '}
                                        <span className="font-semibold">{meta.form_type === 'F02' ? 'F02 Cadaver Release' : 'F01 Discharge Slip'}</span>
                                    </>
                                )}
                                {meta.ward && meta.ward !== 'all' && (
                                    <>
                                        {' · '}
                                        <span className="font-bold">Ward:</span>{' '}
                                        <span className="font-semibold">{meta.ward}</span>
                                    </>
                                )}
                            </div>
                        </div>
                        <img src="/images/rmph.jpg" alt="RMPH Seal" className="w-14 h-14 object-contain shrink-0" />
                    </header>

                    {/* Summary Strip */}
                    <div className="flex flex-wrap items-center justify-between gap-2 text-[11px] bg-slate-50 border border-slate-300 px-3 py-2 mb-3 tabular-nums">
                        <div className="flex flex-wrap items-center gap-3">
                            <span>
                                <strong>Total Printed:</strong> {summary.total ?? 0}
                            </span>
                            <span>
                                (F01: {summary.f01_count ?? 0} · F02: {summary.f02_count ?? 0})
                            </span>
                            <span>·</span>
                            <span>
                                <strong>ER:</strong> {summary.er_count ?? 0}
                            </span>
                            <span>
                                <strong>Admitted/OPD:</strong> {summary.admitted_count ?? 0}
                            </span>
                            <span>·</span>
                            <span>
                                <strong>PhilHealth:</strong> {summary.philhealth ?? 0}
                            </span>
                            <span>
                                <strong>Non-PhilHealth:</strong> {summary.non_philhealth ?? 0}
                            </span>
                            <span>
                                <strong>Indigent:</strong> {summary.indigent ?? 0}
                            </span>
                        </div>
                        <div className="font-mono text-slate-600">
                            Generated: {meta.generated_at}
                        </div>
                    </div>

                    {/* Data Table */}
                    <table className="w-full border-collapse text-left text-[11px]">
                        <thead>
                            <tr className="bg-slate-100 border border-slate-400 text-slate-900 font-bold uppercase">
                                <th className="border border-slate-300 px-2 py-1.5 text-center w-8">#</th>
                                <th className="border border-slate-300 px-2 py-1.5 whitespace-nowrap">Control No.</th>
                                <th className="border border-slate-300 px-2 py-1.5 whitespace-nowrap">Hospital No.</th>
                                <th className="border border-slate-300 px-2 py-1.5">Patient Name</th>
                                <th className="border border-slate-300 px-2 py-1.5">Ward / Room</th>
                                <th className="border border-slate-300 px-2 py-1.5">Membership</th>
                                <th className="border border-slate-300 px-2 py-1.5">Disposition</th>
                                <th className="border border-slate-300 px-2 py-1.5 whitespace-nowrap">Date &amp; Time</th>
                                <th className="border border-slate-300 px-2 py-1.5">Billing Staff</th>
                            </tr>
                        </thead>
                        <tbody>
                            {slips.length === 0 ? (
                                <tr>
                                    <td colSpan={9} className="border border-slate-300 px-4 py-8 text-center text-xs text-slate-500">
                                        No printed discharge slips recorded for {meta.period_label} ({meta.range_label}).
                                    </td>
                                </tr>
                            ) : (
                                slips.map((slip, idx) => {
                                    const dateLabel = formatSlipDate(slip.billing_discharge_date || slip.slip_date);
                                    const timeLabel = formatTime12Hour(slip.billing_discharge_time);
                                    return (
                                        <tr key={slip.id}>
                                            <td className="border border-slate-300 px-2 py-1.5 text-center font-mono tabular-nums">
                                                {idx + 1}
                                            </td>
                                            <td className="border border-slate-300 px-2 py-1.5 font-mono tabular-nums whitespace-nowrap font-semibold">
                                                {slip.slip_number}
                                            </td>
                                            <td className="border border-slate-300 px-2 py-1.5 font-mono tabular-nums whitespace-nowrap">
                                                {slip.hospital_number}
                                            </td>
                                            <td className="border border-slate-300 px-2 py-1.5 font-bold uppercase">
                                                {slip.patient_name}
                                            </td>
                                            <td className="border border-slate-300 px-2 py-1.5">
                                                {slip.ward_room || '-'}
                                            </td>
                                            <td className="border border-slate-300 px-2 py-1.5 whitespace-nowrap">
                                                {formatMembership(slip)}
                                            </td>
                                            <td className="border border-slate-300 px-2 py-1.5 whitespace-nowrap">
                                                {slip.disposition || '-'}
                                            </td>
                                            <td className="border border-slate-300 px-2 py-1.5 tabular-nums whitespace-nowrap">
                                                {dateLabel}
                                                {timeLabel ? ` · ${timeLabel}` : ''}
                                            </td>
                                            <td className="border border-slate-300 px-2 py-1.5 uppercase">
                                                {slip.billing_staff_name || '-'}
                                            </td>
                                        </tr>
                                    );
                                })
                            )}
                        </tbody>
                    </table>

                    {/* Footer Signatory & Breakdown */}
                    <footer className="mt-5 pt-3 border-t border-slate-300 flex flex-col sm:flex-row justify-between items-start sm:items-end gap-4 text-[11px]">
                        <div className="text-slate-700">
                            <span className="font-bold">Disposition Breakdown:</span>{' '}
                            {dispositions
                                .map((d) => `${d}: ${summary.dispositions?.[d] ?? 0}`)
                                .join(' · ')}
                        </div>
                        <div className="text-center min-w-[210px] pt-4">
                            <div className="border-b border-slate-900 font-bold uppercase pb-0.5">
                                {(user?.name || '').toUpperCase()}
                            </div>
                            <div className="text-slate-600 italic mt-0.5">
                                Prepared by · Billing &amp; Claims Section
                            </div>
                        </div>
                    </footer>
                </article>
            </div>
        </div>
    );
}
