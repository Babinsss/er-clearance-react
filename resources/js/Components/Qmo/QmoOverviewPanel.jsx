import { useMemo, useState } from 'react';

function DeltaBadge({ current, previous, suffix = '%', higherIsBetter = true }) {
    if (current === null || current === undefined || previous === null || previous === undefined) {
        return <span className="text-[11px] text-slate-500 font-medium">No prior period baseline</span>;
    }
    const diff = Number((current - previous).toFixed(1));
    if (Math.abs(diff) < 0.5) {
        return <span className="text-[11px] text-slate-600 font-semibold">Steady vs prior period</span>;
    }
    const isGood = higherIsBetter ? diff > 0 : diff < 0;
    const sign = diff > 0 ? '+' : '';
    return (
        <span className={`inline-flex items-center text-[11px] font-bold font-mono tabular-nums ${isGood ? 'text-emerald-700' : 'text-rose-700'}`}>
            {sign}{diff}{suffix} vs prior
        </span>
    );
}

function SlaPill({ pct }) {
    if (pct === null || pct === undefined) {
        return <span className="text-xs text-slate-500 font-mono">—</span>;
    }
    let tone = 'bg-emerald-50 text-emerald-800 border-emerald-200';
    if (pct < 70) tone = 'bg-rose-50 text-rose-800 border-rose-200';
    else if (pct < 85) tone = 'bg-amber-50 text-amber-800 border-amber-200';
    return (
        <span className={`inline-flex items-center px-2 py-0.5 rounded-full border text-[11px] font-bold font-mono tabular-nums ${tone}`}>
            {pct}%
        </span>
    );
}

