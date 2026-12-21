function TrendBadge({ trend, deltaMinutes }) {
    if (trend === 'improved') {
        return (
            <span className="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-bold bg-emerald-50 text-emerald-800 border border-emerald-200 font-mono tabular-nums">
                Faster ({deltaMinutes}m)
            </span>
        );
    }
    if (trend === 'regressed') {
        return (
            <span className="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-bold bg-rose-50 text-rose-800 border border-rose-200 font-mono tabular-nums">
                Slower (+{deltaMinutes}m)
            </span>
        );
    }
    if (trend === 'stable') {
        return (
            <span className="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-bold bg-slate-100 text-slate-700 border border-slate-200">
                Stable
            </span>
        );
    }
    return <span className="text-[11px] text-slate-600 font-mono">-</span>;
}

function SlaCell({ pct }) {
    if (pct === null || pct === undefined) {
        return <span className="text-xs text-slate-600 font-mono">-</span>;
    }
    const cls = pct >= 85
        ? 'bg-emerald-50 text-emerald-800 border-emerald-200'
        : pct >= 70
            ? 'bg-amber-50 text-amber-800 border-amber-200'
            : 'bg-rose-50 text-rose-800 border-rose-200';
    return (
        <span className={`inline-flex px-2 py-0.5 rounded-full border text-xs font-bold font-mono tabular-nums ${cls}`}>
            {pct}%
        </span>
    );
}

