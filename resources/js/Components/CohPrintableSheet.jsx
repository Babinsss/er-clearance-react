export default function CohPrintableSheet({
    report = {},
    generatedBy = '',
    generatedDepartment = '',
}) {
    const filters = report.filters || {};
    const summary = report.filtered_summary || report.summary || {};
    const records = report.records || [];
    const wardBreakdown = report.ward_breakdown || [];

    const philhealthLabel = filters.philhealth === 'philhealth'
        ? 'PhilHealth Only'
        : filters.philhealth === 'non_philhealth'
            ? 'Non-PhilHealth Only'
            : 'All (PhilHealth & Non-PhilHealth)';

    return (
        <div className="report-sheet max-w-6xl mx-auto bg-white border border-slate-300 shadow-lg p-6 sm:p-8 space-y-5">
            {/* Official Header */}
            <div className="border-b-2 border-slate-800 pb-4 flex items-center justify-between gap-4">
                <div className="flex items-center gap-3">
                    <img src="/images/capiz.jpg" alt="Province of Capiz" className="w-12 h-12 object-contain" />
                    <div>
                        <div className="text-[11px] font-bold uppercase tracking-wider text-slate-600">
                            Republic of the Philippines · Province of Capiz
                        </div>
                        <div className="text-base font-extrabold uppercase tracking-tight text-slate-900">
                            Roxas Memorial Provincial Hospital
                        </div>
                        <div className="text-xs font-bold text-teal-800">
                            Office of the Chief of Hospital II (COH II)
                        </div>
                    </div>
                </div>
                <div className="text-right">
                    <div className="text-sm font-extrabold uppercase text-slate-900">
                        Discharged Patients Report
                    </div>
                    <div className="text-xs font-semibold text-slate-700">
                        Period: {report.range_label || '-'}
                    </div>
                    <div className="text-[11px] text-slate-500">
                        Generated: {report.synced_at || '-'}
                    </div>
                </div>
            </div>

            {/* Filter Metadata & Summary */}
            <div className="grid grid-cols-2 sm:grid-cols-5 gap-3 bg-slate-50 border border-slate-200 rounded-lg p-3 text-xs">
                <div>
                    <div className="text-[10px] font-bold uppercase text-slate-500">Total Discharged</div>
                    <div className="text-lg font-extrabold text-slate-900 tabular-nums">{(summary.total ?? 0).toLocaleString()}</div>
                </div>
                <div>
                    <div className="text-[10px] font-bold uppercase text-emerald-700">PhilHealth</div>
                    <div className="text-lg font-extrabold text-emerald-900 tabular-nums">
                        {(summary.philhealth ?? 0).toLocaleString()} ({summary.philhealth_pct ?? 0}%)
                    </div>
                </div>
                <div>
                    <div className="text-[10px] font-bold uppercase text-slate-500">Non-PhilHealth</div>
                    <div className="text-lg font-extrabold text-slate-900 tabular-nums">
                        {(summary.non_philhealth ?? 0).toLocaleString()} ({summary.non_philhealth_pct ?? 0}%)
                    </div>
                </div>
                <div>
                    <div className="text-[10px] font-bold uppercase text-amber-700">NBB / OECB</div>
                    <div className="text-sm font-bold text-slate-800 tabular-nums mt-1">
                        {(summary.nbb ?? 0).toLocaleString()} NBB · {(summary.oecb ?? 0).toLocaleString()} OECB
                    </div>
                </div>
                <div>
                    <div className="text-[10px] font-bold uppercase text-slate-500">Active Filters</div>
                    <div className="text-[11px] font-semibold text-slate-700 mt-0.5">
                        {philhealthLabel}
                        {filters.ward && filters.ward !== 'all' ? ` · ${filters.ward}` : ''}
                        {filters.disposition && filters.disposition !== 'all' ? ` · ${filters.disposition}` : ''}
                    </div>
                </div>
            </div>

            {report.truncated_export && (
                <div className="text-[11px] font-semibold text-amber-800 bg-amber-50 border border-amber-200 rounded px-3 py-1.5">
                    Showing the first {records.length.toLocaleString()} records out of {(report.pagination?.total ?? records.length).toLocaleString()} total matches. Narrow the date range or ward filter to print a complete subset.
                </div>
            )}

            {/* Ward Breakdown Summary */}
            {wardBreakdown.length > 0 && (
                <div>
                    <h2 className="text-xs font-extrabold uppercase tracking-wider text-slate-700 mb-1.5">
                        Summary by Ward
                    </h2>
                    <table className="w-full border-collapse border border-slate-300 text-xs">
                        <thead className="bg-slate-100">
                            <tr>
                                <th className="border border-slate-300 px-2.5 py-1.5 text-left font-bold">Ward</th>
                                <th className="border border-slate-300 px-2.5 py-1.5 text-right font-bold">Total</th>
                                <th className="border border-slate-300 px-2.5 py-1.5 text-right font-bold">PhilHealth</th>
                                <th className="border border-slate-300 px-2.5 py-1.5 text-right font-bold">NBB</th>
                                <th className="border border-slate-300 px-2.5 py-1.5 text-right font-bold">Non-PhilHealth</th>
                            </tr>
                        </thead>
                        <tbody>
                            {wardBreakdown.map((w) => (
                                <tr key={w.ward}>
                                    <td className="border border-slate-300 px-2.5 py-1 font-semibold">{w.ward}</td>
                                    <td className="border border-slate-300 px-2.5 py-1 text-right tabular-nums font-bold">{w.total}</td>
                                    <td className="border border-slate-300 px-2.5 py-1 text-right tabular-nums">{w.philhealth}</td>
                                    <td className="border border-slate-300 px-2.5 py-1 text-right tabular-nums">{w.nbb}</td>
                                    <td className="border border-slate-300 px-2.5 py-1 text-right tabular-nums">{w.non_philhealth}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}

            {/* Detailed Discharged Patients Table */}
            <div>
                <h2 className="text-xs font-extrabold uppercase tracking-wider text-slate-700 mb-1.5">
                    Discharged Patients List ({records.length.toLocaleString()})
                </h2>
                <table className="w-full border-collapse border border-slate-300 text-[11px]">
                    <thead className="bg-slate-100">
                        <tr>
                            <th className="border border-slate-300 px-2 py-1.5 text-left font-bold">#</th>
                            <th className="border border-slate-300 px-2 py-1.5 text-left font-bold">Hospital No.</th>
                            <th className="border border-slate-300 px-2 py-1.5 text-left font-bold">Patient Name</th>
                            <th className="border border-slate-300 px-2 py-1.5 text-left font-bold">Ward / Service</th>
                            <th className="border border-slate-300 px-2 py-1.5 text-left font-bold">Admitted</th>
                            <th className="border border-slate-300 px-2 py-1.5 text-left font-bold">Discharged</th>
                            <th className="border border-slate-300 px-2 py-1.5 text-center font-bold">LOS</th>
                            <th className="border border-slate-300 px-2 py-1.5 text-left font-bold">Disposition</th>
                            <th className="border border-slate-300 px-2 py-1.5 text-left font-bold">PhilHealth Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        {records.length === 0 ? (
                            <tr>
                                <td colSpan="9" className="border border-slate-300 px-3 py-6 text-center text-slate-500">
                                    No discharged patients found for the selected filters.
                                </td>
                            </tr>
                        ) : (
                            records.map((row, idx) => (
                                <tr key={row.enccode}>
                                    <td className="border border-slate-300 px-2 py-1 tabular-nums">{idx + 1}</td>
                                    <td className="border border-slate-300 px-2 py-1 font-mono tabular-nums">{row.hpercode}</td>
                                    <td className="border border-slate-300 px-2 py-1 font-bold">{row.patient_name}</td>
                                    <td className="border border-slate-300 px-2 py-1">
                                        {row.ward}{row.service_type ? ` (${row.service_type})` : ''}
                                    </td>
                                    <td className="border border-slate-300 px-2 py-1 tabular-nums">{row.admdate_formatted}</td>
                                    <td className="border border-slate-300 px-2 py-1 tabular-nums">{row.disdate_formatted}</td>
                                    <td className="border border-slate-300 px-2 py-1 text-center tabular-nums">
                                        {row.length_of_stay_days !== null ? `${row.length_of_stay_days}d` : '-'}
                                    </td>
                                    <td className="border border-slate-300 px-2 py-1">{row.disposition}</td>
                                    <td className="border border-slate-300 px-2 py-1 font-bold">
                                        {row.philhealth_label}
                                        {row.is_nbb ? ' (NBB)' : ''}
                                        {row.is_oecb ? ' (OECB)' : ''}
                                    </td>
                                </tr>
                            ))
                        )}
                    </tbody>
                </table>
            </div>

            {/* Footer Sign-off */}
            <div className="pt-4 border-t border-slate-300 flex justify-between items-end text-xs">
                <div>
                    <div className="text-[10px] uppercase font-bold text-slate-500">Generated By</div>
                    <div className="font-bold text-slate-900 mt-1">{generatedBy || 'COH II Staff'}</div>
                    <div className="text-[11px] text-slate-600">{generatedDepartment || 'COH II (Chief of Hospital II)'}</div>
                </div>
                <div className="text-right text-[11px] text-slate-500">
                    RMPH Clearance System · Read-Only iHOMIS Discharged Census
                </div>
            </div>
        </div>
    );
}
