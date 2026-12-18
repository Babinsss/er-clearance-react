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
    return <span className="text-[11px] text-slate-400">—</span>;
}

function SlaCell({ pct }) {
    if (pct === null || pct === undefined) {
        return <span className="text-xs text-slate-400 font-mono">—</span>;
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

export default function QmoScorecardsPanel({ overview, filters }) {
    const costCenters = overview?.costCenterScorecards || [];
    const wards = overview?.wardScorecards || [];

    const exportHref = `/qmo/scorecards/csv?days=${filters.days}&sla_target=${filters.sla_target}&e2e_sla=${filters.e2e_sla}&ward=${encodeURIComponent(filters.ward)}`;

    return (
        <div className="space-y-6">
            <div className="bg-white rounded-xl border border-slate-200 shadow-sm p-5 flex flex-wrap items-center justify-between gap-4">
                <div>
                    <h1 className="text-lg font-extrabold text-slate-900 tracking-tight">
                        Department &amp; Ward Scorecards
                    </h1>
                    <p className="text-xs text-slate-500 mt-0.5">
                        {filters.days}-day performance against {filters.sla_target}m station SLA target, with period-over-period delta
                    </p>
                </div>

                <a
                    href={exportHref}
                    className="inline-flex items-center gap-2 px-4 py-2 rounded-lg bg-teal-600 hover:bg-teal-700 text-white text-xs font-bold uppercase tracking-wider transition-colors"
                >
                    Export Scorecards CSV
                </a>
            </div>

            {/* Cost Center Scorecards */}
            <div className="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
                <div className="px-5 py-4 border-b border-slate-200 flex items-center justify-between">
                    <h2 className="text-sm font-extrabold text-slate-900 uppercase tracking-wider">
                        Cost Center Turnaround &amp; SLA Scorecard
                    </h2>
                    <span className="text-xs text-slate-500 font-mono">
                        Target: &le;{filters.sla_target}m
                    </span>
                </div>
                <div className="overflow-x-auto">
                    <table className="min-w-full divide-y divide-slate-200 text-xs">
                        <thead className="bg-slate-50 text-[11px] font-bold uppercase tracking-wider text-slate-500">
                            <tr>
                                <th className="px-4 py-3 text-left">Cost Center</th>
                                <th className="px-3 py-3 text-right">Cleared</th>
                                <th className="px-3 py-3 text-right">Off-Hours</th>
                                <th className="px-3 py-3 text-center">SLA %</th>
                                <th className="px-3 py-3 text-right">Median</th>
                                <th className="px-3 py-3 text-right">Avg</th>
                                <th className="px-3 py-3 text-right">P90</th>
                                <th className="px-3 py-3 text-right">Max</th>
                                <th className="px-3 py-3 text-right">Pending Now</th>
                                <th className="px-4 py-3 text-center">Trend</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100 bg-white">
                            {costCenters.map((row) => (
                                <tr key={row.department} className="hover:bg-slate-50/80">
                                    <td className="px-4 py-3 font-bold text-slate-900">{row.department}</td>
                                    <td className="px-3 py-3 text-right font-mono tabular-nums text-slate-700">{row.total_cleared}</td>
                                    <td className="px-3 py-3 text-right font-mono tabular-nums text-slate-500">{row.off_hours_cleared}</td>
                                    <td className="px-3 py-3 text-center"><SlaCell pct={row.sla_compliance_pct} /></td>
                                    <td className="px-3 py-3 text-right font-mono tabular-nums font-bold text-slate-900">{row.median_formatted}</td>
                                    <td className="px-3 py-3 text-right font-mono tabular-nums text-slate-600">{row.avg_formatted}</td>
                                    <td className="px-3 py-3 text-right font-mono tabular-nums text-amber-700 font-semibold">{row.p90_formatted}</td>
                                    <td className="px-3 py-3 text-right font-mono tabular-nums text-slate-500">{row.max_formatted}</td>
                                    <td className="px-3 py-3 text-right font-mono tabular-nums">
                                        {row.pending_now > 0 ? (
                                            <span className="px-2 py-0.5 rounded-full bg-amber-50 text-amber-800 border border-amber-200 font-bold">
                                                {row.pending_now}
                                            </span>
                                        ) : (
                                            <span className="text-slate-400">0</span>
                                        )}
                                    </td>
                                    <td className="px-4 py-3 text-center">
                                        <TrendBadge trend={row.trend} deltaMinutes={row.delta_minutes} />
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </div>

            {/* Ward Scorecards */}
            <div className="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
                <div className="px-5 py-4 border-b border-slate-200">
                    <h2 className="text-sm font-extrabold text-slate-900 uppercase tracking-wider">
                        Originating Ward Performance Scorecard
                    </h2>
                </div>
                <div className="overflow-x-auto">
                    <table className="min-w-full divide-y divide-slate-200 text-xs">
                        <thead className="bg-slate-50 text-[11px] font-bold uppercase tracking-wider text-slate-500">
                            <tr>
                                <th className="px-4 py-3 text-left">Ward / Unit</th>
                                <th className="px-3 py-3 text-right">Routed</th>
                                <th className="px-3 py-3 text-right">Completed</th>
                                <th className="px-3 py-3 text-right">Cancelled</th>
                                <th className="px-3 py-3 text-right">Rerouted</th>
                                <th className="px-3 py-3 text-right">Completion %</th>
                                <th className="px-3 py-3 text-right">Med Routing</th>
                                <th className="px-3 py-3 text-right">P90 Routing</th>
                                <th className="px-3 py-3 text-right">Med E2E</th>
                                <th className="px-4 py-3 text-right">Med MGH Lag</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100 bg-white">
                            {wards.length === 0 ? (
                                <tr>
                                    <td colSpan={10} className="px-4 py-8 text-center text-slate-400 italic">
                                        No ward routing activity recorded in this window.
                                    </td>
                                </tr>
                            ) : (
                                wards.map((w) => (
                                    <tr key={w.ward} className="hover:bg-slate-50/80">
                                        <td className="px-4 py-3 font-bold text-slate-900">{w.ward}</td>
                                        <td className="px-3 py-3 text-right font-mono tabular-nums text-slate-700">{w.total_routed}</td>
                                        <td className="px-3 py-3 text-right font-mono tabular-nums text-emerald-700 font-semibold">{w.completed_count}</td>
                                        <td className="px-3 py-3 text-right font-mono tabular-nums text-rose-700">{w.cancelled_count}</td>
                                        <td className="px-3 py-3 text-right font-mono tabular-nums text-amber-700">
                                            {w.rerouted_count} <span className="text-slate-400">({w.reroute_rate}%)</span>
                                        </td>
                                        <td className="px-3 py-3 text-right font-mono tabular-nums font-bold text-slate-800">
                                            {w.completion_rate !== null ? `${w.completion_rate}%` : '—'}
                                        </td>
                                        <td className="px-3 py-3 text-right font-mono tabular-nums font-bold text-slate-900">{w.median_routing_formatted}</td>
                                        <td className="px-3 py-3 text-right font-mono tabular-nums text-amber-700">{w.p90_routing_formatted}</td>
                                        <td className="px-3 py-3 text-right font-mono tabular-nums text-slate-700">{w.median_e2e_formatted}</td>
                                        <td className="px-4 py-3 text-right font-mono tabular-nums text-slate-600">{w.mgh_lag_median_formatted}</td>
                                    </tr>
                                ))
                            )}
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    );
}
