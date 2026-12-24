/**
 * The instrument scale of direction A: one tick per test, height is the share of the time limit.
 * Static here (phase 2 home page); the live version arrives with the verdict page in phase 4.
 */
type Tick = { ms: number; verdict: 'ok' | 'tle' | 'pending' };

export function Scale({ ticks, limitMs, caption }: { ticks: Tick[]; limitMs: number; caption: string }) {
    const w = 640;
    const h = 72;
    const step = w / ticks.length;
    const color = { ok: 'var(--ink)', tle: 'var(--tle)', pending: 'var(--pending)' };
    return (
        <figure className="m-0">
            <svg viewBox={`0 0 ${w} ${h + 14}`} className="block h-auto w-full" role="img" aria-label={caption}>
                <line x1="0" x2={w} y1={h} y2={h} stroke="var(--line)" />
                <line x1="0" x2={w} y1="6" y2="6" stroke="var(--brass)" strokeDasharray="2 4" />
                {ticks.map((t, i) => {
                    const share = Math.min(t.ms / limitMs, 1.08);
                    const th = Math.max(3, share * (h - 6));
                    const x = i * step + step / 2;
                    return <line key={i} x1={x} x2={x} y1={h} y2={h - th} stroke={color[t.verdict]} strokeWidth={Math.max(2, step * 0.42)} />;
                })}
                {[0, 9, 19, 29, 39].filter((i) => i < ticks.length).map((i) => (
                    <text key={i} x={i * step + step / 2} y={h + 12} textAnchor="middle" fontSize="10" fill="var(--ink-2)" className="num font-mono">
                        {i + 1}
                    </text>
                ))}
            </svg>
            <figcaption className="mt-2 text-sm text-ink-2">{caption}</figcaption>
        </figure>
    );
}