export default function QmoScorecardsPanel({ overview, filters, loading = false }) {
    const costCenters = overview?.costCenterScorecards || [];
    const wards = overview?.wardScorecards || [];

    return (
        <div className={`space-y-6 transition-opacity duration-150 ${loading ? 'opacity-65' : 'opacity-100'}`}>
            {/* Cost Center Scorecards */}
            <section className="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
                <div className="px-5 py-4 border-b border-slate-200 flex items-center justify-between gap-3">
                    <h2 id="qmo-cc-scorecard-heading" className="text-base font-bold text-slate-900 tracking-tight">
                        Cost Center Turnaround &amp; SLA Scorecard
                    </h2>
                    <span className="text-xs text-slate-600 font-mono tabular-nums">
                        Target: &le;{filters.sla_target}m
                    </span>
                </div>
                <div className="overflow-x-auto">
                    <table aria-labelledby="qmo-cc-scorecard-heading" className="min-w-full divide-y divide-slate-200 text-xs">
                        <thead className="bg-slate-50 text-[11px] font-bold uppercase tracking-wider text-slate-600">
                            <tr>
                                <th scope="col" className="sticky left-0 z-10 bg-slate-50 px-4 py-3 text-left shadow-[1px_0_0_0_#e2e8f0]">
                                    Cost Center
                                </th>
                                <th scope="col" className="px-3 py-3 text-right">Cleared</th>
                                <th scope="col" className="px-3 py-3 text-right">Off-Hours</th>
                                <th scope="col" className="px-3 py-3 text-center">SLA %</th>
                                <th scope="col" className="px-3 py-3 text-right">Median</th>
                                <th scope="col" className="px-3 py-3 text-right">Avg</th>
                                <th scope="col" className="px-3 py-3 text-right">P90</th>
                                <th scope="col" className="px-3 py-3 text-right">Max</th>
                                <th scope="col" className="px-3 py-3 text-right">Pending Now</th>
                                <th scope="col" className="px-4 py-3 text-center">Trend</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100 bg-white">
                            {costCenters.length === 0 ? (
                                <tr>
                                    <td colSpan={10} className="px-4 py-8 text-center text-sm text-slate-600 italic">
                                        No cost center turnaround activity recorded in this window.
                                    </td>
                                </tr>
                            ) : (
                                costCenters.map((row) => (
                                    <tr key={row.department} className="group hover:bg-slate-50">
                                        <td className="sticky left-0 z-10 bg-white group-hover:bg-slate-50 px-4 py-3 font-bold text-slate-900 whitespace-nowrap shadow-[1px_0_0_0_#f1f5f9]">
                                            {row.department}
                                        </td>
                                        <td className="px-3 py-3 text-right font-mono tabular-nums text-slate-700">{row.total_cleared}</td>
                                        <td className="px-3 py-3 text-right font-mono tabular-nums text-slate-600">{row.off_hours_cleared}</td>
                                        <td className="px-3 py-3 text-center"><SlaCell pct={row.sla_compliance_pct} /></td>
                                        <td className="px-3 py-3 text-right font-mono tabular-nums font-bold text-slate-900">{row.median_formatted}</td>
                                        <td className="px-3 py-3 text-right font-mono tabular-nums text-slate-600">{row.avg_formatted}</td>
                                        <td className="px-3 py-3 text-right font-mono tabular-nums text-amber-700 font-semibold">{row.p90_formatted}</td>
                                        <td className="px-3 py-3 text-right font-mono tabular-nums text-slate-600">{row.max_formatted}</td>
                                        <td className="px-3 py-3 text-right font-mono tabular-nums">
                                            {row.pending_now > 0 ? (
                                                <span className="px-2 py-0.5 rounded-full bg-amber-50 text-amber-800 border border-amber-200 font-bold">
                                                    {row.pending_now}
                                                </span>
                                            ) : (
                                                <span className="text-slate-600">0</span>
                                            )}
                                        </td>
                                        <td className="px-4 py-3 text-center">
                                            <TrendBadge trend={row.trend} deltaMinutes={row.delta_minutes} />
                                        </td>
                                    </tr>
                                ))
                            )}
                        </tbody>
                    </table>
                </div>
            </section>

            {/* Ward Scorecards */}
            <section className="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
                <div className="px-5 py-4 border-b border-slate-200">
                    <h2 id="qmo-ward-scorecard-heading" className="text-base font-bold text-slate-900 tracking-tight">
                        Originating Ward Performance Scorecard
                    </h2>
                </div>
                <div className="overflow-x-auto">
                    <table aria-labelledby="qmo-ward-scorecard-heading" className="min-w-full divide-y divide-slate-200 text-xs">
                        <thead className="bg-slate-50 text-[11px] font-bold uppercase tracking-wider text-slate-600">
                            <tr>
                                <th scope="col" className="sticky left-0 z-10 bg-slate-50 px-4 py-3 text-left shadow-[1px_0_0_0_#e2e8f0]">
                                    Ward / Unit
                                </th>
                                <th scope="col" className="px-3 py-3 text-right">Routed</th>
                                <th scope="col" className="px-3 py-3 text-right">Completed</th>
                                <th scope="col" className="px-3 py-3 text-right">Cancelled</th>
                                <th scope="col" className="px-3 py-3 text-right">Rerouted</th>
                                <th scope="col" className="px-3 py-3 text-right">Completion %</th>
                                <th scope="col" className="px-3 py-3 text-right">Med Routing</th>
                                <th scope="col" className="px-3 py-3 text-right">P90 Routing</th>
                                <th scope="col" className="px-3 py-3 text-right">Med E2E</th>
                                <th scope="col" className="px-4 py-3 text-right">Med MGH Lag</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100 bg-white">
                            {wards.length === 0 ? (
                                <tr>
                                    <td colSpan={10} className="px-4 py-8 text-center text-sm text-slate-600 italic">
                                        No ward routing activity recorded in this window.
                                    </td>
                                </tr>
                            ) : (
                                wards.map((w) => (
                                    <tr key={w.ward} className="group hover:bg-slate-50">
                                        <td className="sticky left-0 z-10 bg-white group-hover:bg-slate-50 px-4 py-3 font-bold text-slate-900 whitespace-nowrap shadow-[1px_0_0_0_#f1f5f9]">
                                            {w.ward}
                                        </td>
                                        <td className="px-3 py-3 text-right font-mono tabular-nums text-slate-700">{w.total_routed}</td>
                                        <td className="px-3 py-3 text-right font-mono tabular-nums text-emerald-700 font-semibold">{w.completed_count}</td>
                                        <td className="px-3 py-3 text-right font-mono tabular-nums text-rose-700">{w.cancelled_count}</td>
                                        <td className="px-3 py-3 text-right font-mono tabular-nums text-amber-800">
                                            {w.rerouted_count} <span className="text-slate-600">({w.reroute_rate}%)</span>
                                        </td>
                                        <td className="px-3 py-3 text-right font-mono tabular-nums font-bold text-slate-900">
                                            {w.completion_rate !== null ? `${w.completion_rate}%` : '-'}
                                        </td>
                                        <td className="px-3 py-3 text-right font-mono tabular-nums font-bold text-slate-900">{w.median_routing_formatted}</td>
                                        <td className="px-3 py-3 text-right font-mono tabular-nums text-amber-700 font-semibold">{w.p90_routing_formatted}</td>
                                        <td className="px-3 py-3 text-right font-mono tabular-nums text-slate-700">{w.median_e2e_formatted}</td>
                                        <td className="px-4 py-3 text-right font-mono tabular-nums text-slate-600">{w.mgh_lag_median_formatted}</td>
                                    </tr>
                                ))
                            )}
                        </tbody>
                    </table>
                </div>
            </section>
        </div>
    );
}