export default function QmoOverviewPanel({
    overview,
    wards = [],
    filters,
    loading = false,
    onFilterChange,
    onFlagVariance,
    onNavigateTab,
}) {
    const kpis = overview?.kpis || {};
    const stageTiming = useMemo(() => overview?.stageTiming || [], [overview?.stageTiming]);
    const breakdowns = overview?.breakdowns || {};
    const rootCause = overview?.rootCauseAnalysis || { total_remarks: 0, categories: [] };
    const stalledCases = overview?.stalledCases || [];
    const dailyTrend = useMemo(() => overview?.dailyTrend || [], [overview?.dailyTrend]);

    const [hoveredDay, setHoveredDay] = useState(null);

    const maxRoutedDay = useMemo(
        () => Math.max(...dailyTrend.map((d) => d.routed || 0), 1),
        [dailyTrend]
    );

    const totalStageMedianSeconds = useMemo(
        () => stageTiming.reduce((sum, st) => sum + (st.median_seconds || 0), 0),
        [stageTiming]
    );

    const routingTat = kpis.routing_tat || {};
    const e2eTat = kpis.end_to_end_tat || {};
    const openCapaCount = (kpis.variances?.open ?? 0) + (kpis.variances?.under_review ?? 0);

    return (
        <div className="space-y-5">
            {/* TOP UNIFIED COMMAND & KPI SURFACE */}
            <section className="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
                {/* Header & Filter Bar */}
                <div className="px-5 py-4 border-b border-slate-200 flex flex-col xl:flex-row xl:items-center xl:justify-between gap-4">
                    <div className="min-w-0">
                        <div className="flex items-center gap-2.5 flex-wrap">
                            <h1 className="text-lg font-extrabold text-slate-900 tracking-tight">
                                Quality Management Overview
                            </h1>
                            {loading && (
                                <span className="inline-flex items-center px-2 py-0.5 rounded-full bg-teal-50 border border-teal-200 text-[11px] font-bold text-teal-800">
                                    Updating...
                                </span>
                            )}
                        </div>
                        <p className="text-xs text-slate-500 mt-0.5">
                            SLA compliance, discharge stage timing, delay root causes, and active stalled queues
                        </p>
                    </div>

                    <div className="grid grid-cols-2 sm:grid-cols-4 gap-2.5 shrink-0">
                        <div>
                            <label htmlFor="qmo-filter-window" className="block text-[11px] font-bold uppercase tracking-wider text-slate-500 mb-1">
                                Window
                            </label>
                            <select
                                id="qmo-filter-window"
                                value={filters.days}
                                onChange={(e) => onFilterChange({ days: Number(e.target.value) })}
                                className="w-full rounded-lg border-slate-300 bg-slate-50 py-1.5 pl-2.5 pr-7 text-xs font-bold text-slate-800 focus:border-teal-600 focus:ring-teal-600"
                            >
                                <option value={7}>Last 7 Days</option>
                                <option value={14}>Last 14 Days</option>
                                <option value={30}>Last 30 Days</option>
                                <option value={90}>Last 90 Days</option>
                            </select>
                        </div>

                        <div>
                            <label htmlFor="qmo-filter-station-sla" className="block text-[11px] font-bold uppercase tracking-wider text-slate-500 mb-1">
                                Station SLA
                            </label>
                            <select
                                id="qmo-filter-station-sla"
                                value={filters.sla_target}
                                onChange={(e) => onFilterChange({ sla_target: Number(e.target.value) })}
                                className="w-full rounded-lg border-slate-300 bg-slate-50 py-1.5 pl-2.5 pr-7 text-xs font-bold text-slate-800 focus:border-teal-600 focus:ring-teal-600"
                            >
                                <option value={15}>15 mins</option>
                                <option value={30}>30 mins</option>
                                <option value={45}>45 mins</option>
                                <option value={60}>60 mins</option>
                            </select>
                        </div>

                        <div>
                            <label htmlFor="qmo-filter-e2e-sla" className="block text-[11px] font-bold uppercase tracking-wider text-slate-500 mb-1">
                                End-to-End SLA
                            </label>
                            <select
                                id="qmo-filter-e2e-sla"
                                value={filters.e2e_sla}
                                onChange={(e) => onFilterChange({ e2e_sla: Number(e.target.value) })}
                                className="w-full rounded-lg border-slate-300 bg-slate-50 py-1.5 pl-2.5 pr-7 text-xs font-bold text-slate-800 focus:border-teal-600 focus:ring-teal-600"
                            >
                                <option value={45}>45 mins</option>
                                <option value={60}>60 mins</option>
                                <option value={90}>90 mins</option>
                                <option value={120}>120 mins</option>
                            </select>
                        </div>

                        <div>
                            <label htmlFor="qmo-filter-ward" className="block text-[11px] font-bold uppercase tracking-wider text-slate-500 mb-1">
                                Originating Ward
                            </label>
                            <select
                                id="qmo-filter-ward"
                                value={filters.ward}
                                onChange={(e) => onFilterChange({ ward: e.target.value })}
                                className="w-full rounded-lg border-slate-300 bg-slate-50 py-1.5 pl-2.5 pr-7 text-xs font-bold text-slate-800 focus:border-teal-600 focus:ring-teal-600"
                            >
                                <option value="all">All Wards</option>
                                {wards.map((w) => (
                                    <option key={w} value={w}>{w}</option>
                                ))}
                            </select>
                        </div>
                    </div>
                </div>

                {/* Unified 4-Column Executive KPI Strip */}
                <div className="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 divide-y sm:divide-y-0 sm:divide-x divide-slate-200">
                    {/* KPI 1: Station SLA */}
                    <div className="p-4 sm:p-5 flex flex-col justify-between gap-2">
                        <div className="flex items-center justify-between gap-2">
                            <span className="text-[11px] font-bold uppercase tracking-wider text-slate-500">
                                Station SLA (&le;{filters.sla_target}m)
                            </span>
                            <SlaPill pct={kpis.cost_center_sla_rate} />
                        </div>
                        <div>
                            <div className="text-2xl font-extrabold text-slate-900 font-mono tabular-nums leading-tight">
                                {kpis.cost_center_sla_rate !== null && kpis.cost_center_sla_rate !== undefined
                                    ? `${kpis.cost_center_sla_rate}%`
                                    : '—'}
                            </div>
                            <div className="text-xs text-slate-500 mt-0.5 font-mono tabular-nums">
                                {kpis.cost_center_sla_measured ?? 0} measured sign-offs
                            </div>
                        </div>
                        <div className="pt-2 border-t border-slate-100">
                            <DeltaBadge current={kpis.cost_center_sla_rate} previous={kpis.prev_cost_center_sla_rate} />
                        </div>
                    </div>

                    {/* KPI 2: End-to-End SLA */}
                    <div className="p-4 sm:p-5 flex flex-col justify-between gap-2">
                        <div className="flex items-center justify-between gap-2">
                            <span className="text-[11px] font-bold uppercase tracking-wider text-slate-500">
                                End-to-End (&le;{filters.e2e_sla}m)
                            </span>
                            <SlaPill pct={kpis.end_to_end_sla_rate} />
                        </div>
                        <div>
                            <div className="flex items-baseline gap-1.5">
                                <span className="text-2xl font-extrabold text-slate-900 font-mono tabular-nums leading-tight">
                                    {e2eTat.median_formatted || '—'}
                                </span>
                                <span className="text-xs font-semibold text-slate-500">median</span>
                            </div>
                            <div className="text-xs text-slate-500 mt-0.5 font-mono tabular-nums">
                                P90 {e2eTat.p90_formatted || '—'} &middot; {kpis.end_to_end_sla_measured ?? 0} archived
                            </div>
                        </div>
                        <div className="pt-2 border-t border-slate-100">
                            <DeltaBadge current={kpis.end_to_end_sla_rate} previous={kpis.prev_e2e_sla_rate} />
                        </div>
                    </div>

                    {/* KPI 3: Routing Volume & Integrity */}
                    <div className="p-4 sm:p-5 flex flex-col justify-between gap-2">
                        <div className="flex items-center justify-between gap-2">
                            <span className="text-[11px] font-bold uppercase tracking-wider text-slate-500">
                                Volume &amp; Integrity
                            </span>
                            <span className="text-[11px] font-bold px-2 py-0.5 rounded-full bg-slate-100 text-slate-700 border border-slate-200 font-mono tabular-nums">
                                {kpis.total_routed ?? 0} routed
                            </span>
                        </div>
                        <div>
                            <div className="flex items-baseline gap-1.5">
                                <span className="text-2xl font-extrabold text-slate-900 font-mono tabular-nums leading-tight">
                                    {routingTat.median_formatted || '—'}
                                </span>
                                <span className="text-xs font-semibold text-slate-500">routing med</span>
                            </div>
                            <div className="text-xs text-slate-600 mt-0.5 flex flex-wrap items-center gap-x-2 gap-y-0.5 font-mono tabular-nums">
                                <span>Comp {kpis.completion_rate ?? '—'}%</span>
                                <span className="text-slate-300">/</span>
                                <span className="text-amber-700 font-semibold">Reroute {kpis.rerouted_count ?? 0}</span>
                                <span className="text-slate-300">/</span>
                                <span className="text-rose-700 font-semibold">Cancel {kpis.cancelled_count ?? 0}</span>
                            </div>
                        </div>
                        <div className="pt-2 border-t border-slate-100">
                            <button
                                type="button"
                                onClick={() => onNavigateTab('audit')}
                                className="text-[11px] font-bold text-teal-700 hover:text-teal-900 focus:outline-none focus-visible:underline"
                            >
                                Inspect audit trail &rarr;
                            </button>
                        </div>
                    </div>

                    {/* KPI 4: Stalled & Open CAPA */}
                    <div className="p-4 sm:p-5 flex flex-col justify-between gap-2">
                        <div className="flex items-center justify-between gap-2">
                            <span className="text-[11px] font-bold uppercase tracking-wider text-slate-500">
                                Stalled &amp; CAPA
                            </span>
                            {(kpis.stalled_over_2h > 0 || (kpis.variances?.overdue ?? 0) > 0) ? (
                                <span className="text-[11px] font-bold px-2 py-0.5 rounded-full bg-rose-50 text-rose-700 border border-rose-200">
                                    Attention
                                </span>
                            ) : (
                                <span className="text-[11px] font-bold px-2 py-0.5 rounded-full bg-emerald-50 text-emerald-700 border border-emerald-200">
                                    Nominal
                                </span>
                            )}
                        </div>
                        <div>
                            <div className="flex items-baseline gap-2.5 flex-wrap">
                                <div className="flex items-baseline gap-1">
                                    <span className="text-2xl font-extrabold text-slate-900 font-mono tabular-nums leading-tight">
                                        {kpis.stalled_over_2h ?? 0}
                                    </span>
                                    <span className="text-xs font-semibold text-slate-500">stalled</span>
                                </div>
                                <span className="text-slate-300 text-sm">/</span>
                                <div className="flex items-baseline gap-1">
                                    <span className="text-2xl font-extrabold text-amber-700 font-mono tabular-nums leading-tight">
                                        {openCapaCount}
                                    </span>
                                    <span className="text-xs font-semibold text-slate-500">CAPA</span>
                                </div>
                            </div>
                            <div className="text-xs text-slate-500 mt-0.5 font-mono tabular-nums">
                                {kpis.stalled_over_24h ?? 0} &gt;24h critical &middot; {kpis.variances?.overdue ?? 0} overdue
                            </div>
                        </div>
                        <div className="pt-2 border-t border-slate-100">
                            <button
                                type="button"
                                onClick={() => onNavigateTab('variances')}
                                className="text-[11px] font-bold text-teal-700 hover:text-teal-900 focus:outline-none focus-visible:underline"
                            >
                                Open CAPA log &rarr;
                            </button>
                        </div>
                    </div>
                </div>
            </section>

            {/* BAND 2: END-TO-END DISCHARGE STAGE PIPELINE (Flat 3-Column Strip, Zero Nested Cards) */}
            <section className="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
                <div className="px-5 py-3.5 border-b border-slate-200 flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <h2 className="text-sm font-extrabold text-slate-900 tracking-tight">
                            End-to-End Discharge Stage Timing
                        </h2>
                        <p className="text-xs text-slate-500">
                            Pinpoints whether delay comes from ward initiation, cost center sign-offs, or Billing F07 handoff
                        </p>
                    </div>
                    <span className="text-[11px] font-mono tabular-nums text-slate-500">
                        Active routing right now: <strong className="text-slate-800">{kpis.active_routing_count ?? 0}</strong>
                    </span>
                </div>

                <div className="grid grid-cols-1 md:grid-cols-3 divide-y md:divide-y-0 md:divide-x divide-slate-200">
                    {stageTiming.map((st, idx) => {
                        const sharePct = totalStageMedianSeconds > 0 && st.median_seconds
                            ? Math.max(8, Math.round((st.median_seconds / totalStageMedianSeconds) * 100))
                            : 0;
                        const barTone = idx === 0
                            ? 'bg-sky-600'
                            : idx === 1
                                ? 'bg-teal-600'
                                : 'bg-amber-500';

                        return (
                            <div key={st.stage} className="p-4 sm:p-5 flex flex-col justify-between gap-3">
                                <div>
                                    <div className="flex items-center justify-between gap-2 mb-1">
                                        <span className="text-[11px] font-bold uppercase tracking-wider text-teal-700">
                                            Stage {idx + 1} of 3
                                        </span>
                                        <span className="text-[11px] font-mono text-slate-500 tabular-nums">
                                            n={st.count}
                                        </span>
                                    </div>
                                    <h3 className="text-sm font-bold text-slate-900">{st.stage}</h3>
                                    <p className="text-xs text-slate-500 mt-0.5">{st.subtitle}</p>
                                </div>

                                <div className="space-y-2.5">
                                    <div className="w-full h-1.5 bg-slate-100 rounded-full overflow-hidden">
                                        <div
                                            className={`h-full rounded-full ${barTone} transition-all`}
                                            style={{ width: `${sharePct}%` }}
                                        />
                                    </div>

                                    <div className="grid grid-cols-3 gap-2 pt-1">
                                        <div>
                                            <div className="text-[11px] font-bold uppercase tracking-wider text-slate-500">Median</div>
                                            <div className="text-base font-extrabold text-slate-900 font-mono tabular-nums">{st.median_formatted}</div>
                                        </div>
                                        <div>
                                            <div className="text-[11px] font-bold uppercase tracking-wider text-slate-500">P90</div>
                                            <div className="text-base font-extrabold text-amber-700 font-mono tabular-nums">{st.p90_formatted}</div>
                                        </div>
                                        <div>
                                            <div className="text-[11px] font-bold uppercase tracking-wider text-slate-500">Avg</div>
                                            <div className="text-base font-extrabold text-slate-700 font-mono tabular-nums">{st.avg_formatted}</div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        );
                    })}
                </div>
            </section>

            {/* BAND 3: TREND CHART (7/12) + SEGMENT BREAKDOWN TABLE (5/12) */}
            <div className="grid grid-cols-1 xl:grid-cols-12 gap-5 items-stretch">
                {/* Daily Volume & SLA Trend */}
                <section className="xl:col-span-7 bg-white rounded-xl border border-slate-200 shadow-sm p-5 flex flex-col justify-between">
                    <div className="flex flex-wrap items-start justify-between gap-3 mb-4">
                        <div>
                            <h2 className="text-sm font-extrabold text-slate-900 tracking-tight">
                                Daily Volume &amp; Routing SLA Trend
                            </h2>
                            <p className="text-xs text-slate-500 mt-0.5">
                                {hoveredDay
                                    ? `${hoveredDay.label}: ${hoveredDay.routed} routed, ${hoveredDay.completed} completed, median ${hoveredDay.median_routing_minutes ?? '—'}m, SLA ${hoveredDay.routing_sla_pct ?? '—'}%`
                                    : `Bar height = daily routed volume; color = % cleared within ${filters.sla_target}m`}
                            </p>
                        </div>

                        <div className="flex items-center gap-3 text-[11px] font-mono tabular-nums text-slate-600 shrink-0">
                            <span>Peak: <strong className="text-slate-900">{maxRoutedDay}</strong>/day</span>
                        </div>
                    </div>

                    {dailyTrend.length === 0 ? (
                        <div className="flex-1 flex items-center justify-center py-12 text-xs text-slate-500 italic">
                            No daily routing data recorded in this window.
                        </div>
                    ) : (
                        <div className="flex-1 flex flex-col justify-end">
                            <div className="flex gap-2.5 items-stretch">
                                {/* Y-Axis Scale */}
                                <div className="flex flex-col justify-between text-[11px] font-mono tabular-nums text-slate-500 py-1 select-none w-7 text-right shrink-0">
                                    <span>{maxRoutedDay}</span>
                                    <span>{Math.round(maxRoutedDay / 2)}</span>
                                    <span>0</span>
                                </div>

                                {/* Chart Plot Area */}
                                <div className="flex-1 relative border-b border-l border-slate-200 px-1.5 h-48 flex items-end gap-1">
                                    {/* Midline guide */}
                                    <div
                                        className="absolute inset-x-0 top-1/2 border-t border-dashed border-slate-200 pointer-events-none"
                                        aria-hidden="true"
                                    />

                                    {dailyTrend.map((day) => {
                                        const barPct = day.routed > 0
                                            ? Math.max(8, Math.round((day.routed / maxRoutedDay) * 100))
                                            : 2;
                                        const slaPct = day.routing_sla_pct;
                                        const barColor = day.routed === 0
                                            ? 'bg-slate-200'
                                            : slaPct === null
                                                ? 'bg-slate-400'
                                                : slaPct >= 85
                                                    ? 'bg-teal-600 hover:bg-teal-700'
                                                    : slaPct >= 70
                                                        ? 'bg-amber-500 hover:bg-amber-600'
                                                        : 'bg-rose-500 hover:bg-rose-600';

                                        return (
                                            <button
                                                key={day.date}
                                                type="button"
                                                onMouseEnter={() => setHoveredDay(day)}
                                                onFocus={() => setHoveredDay(day)}
                                                onMouseLeave={() => setHoveredDay(null)}
                                                onBlur={() => setHoveredDay(null)}
                                                aria-label={`${day.label}: ${day.routed} routed, SLA ${slaPct ?? 'N/A'}%`}
                                                className="relative z-10 flex-1 h-full flex items-end justify-center focus:outline-none group"
                                            >
                                                <div
                                                    className={`w-full max-w-[26px] rounded-t transition-colors ${barColor}`}
                                                    style={{ height: `${barPct}%` }}
                                                />
                                            </button>
                                        );
                                    })}
                                </div>
                            </div>

                            <div className="flex justify-between text-[11px] font-mono text-slate-500 mt-2 pl-9">
                                <span>{dailyTrend[0]?.label}</span>
                                <span>{dailyTrend[Math.floor(dailyTrend.length / 2)]?.label}</span>
                                <span>{dailyTrend[dailyTrend.length - 1]?.label}</span>
                            </div>

                            <div className="mt-4 pt-3 border-t border-slate-100 flex flex-wrap gap-x-5 gap-y-1.5 text-[11px] text-slate-600">
                                <span className="inline-flex items-center gap-1.5"><span className="w-2.5 h-2.5 rounded-sm bg-teal-600" /> &ge;85% SLA</span>
                                <span className="inline-flex items-center gap-1.5"><span className="w-2.5 h-2.5 rounded-sm bg-amber-500" /> 70–84% SLA</span>
                                <span className="inline-flex items-center gap-1.5"><span className="w-2.5 h-2.5 rounded-sm bg-rose-500" /> &lt;70% SLA</span>
                                <span className="inline-flex items-center gap-1.5"><span className="w-2.5 h-2.5 rounded-sm bg-slate-300" /> Pending / None</span>
                            </div>
                        </div>
                    )}
                </section>

                {/* Shift, Day Type, and Stream Breakdown (Clean Tabular Alignment) */}
                <section className="xl:col-span-5 bg-white rounded-xl border border-slate-200 shadow-sm p-5 flex flex-col justify-between">
                    <div>
                        <div className="flex items-center justify-between gap-2 mb-3">
                            <div>
                                <h2 className="text-sm font-extrabold text-slate-900 tracking-tight">
                                    Shift &amp; Stream Breakdown
                                </h2>
                                <p className="text-xs text-slate-500 mt-0.5">
                                    Routing turnaround across operational windows
                                </p>
                            </div>
                        </div>

                        <div className="divide-y divide-slate-200">
                            {[
                                { title: 'By Shift (Asia/Manila)', rows: breakdowns.by_shift || [] },
                                { title: 'By Day Type', rows: breakdowns.by_day_type || [] },
                                { title: 'By Patient Stream', rows: breakdowns.by_stream || [] },
                            ].map((group, gIdx) => (
                                <div key={group.title} className={gIdx === 0 ? 'pb-3' : 'py-3'}>
                                    <div className="flex items-center justify-between text-[11px] font-bold uppercase tracking-wider text-slate-500 mb-1.5">
                                        <span>{group.title}</span>
                                        <span className="font-mono">Count &middot; Med &middot; P90</span>
                                    </div>
                                    <div className="divide-y divide-slate-100">
                                        {group.rows.map((r) => (
                                            <div key={r.key} className="py-1.5 flex items-center justify-between gap-3 text-xs">
                                                <span className="font-semibold text-slate-700 truncate">{r.label}</span>
                                                <div className="font-mono tabular-nums shrink-0 flex items-center gap-2 text-right">
                                                    <span className="text-slate-500 w-9">{r.count}</span>
                                                    <span className="font-bold text-slate-900 w-12">{r.median_routing_formatted}</span>
                                                    <span className="text-amber-700 w-12">{r.p90_routing_formatted}</span>
                                                </div>
                                            </div>
                                        ))}
                                    </div>
                                </div>
                            ))}
                        </div>
                    </div>
                </section>
            </div>

            {/* BAND 4: DELAY ROOT-CAUSE ANALYSIS (5/12) + STALLED ACTIVE CLEARANCES (7/12) */}
            <div className="grid grid-cols-1 xl:grid-cols-12 gap-5 items-start">
                {/* Delay Root-Cause Breakdown */}
                <section className="xl:col-span-5 bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
                    <div className="px-5 py-3.5 border-b border-slate-200">
                        <h2 className="text-sm font-extrabold text-slate-900 tracking-tight">
                            Delay Root-Cause Analysis
                        </h2>
                        <p className="text-xs text-slate-500 mt-0.5">
                            Classified from {rootCause.total_remarks} active pending &amp; cleared remarks
                        </p>
                    </div>

                    {rootCause.categories.length === 0 ? (
                        <div className="p-6 text-xs text-slate-500 italic text-center">
                            No pending or clearance remarks recorded in this period.
                        </div>
                    ) : (
                        <div className="divide-y divide-slate-100">
                            {rootCause.categories.map((cat) => (
                                <div key={cat.category} className="px-5 py-3.5 space-y-2">
                                    <div className="flex items-center justify-between text-xs font-bold">
                                        <span className="text-slate-900">{cat.category}</span>
                                        <span className="font-mono tabular-nums text-slate-700">
                                            {cat.count} <span className="text-slate-500 font-medium">({cat.percentage}%)</span>
                                        </span>
                                    </div>
                                    <div className="w-full h-1.5 bg-slate-100 rounded-full overflow-hidden">
                                        <div
                                            className="h-full bg-amber-500 rounded-full"
                                            style={{ width: `${Math.max(4, cat.percentage)}%` }}
                                        />
                                    </div>
                                    <div className="flex flex-wrap items-center gap-1.5">
                                        {cat.top_departments.map((d) => (
                                            <span key={d} className="text-[11px] font-semibold px-2 py-0.5 rounded-full bg-slate-100 text-slate-700">
                                                {d}
                                            </span>
                                        ))}
                                        {cat.samples?.[0] && (
                                            <span className="text-[11px] text-slate-500 italic truncate max-w-full">
                                                &ldquo;{cat.samples[0]}&rdquo;
                                            </span>
                                        )}
                                    </div>
                                </div>
                            ))}
                        </div>
                    )}
                </section>

                {/* Stalled Active Clearances */}
                <section className="xl:col-span-7 bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
                    <div className="px-5 py-3.5 border-b border-slate-200 flex items-center justify-between gap-2">
                        <div>
                            <h2 className="text-sm font-extrabold text-slate-900 tracking-tight">
                                Stalled Active Clearances (&ge;60m)
                            </h2>
                            <p className="text-xs text-slate-500 mt-0.5">
                                Longest-waiting active patients needing follow-up or CAPA review
                            </p>
                        </div>
                        <span className="text-[11px] font-mono font-bold text-slate-600 tabular-nums">
                            {stalledCases.length} shown
                        </span>
                    </div>

                    {stalledCases.length === 0 ? (
                        <div className="p-6">
                            <div className="text-xs text-emerald-800 bg-emerald-50 border border-emerald-200 rounded-lg p-4 text-center font-semibold">
                                No active clearances stalled for 60+ minutes.
                            </div>
                        </div>
                    ) : (
                        <div className="overflow-x-auto max-h-[420px]">
                            <table className="min-w-full divide-y divide-slate-200 text-xs">
                                <thead className="bg-slate-50 text-[11px] font-bold uppercase tracking-wider text-slate-500 sticky top-0">
                                    <tr>
                                        <th className="px-4 py-2.5 text-left">Patient &amp; Ward</th>
                                        <th className="px-3 py-2.5 text-left">Waiting On</th>
                                        <th className="px-3 py-2.5 text-right">Elapsed</th>
                                        <th className="px-4 py-2.5 text-right">Action</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-100 bg-white">
                                    {stalledCases.map((sc) => (
                                        <tr key={sc.enccode} className="hover:bg-slate-50/70 align-top">
                                            <td className="px-4 py-3">
                                                <div className="font-bold text-slate-900">{sc.patient_name}</div>
                                                <div className="text-[11px] text-slate-500 font-mono">
                                                    #{sc.hospital_number} &middot; <span className="font-sans">{sc.room_ward}</span>
                                                </div>
                                            </td>
                                            <td className="px-3 py-3 max-w-xs">
                                                <div className="font-semibold text-slate-800">
                                                    {sc.pending_departments.join(', ') || 'Pending recalculation'}
                                                </div>
                                                {sc.pending_remarks.length > 0 && (
                                                    <div className="text-[11px] text-amber-800 mt-0.5">
                                                        {sc.pending_remarks.map((r) => `${r.department}: ${r.remarks}`).join(' | ')}
                                                    </div>
                                                )}
                                            </td>
                                            <td className="px-3 py-3 text-right whitespace-nowrap">
                                                <span className={`inline-flex px-2 py-0.5 rounded-full border text-[11px] font-mono font-bold tabular-nums ${
                                                    sc.is_critical_stall
                                                        ? 'bg-rose-50 text-rose-800 border-rose-200'
                                                        : 'bg-amber-50 text-amber-800 border-amber-200'
                                                }`}>
                                                    {sc.elapsed_formatted}
                                                </span>
                                            </td>
                                            <td className="px-4 py-3 text-right whitespace-nowrap">
                                                <button
                                                    type="button"
                                                    onClick={() => onFlagVariance({
                                                        enccode: sc.enccode,
                                                        hospital_number: sc.hospital_number,
                                                        patient_name: sc.patient_name,
                                                        room_ward: sc.room_ward,
                                                        department: sc.pending_departments[0] || sc.room_ward,
                                                        category: 'SLA Breach',
                                                        severity: sc.is_critical_stall ? 'Critical' : 'High',
                                                        summary: `Stalled clearance (${sc.elapsed_formatted}) waiting on ${sc.pending_departments.join(', ')}`,
                                                    })}
                                                    className="px-2.5 py-1 rounded-lg bg-white border border-slate-300 text-[11px] font-bold text-slate-700 hover:bg-teal-50 hover:text-teal-800 hover:border-teal-300 transition-colors"
                                                >
                                                    Flag CAPA
                                                </button>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </section>
            </div>
        </div>
    );
}
