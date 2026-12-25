import { Link } from '@inertiajs/react';
import { useT } from '@/lib/i18n';
import { formatDuration, useServerNow } from '@/lib/time';

export type Phase = 'upcoming' | 'running' | 'ended';

/** "Starts in", "Ends in" or "Finished", counted on the server's clock. */
export function Countdown({ now, startsAt, endsAt }: { now: string; startsAt: string; endsAt: string }) {
    const t = useT();
    const at = useServerNow(now);
    const start = new Date(startsAt).getTime();
    const end = new Date(endsAt).getTime();
    const [label, ms] = at < start ? [t('contests.starts_in'), start - at] : at < end ? [t('contests.ends_in'), end - at] : [t('contests.finished'), 0];
    return (
        <p className="flex items-baseline gap-2" aria-live="off">
            <span className="text-sm text-ink-2">{label}</span>
            {ms > 0 && <span className="num font-mono text-xl tabular-nums">{formatDuration(ms)}</span>}
        </p>
    );
}

export function PhaseBadge({ phase }: { phase: Phase }) {
    const t = useT();
    const look = { upcoming: 'border-line text-ink-2', running: 'border-ok text-ok', ended: 'border-line text-ink-2' }[phase];
    return <span className={`rounded border px-1.5 py-0.5 text-xs ${look}`}>{t(`contests.phase.${phase}`)}</span>;
}

/** Tabs of a contest for participants and the jury. */
export function ContestTabs({ id, current, jury = false }: { id: string; current: 'overview' | 'scoreboard' | 'submissions'; jury?: boolean }) {
    const t = useT();
    const tabs: [string, string, typeof current | 'jury'][] = [
        [`/contests/${id}`, t('contests.overview'), 'overview'],
        [`/contests/${id}/scoreboard`, t('contests.scoreboard'), 'scoreboard'],
        [`/submissions?contest=${id}`, t('contests.my_submissions'), 'submissions'],
    ];
    if (jury) {
        tabs.push([`/teach/contests/${id}`, t('contests.jury'), 'jury']);
    }
    return (
        <nav aria-label={t('contests.sections')} className="flex flex-wrap gap-4 border-b border-line text-sm">
            {tabs.map(([href, label, key]) => (
                <Link key={href} href={href} aria-current={key === current ? 'page' : undefined}
                    className={`-mb-px border-b-2 pb-2 ${key === current ? 'border-brass font-medium' : 'border-transparent text-ink-2 hover:text-ink'}`}>
                    {label}
                </Link>
            ))}
        </nav>
    );
}
