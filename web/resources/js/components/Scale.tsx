import { VERDICT_COLOR, type VerdictCode } from '@/lib/verdicts';

/**
 * The instrument scale of direction A: one tick per test, height is the share of the time limit,
 * colour is the verdict. Tests not run yet are short grey ticks.
 */
export type Tick = { ms: number; verdict: VerdictCode | 'pending' };

export function Scale({ ticks, limitMs, caption }: { ticks: Tick[]; limitMs: number; caption: string }) {
    const w = 640;
    const h = 72;
    const n = Math.max(ticks.length, 1);
    const step = w / n;
    const labelEvery = n <= 12 ? 1 : n <= 40 ? 10 : Math.ceil(n / 4 / 10) * 10;
    return (
        <figure className="m-0">
            <svg viewBox={`0 0 ${w} ${h + 14}`} className="block h-auto w-full" role="img" aria-label={caption}>
                <line x1="0" x2={w} y1={h} y2={h} stroke="var(--line)" />
                <line x1="0" x2={w} y1="6" y2="6" stroke="var(--brass)" strokeDasharray="2 4" />
                {ticks.map((t, i) => {
                    const share = t.verdict === 'pending' ? 0 : Math.min(t.ms / limitMs, 1.08);
                    const th = Math.max(3, share * (h - 6));
                    const x = i * step + step / 2;
                    const color = t.verdict === 'pending' ? 'var(--pending)' : t.verdict === 'OK' ? 'var(--ink)' : VERDICT_COLOR[t.verdict];
                    return <line key={i} x1={x} x2={x} y1={h} y2={h - th} stroke={color} strokeWidth={Math.max(2, Math.min(14, step * 0.42))} />;
                })}
                {ticks.map((_, i) =>
                    i === 0 || (i + 1) % labelEvery === 0 ? (
                        <text key={`l${i}`} x={i * step + step / 2} y={h + 12} textAnchor="middle" fontSize="10" fill="var(--ink-2)" className="num font-mono">
                            {i + 1}
                        </text>
                    ) : null,
                )}
            </svg>
            <figcaption className="mt-2 text-sm text-ink-2">{caption}</figcaption>
        </figure>
    );
}
