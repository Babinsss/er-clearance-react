import { useMemo, useState, useRef, useEffect } from 'react';

function DeltaBadge({ current, previous, suffix = '%', higherIsBetter = true }) {
    if (current === null || current === undefined || previous === null || previous === undefined) {
        return <span className="text-[11px] text-slate-600 font-medium">No prior period baseline</span>;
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
        return <span className="text-xs text-slate-600 font-mono">-</span>;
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
    filters,
    loading = false,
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
    const [selectedDay, setSelectedDay] = useState(null);
    const [activeBarIndex, setActiveBarIndex] = useState(0);
    const barRefs = useRef([]);

    useEffect(() => {
        if (dailyTrend.length > 0) {
            setActiveBarIndex((prev) => (prev < dailyTrend.length ? prev : dailyTrend.length - 1));
        } else {
            setActiveBarIndex(0);
        }
        setSelectedDay(null);
        setHoveredDay(null);
    }, [dailyTrend]);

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
    const activeDay = hoveredDay || selectedDay;

    const handleBarKeyDown = (e, idx) => {
        if (dailyTrend.length === 0) return;
        let nextIndex = null;
        if (e.key === 'ArrowRight') nextIndex = Math.min(dailyTrend.length - 1, idx + 1);
        else if (e.key === 'ArrowLeft') nextIndex = Math.max(0, idx - 1);
        else if (e.key === 'Home') nextIndex = 0;
        else if (e.key === 'End') nextIndex = dailyTrend.length - 1;

        if (nextIndex !== null) {
            e.preventDefault();
            setActiveBarIndex(nextIndex);
            setHoveredDay(dailyTrend[nextIndex]);
            barRefs.current[nextIndex]?.focus();
        }
    };

    const buildFlagPayload = (sc) => ({
        enccode: sc.enccode,
        hospital_number: sc.hospital_number,
        patient_name: sc.patient_name,
        room_ward: sc.room_ward,
        department: sc.pending_departments[0] || sc.room_ward,
        category: 'SLA Breach',
        severity: sc.is_critical_stall ? 'Critical' : 'High',
        summary: `Stalled clearance (${sc.elapsed_formatted}) waiting on ${sc.pending_departments.join(', ')}`,
    });

    return (
        <div className={`space-y-6 transition-opacity duration-150 ${loading ? 'opacity-65' : 'opacity-100'}`}>
            {/* BAND 1: UNIFIED 4-COLUMN EXECUTIVE KPI STRIP */}
            <section
                aria-label="Executive SLA and queue indicators"
                className="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden"
            >
                <div className="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 divide-y sm:divide-y-0 sm:divide-x divide-slate-200">
                    {/* KPI 1: Station SLA */}
                    <div className="p-4 sm:p-5 flex flex-col justify-between gap-2">
                        <div className="flex items-center justify-between gap-2">
                            <span className="text-[11px] font-bold uppercase tracking-wider text-slate-600">
                                Station SLA (&le;{filters.sla_target}m)
                            </span>
                            <SlaPill pct={kpis.cost_center_sla_rate} />
                        </div>
                        <div>
                            <div className="text-2xl font-extrabold text-slate-900 font-mono tabular-nums leading-tight">
                                {kpis.cost_center_sla_rate !== null && kpis.cost_center_sla_rate !== undefined
                                    ? `${kpis.cost_center_sla_rate}%`
                                    : '-'}
                            </div>
                            <div className="text-xs text-slate-600 mt-0.5 font-mono tabular-nums">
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
                            <span className="text-[11px] font-bold uppercase tracking-wider text-slate-600">
                                End-to-End (&le;{filters.e2e_sla}m)
                            </span>
                            <SlaPill pct={kpis.end_to_end_sla_rate} />
                        </div>
                        <div>
                            <div className="flex items-baseline gap-1.5">
                                <span className="text-2xl font-extrabold text-slate-900 font-mono tabular-nums leading-tight">
                                    {e2eTat.median_formatted || '-'}
                                </span>
                                <span className="text-xs font-semibold text-slate-600">median</span>
                            </div>
                            <div className="text-xs text-slate-600 mt-0.5 font-mono tabular-nums">
                                P90 {e2eTat.p90_formatted || '-'} &middot; {kpis.end_to_end_sla_measured ?? 0} archived
                            </div>
                        </div>
                        <div className="pt-2 border-t border-slate-100">
                            <DeltaBadge current={kpis.end_to_end_sla_rate} previous={kpis.prev_e2e_sla_rate} />
                        </div>
                    </div>

                    {/* KPI 3: Routing Volume & Integrity */}
                    <div className="p-4 sm:p-5 flex flex-col justify-between gap-2">
                        <div className="flex items-center justify-between gap-2">
                            <span className="text-[11px] font-bold uppercase tracking-wider text-slate-600">
                                Volume &amp; Integrity
                            </span>
                            <span className="text-[11px] font-bold px-2 py-0.5 rounded-full bg-slate-100 text-slate-700 border border-slate-200 font-mono tabular-nums">
                                {kpis.total_routed ?? 0} routed
                            </span>
                        </div>
                        <div>
                            <div className="flex items-baseline gap-1.5">
                                <span className="text-2xl font-extrabold text-slate-900 font-mono tabular-nums leading-tight">
                                    {routingTat.median_formatted || '-'}
                                </span>
                                <span className="text-xs font-semibold text-slate-600">routing med</span>
                            </div>
                            <div className="text-xs text-slate-600 mt-0.5 flex flex-wrap items-center gap-x-2 gap-y-0.5 font-mono tabular-nums">
                                <span>Comp {kpis.completion_rate ?? '-'}%</span>
                                <span className="text-slate-300">/</span>
                                <span className="text-amber-800 font-semibold">Reroute {kpis.rerouted_count ?? 0}</span>
                                <span className="text-slate-300">/</span>
                                <span className="text-rose-700 font-semibold">Cancel {kpis.cancelled_count ?? 0}</span>
                            </div>
                        </div>
                        <div className="pt-2 border-t border-slate-100">
                            <button
                                type="button"
                                onClick={() => onNavigateTab('audit')}
                                className="text-[11px] font-bold text-teal-700 hover:text-teal-900 rounded focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600"
                            >
                                Inspect audit trail &rarr;
                            </button>
                        </div>
                    </div>

                    {/* KPI 4: Stalled & Open CAPA */}
                    <div className="p-4 sm:p-5 flex flex-col justify-between gap-2">
                        <div className="flex items-center justify-between gap-2">
                            <span className="text-[11px] font-bold uppercase tracking-wider text-slate-600">
                                Stalled &amp; CAPA
                            </span>
                            {(kpis.stalled_over_2h > 0 || (kpis.variances?.overdue ?? 0) > 0) ? (
                                <span className="text-[11px] font-bold px-2 py-0.5 rounded-full bg-rose-50 text-rose-800 border border-rose-200">
                                    Attention
                                </span>
                            ) : (
                                <span className="text-[11px] font-bold px-2 py-0.5 rounded-full bg-emerald-50 text-emerald-800 border border-emerald-200">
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
                                    <span className="text-xs font-semibold text-slate-600">stalled</span>
                                </div>
                                <span className="text-slate-300 text-sm">/</span>
                                <div className="flex items-baseline gap-1">
                                    <span className="text-2xl font-extrabold text-amber-700 font-mono tabular-nums leading-tight">
                                        {openCapaCount}
                                    </span>
                                    <span className="text-xs font-semibold text-slate-600">CAPA</span>
                                </div>
                            </div>
                            <div className="text-xs text-slate-600 mt-0.5 font-mono tabular-nums">
                                {kpis.stalled_over_24h ?? 0} &gt;24h critical &middot; {kpis.variances?.overdue ?? 0} overdue
                            </div>
                        </div>
                        <div className="pt-2 border-t border-slate-100">
                            <button
                                type="button"
                                onClick={() => onNavigateTab('variances')}
                                className="text-[11px] font-bold text-teal-700 hover:text-teal-900 rounded focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600"
                            >
                                Open CAPA log &rarr;
                            </button>
                        </div>
                    </div>
                </div>
            </section>

            {/* BAND 2: STALLED ACTIVE CLEARANCES (>=60m) - PROMOTED FOR FIRST-MINUTE TRIAGE */}
            <section className="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
                <div className="px-5 py-3.5 border-b border-slate-200 flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <h2 id="qmo-stalled-heading" className="text-base font-bold text-slate-900 tracking-tight">
                            Stalled Active Clearances (&ge;60m)
                        </h2>
                        <p className="text-xs text-slate-600 mt-0.5">
                            Longest-waiting active patients needing immediate unit follow-up or CAPA review
                        </p>
                    </div>
                    <div className="flex items-center gap-3 shrink-0">
                        <span className="text-[11px] font-mono font-bold text-slate-600 tabular-nums">
                            {stalledCases.length} shown
                        </span>
                        <button
                            type="button"
                            onClick={() => onNavigateTab('routing')}
                            className="text-[11px] font-bold text-teal-700 hover:text-teal-900 rounded focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600"
                        >
                            Open Live Queue &rarr;
                        </button>
                    </div>
                </div>

                {stalledCases.length === 0 ? (
                    <div className="px-5 py-3.5 bg-emerald-50/70 text-xs text-emerald-900 font-semibold">
                        No active clearances stalled for 60+ minutes.
                    </div>
                ) : (
                    <>
                        {/* Desktop / Tablet Table */}
                        <div className="hidden md:block overflow-x-auto max-h-[340px]">
                            <table aria-labelledby="qmo-stalled-heading" className="min-w-full divide-y divide-slate-200 text-xs">
                                <thead className="bg-slate-50 text-[11px] font-bold uppercase tracking-wider text-slate-600 sticky top-0 z-10">
                                    <tr>
                                        <th scope="col" className="px-4 py-2.5 text-left">Patient &amp; Ward</th>
                                        <th scope="col" className="px-3 py-2.5 text-left">Waiting On</th>
                                        <th scope="col" className="px-3 py-2.5 text-right">Elapsed</th>
                                        <th scope="col" className="px-4 py-2.5 text-right">Action</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-100 bg-white">
                                    {stalledCases.map((sc) => (
                                        <tr key={sc.enccode} className="hover:bg-slate-50/70 align-top">
                                            <td className="px-4 py-3">
                                                <div className="font-bold text-slate-900">{sc.patient_name}</div>
                                                <div className="text-[11px] text-slate-600 font-mono tabular-nums">
                                                    #{sc.hospital_number} &middot; <span className="font-sans">{sc.room_ward}</span>
                                                </div>
                                            </td>
                                            <td className="px-3 py-3 max-w-md">
                                                <div className="font-semibold text-slate-800">
                                                    {sc.pending_departments.join(', ') || 'Pending recalculation'}
                                                </div>
                                                {sc.pending_remarks.length > 0 && (
                                                    <div className="text-[11px] text-amber-900 mt-0.5 leading-relaxed">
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
                                                    aria-label={`Flag CAPA for ${sc.patient_name}`}
                                                    onClick={() => onFlagVariance(buildFlagPayload(sc))}
                                                    className="px-3 py-1.5 min-h-[32px] rounded-lg bg-white border border-slate-300 text-[11px] font-bold text-slate-700 hover:bg-teal-50 hover:text-teal-800 hover:border-teal-300 transition-colors duration-150 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600"
                                                >
                                                    Flag CAPA
                                                </button>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>

                        {/* Mobile Stacked Cards */}
                        <ul className="md:hidden divide-y divide-slate-100 max-h-[360px] overflow-y-auto">
                            {stalledCases.map((sc) => (
                                <li key={sc.enccode} className="p-4 space-y-2">
                                    <div className="flex items-start justify-between gap-2">
                                        <div className="min-w-0">
                                            <div className="text-sm font-bold text-slate-900">{sc.patient_name}</div>
                                            <div className="text-xs text-slate-600 font-mono tabular-nums">
                                                #{sc.hospital_number} &middot; <span className="font-sans">{sc.room_ward}</span>
                                            </div>
                                        </div>
                                        <span className={`shrink-0 inline-flex px-2 py-0.5 rounded-full border text-[11px] font-mono font-bold tabular-nums ${
                                            sc.is_critical_stall
                                                ? 'bg-rose-50 text-rose-800 border-rose-200'
                                                : 'bg-amber-50 text-amber-800 border-amber-200'
                                        }`}>
                                            {sc.elapsed_formatted}
                                        </span>
                                    </div>
                                    <div className="text-xs font-semibold text-slate-800">
                                        Waiting on: {sc.pending_departments.join(', ') || 'Pending recalculation'}
                                    </div>
                                    {sc.pending_remarks.length > 0 && (
                                        <div className="text-xs text-amber-900 leading-relaxed">
                                            {sc.pending_remarks.map((r) => `${r.department}: ${r.remarks}`).join(' | ')}
                                        </div>
                                    )}
                                    <button
                                        type="button"
                                        aria-label={`Flag CAPA for ${sc.patient_name}`}
                                        onClick={() => onFlagVariance(buildFlagPayload(sc))}
                                        className="w-full py-2 px-3 min-h-[36px] rounded-lg bg-white border border-slate-300 text-xs font-bold text-slate-700 hover:bg-teal-50 hover:text-teal-800 hover:border-teal-300 transition-colors duration-150 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600"
                                    >
                                        Flag CAPA
                                    </button>
                                </li>
                            ))}
                        </ul>
                    </>
                )}
            </section>

            {/* BAND 3: END-TO-END DISCHARGE STAGE PIPELINE */}
            <section className="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
                <div className="px-5 py-3.5 border-b border-slate-200 flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <h2 className="text-base font-bold text-slate-900 tracking-tight">
                            End-to-End Discharge Stage Timing
                        </h2>
                        <p className="text-xs text-slate-600 mt-0.5">
                            Pinpoints whether delay comes from ward initiation, cost center sign-offs, or Billing F07 handoff
                        </p>
                    </div>
                    <span className="text-[11px] font-mono tabular-nums text-slate-600">
                        Active routing right now: <strong className="text-slate-900">{kpis.active_routing_count ?? 0}</strong>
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
                                    <div className="flex items-baseline justify-between gap-2">
                                        <h3 className="text-sm font-bold text-slate-900">{st.stage}</h3>
                                        <span className="text-[11px] font-mono text-slate-600 tabular-nums shrink-0">
                                            Stage {idx + 1}/3 &middot; n={st.count}
                                        </span>
                                    </div>
                                    <p className="text-xs text-slate-600 mt-0.5">{st.subtitle}</p>
                                </div>

                                <div className="space-y-2.5">
                                    <div className="w-full h-1.5 bg-slate-100 rounded-full overflow-hidden">
                                        <div
                                            className={`h-full rounded-full ${barTone} transition-[width,background-color] duration-300 ease-[cubic-bezier(0.16,1,0.3,1)] motion-reduce:transition-none`}
                                            style={{ width: `${sharePct}%` }}
                                        />
                                    </div>

                                    <div className="flex items-end justify-between gap-3 pt-1">
                                        <div className="flex items-baseline gap-4">
                                            <div>
                                                <div className="text-[11px] font-bold uppercase tracking-wider text-slate-600">Median</div>
                                                <div className="text-lg font-extrabold text-slate-900 font-mono tabular-nums">{st.median_formatted}</div>
                                            </div>
                                            <div>
                                                <div className="text-[11px] font-bold uppercase tracking-wider text-slate-600">P90</div>
                                                <div className="text-lg font-extrabold text-amber-700 font-mono tabular-nums">{st.p90_formatted}</div>
                                            </div>
                                        </div>
                                        <div className="text-right">
                                            <div className="text-[11px] font-bold uppercase tracking-wider text-slate-500">Avg</div>
                                            <div className="text-sm font-semibold text-slate-600 font-mono tabular-nums">{st.avg_formatted}</div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        );
                    })}
                </div>
            </section>

            {/* BAND 4A: TREND CHART (7/12) + SEGMENT BREAKDOWN TABLE (5/12) */}
            <div className="grid grid-cols-1 xl:grid-cols-12 gap-6 items-stretch">
                {/* Daily Volume & SLA Trend */}
                <section className="xl:col-span-7 bg-white rounded-xl border border-slate-200 shadow-sm p-5 flex flex-col justify-between">
                    <div className="space-y-1.5 mb-4">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <h2 className="text-base font-bold text-slate-900 tracking-tight">
                                Daily Volume &amp; Routing SLA Trend
                            </h2>
                            <div className="flex items-center gap-3 text-[11px] font-mono tabular-nums text-slate-600 shrink-0">
                                <span>Peak: <strong className="text-slate-900">{maxRoutedDay}</strong>/day</span>
                            </div>
                        </div>

                        {/* Fixed-height readout slot prevents header layout shift on hover/focus */}
                        <div className="min-h-[22px] flex items-center justify-between gap-2">
                            <p role="status" aria-live="polite" className="text-xs text-slate-600 truncate">
                                {activeDay
                                    ? `${activeDay.label}: ${activeDay.routed} routed, ${activeDay.completed} completed, median ${activeDay.median_routing_minutes ?? '-'}m, SLA ${activeDay.routing_sla_pct ?? '-'}%`
                                    : `Bar height = daily routed volume; color = % cleared within ${filters.sla_target}m (arrow keys or tap bar to inspect)`}
                            </p>
                            {selectedDay && (
                                <button
                                    type="button"
                                    onClick={() => setSelectedDay(null)}
                                    className="shrink-0 text-[11px] font-bold text-teal-700 hover:text-teal-900 underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600 rounded"
                                >
                                    Clear pin
                                </button>
                            )}
                        </div>
                    </div>

                    {dailyTrend.length === 0 ? (
                        <div className="flex-1 flex items-center justify-center py-12 text-sm text-slate-600 italic">
                            No daily routing data recorded in this window.
                        </div>
                    ) : (
                        <div className="flex-1 flex flex-col justify-end">
                            <div className="flex gap-2.5 items-stretch">
                                {/* Y-Axis Scale */}
                                <div className="flex flex-col justify-between text-[11px] font-mono tabular-nums text-slate-600 py-1 select-none w-7 text-right shrink-0">
                                    <span>{maxRoutedDay}</span>
                                    <span>{Math.round(maxRoutedDay / 2)}</span>
                                    <span>0</span>
                                </div>

                                {/* Chart Plot Area (roving tabindex for arrow-key navigation) */}
                                <div
                                    role="group"
                                    aria-label="Daily routed volume and SLA trend bars"
                                    className="flex-1 relative border-b border-l border-slate-200 px-1.5 h-48 flex items-end gap-[2px]"
                                >
                                    <div
                                        className="absolute inset-x-0 top-1/2 border-t border-dashed border-slate-200 pointer-events-none"
                                        aria-hidden="true"
                                    />

                                    {dailyTrend.map((day, idx) => {
                                        const barPct = day.routed > 0
                                            ? Math.max(8, Math.round((day.routed / maxRoutedDay) * 100))
                                            : 2;
                                        const slaPct = day.routing_sla_pct;
                                        const isPinned = selectedDay?.date === day.date;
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
                                                ref={(el) => { barRefs.current[idx] = el; }}
                                                type="button"
                                                tabIndex={idx === activeBarIndex ? 0 : -1}
                                                aria-pressed={isPinned}
                                                onMouseEnter={() => setHoveredDay(day)}
                                                onMouseLeave={() => setHoveredDay(null)}
                                                onFocus={() => {
                                                    setActiveBarIndex(idx);
                                                    setHoveredDay(day);
                                                }}
                                                onBlur={() => setHoveredDay(null)}
                                                onClick={() => setSelectedDay((prev) => (prev?.date === day.date ? null : day))}
                                                onKeyDown={(e) => handleBarKeyDown(e, idx)}
                                                aria-label={`${day.label}: ${day.routed} routed, SLA ${slaPct ?? 'N/A'}%`}
                                                className="relative z-10 flex-1 h-full flex items-end justify-center rounded-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600 focus-visible:ring-offset-1 group"
                                            >
                                                <div
                                                    className={`w-full max-w-[26px] rounded-t transition-[height,background-color] duration-300 ease-[cubic-bezier(0.16,1,0.3,1)] motion-reduce:transition-none ${barColor} ${
                                                        isPinned ? 'ring-2 ring-slate-900 ring-offset-1' : ''
                                                    }`}
                                                    style={{ height: `${barPct}%` }}
                                                />
                                            </button>
                                        );
                                    })}
                                </div>
                            </div>

                            <div className="flex justify-between text-[11px] font-mono tabular-nums text-slate-600 mt-2 pl-9">
                                <span>{dailyTrend[0]?.label}</span>
                                <span>{dailyTrend[Math.floor(dailyTrend.length / 2)]?.label}</span>
                                <span>{dailyTrend[dailyTrend.length - 1]?.label}</span>
                            </div>

                            <div className="mt-4 pt-3 border-t border-slate-100 flex flex-wrap gap-x-5 gap-y-1.5 text-[11px] text-slate-600">
                                <span className="inline-flex items-center gap-1.5"><span className="w-2.5 h-2.5 rounded-sm bg-teal-600" /> &ge;85% SLA</span>
                                <span className="inline-flex items-center gap-1.5"><span className="w-2.5 h-2.5 rounded-sm bg-amber-500" /> 70-84% SLA</span>
                                <span className="inline-flex items-center gap-1.5"><span className="w-2.5 h-2.5 rounded-sm bg-rose-500" /> &lt;70% SLA</span>
                                <span className="inline-flex items-center gap-1.5"><span className="w-2.5 h-2.5 rounded-sm bg-slate-300" /> Pending / None</span>
                            </div>
                        </div>
                    )}
                </section>

                {/* Shift, Day Type, and Stream Breakdown */}
                <section className="xl:col-span-5 bg-white rounded-xl border border-slate-200 shadow-sm p-5 flex flex-col justify-between">
                    <div>
                        <div className="mb-3">
                            <h2 className="text-base font-bold text-slate-900 tracking-tight">
                                Shift &amp; Stream Breakdown
                            </h2>
                            <p className="text-xs text-slate-600 mt-0.5">
                                Routing turnaround across operational windows
                            </p>
                        </div>

                        <div className="divide-y divide-slate-200">
                            {[
                                { title: 'By Shift (Asia/Manila)', rows: breakdowns.by_shift || [] },
                                { title: 'By Day Type', rows: breakdowns.by_day_type || [] },
                                { title: 'By Patient Stream', rows: breakdowns.by_stream || [] },
                            ].map((group, gIdx) => (
                                <div key={group.title} className={gIdx === 0 ? 'pb-3' : 'py-3'}>
                                    <div className="flex items-center justify-between gap-3 text-[11px] font-bold uppercase tracking-wider text-slate-600 mb-1.5">
                                        <span>{group.title}</span>
                                        <div className="font-mono shrink-0 flex items-center gap-2 text-right">
                                            <span className="w-10">Cnt</span>
                                            <span className="w-14">Med</span>
                                            <span className="w-14">P90</span>
                                        </div>
                                    </div>
                                    <div className="divide-y divide-slate-100">
                                        {group.rows.map((r) => (
                                            <div key={r.key} className="py-1.5 flex items-center justify-between gap-3 text-xs">
                                                <span className="font-semibold text-slate-800 truncate">{r.label}</span>
                                                <div className="font-mono tabular-nums shrink-0 flex items-center gap-2 text-right">
                                                    <span className="text-slate-600 w-10">{r.count}</span>
                                                    <span className="font-bold text-slate-900 w-14">{r.median_routing_formatted}</span>
                                                    <span className="text-amber-700 font-semibold w-14">{r.p90_routing_formatted}</span>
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

            {/* BAND 4B: DELAY ROOT-CAUSE ANALYSIS (Full-Width 2-Column Grid) */}
            <section className="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
                <div className="px-5 py-3.5 border-b border-slate-200 flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <h2 className="text-base font-bold text-slate-900 tracking-tight">
                            Delay Root-Cause Analysis
                        </h2>
                        <p className="text-xs text-slate-600 mt-0.5">
                            Classified from {rootCause.total_remarks} active pending &amp; cleared remarks
                        </p>
                    </div>
                </div>

                {rootCause.categories.length === 0 ? (
                    <div className="p-6 text-sm text-slate-600 italic text-center">
                        No pending or clearance remarks recorded in this period.
                    </div>
                ) : (
                    <div className="grid grid-cols-1 md:grid-cols-2 divide-y divide-slate-100 md:divide-y-0">
                        {rootCause.categories.map((cat) => (
                            <div
                                key={cat.category}
                                className="px-5 py-4 space-y-2 border-b border-slate-100 md:odd:border-r md:odd:border-slate-100"
                            >
                                <div className="flex items-center justify-between text-xs font-bold">
                                    <span className="text-slate-900">{cat.category}</span>
                                    <span className="font-mono tabular-nums text-slate-700">
                                        {cat.count} <span className="text-slate-600 font-medium">({cat.percentage}%)</span>
                                    </span>
                                </div>
                                <div className="w-full h-1.5 bg-slate-100 rounded-full overflow-hidden">
                                    <div
                                        className="h-full bg-amber-500 rounded-full transition-[width] duration-300 ease-[cubic-bezier(0.16,1,0.3,1)] motion-reduce:transition-none"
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
                                        <span className="text-[11px] text-slate-600 italic truncate max-w-full">
                                            &ldquo;{cat.samples[0]}&rdquo;
                                        </span>
                                    )}
                                </div>
                            </div>
                        ))}
                    </div>
                )}
            </section>
        </div>
    );
}
