import { usePage } from '@inertiajs/react';

type Sample = { day: string; values: Record<string, number> };

export function MetricHistory({ metric, label }: { metric: string; label: string }) {
    const { metricHistory: history = [] } = usePage<{ metricHistory?: Sample[] }>().props;
    const samples = history.filter(sample => Number.isFinite(sample.values[metric]));
    if (samples.length < 2) return <span className="text-[10px] text-vl-ink-muted">First observation</span>;

    const max = Math.max(1, ...samples.map(row => row.values[metric]));
    const last = Date.parse(samples[samples.length - 1].day);
    const summary = label + ' on visit days · ' + samples.map(row => row.day + ' ' + row.values[metric]).join(', ');
    const points = samples.map(row => ({
        x: 94 - 7 * ((last - Date.parse(row.day)) / 86400000),
        y: 26 - 22 * row.values[metric] / max,
    }));
    return <svg viewBox="0 0 98 30" className="h-8 w-20 min-w-10 shrink text-sky-500" role="img" aria-label={summary}>
        <title>{summary}</title>
        {points.map(({ x, y }, i) => <g key={samples[i].day}>
            {i > 0 && x - points[i - 1].x === 7 &&
                <line x1={points[i - 1].x} y1={points[i - 1].y} x2={x} y2={y} stroke="currentColor" strokeWidth="1.8" />}
            <circle cx={x} cy={y} r="2" fill="currentColor" />
        </g>)}
    </svg>;
}
