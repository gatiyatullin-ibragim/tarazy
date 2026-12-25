import { Head, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { ContestTabs, Countdown } from '@/components/Contest';
import { type Board, ScoreboardTable } from '@/components/ScoreboardTable';
import { Notice } from '@/components/ui';
import AppLayout from '@/layouts/AppLayout';
import { useT } from '@/lib/i18n';
import { getJson } from '@/lib/json';
import { live } from '@/lib/live';

/**
 * The live scoreboard. Push events only say "changed"; the page re-reads the API, which decides what this viewer
 * may see. Without WebSocket it re-reads every 30 seconds.
 */
export default function Scoreboard({ now, board: initial }: { now: string; board: Board }) {
    const t = useT();
    const { live: liveConfig, auth } = usePage().props;
    const [board, setBoard] = useState(initial);
    const id = initial.contest.id;
    const audience = initial.audience;

    useEffect(() => {
        let gone = false;
        const reload = () => {
            getJson(`/api/v1/contests/${id}/scoreboard`).then((b) => { if (!gone) setBoard(b as Board); }).catch(() => undefined);
        };
        const echo = live(liveConfig.key);
        const channel = echo?.private(`contests.${id}.${audience}`);
        channel?.listen('.scoreboard.changed', reload);
        const timer = window.setInterval(reload, 30000);
        return () => {
            gone = true;
            window.clearInterval(timer);
            echo?.leave(`contests.${id}.${audience}`);
        };
    }, [id, audience, liveConfig.key]);

    return (
        <AppLayout>
            <Head title={`${t('contests.scoreboard')} · ${board.contest.title}`} />
            <div className="grid gap-6">
                <header className="grid gap-3">
                    <h1 className="text-2xl font-semibold tracking-tight">{board.contest.title}</h1>
                    <Countdown now={now} startsAt={board.contest.starts_at} endsAt={board.contest.ends_at} />
                    <ContestTabs id={id} current="scoreboard" jury={audience === 'jury'} />
                </header>
                {board.contest.frozen && <Notice tone="warn">{t('scoreboard.frozen')}</Notice>}
                {audience === 'jury' && <Notice>{t('scoreboard.jury_view')}</Notice>}
                {board.me && board.contest.frozen && (
                    <section aria-labelledby="mine" className="grid gap-2">
                        <h2 id="mine" className="text-lg font-semibold">{t('scoreboard.your_live')}</h2>
                        <ScoreboardTable board={{ ...board, rows: [{ ...board.me, name: auth.user?.name ?? t('scoreboard.you'), me: false }] }} />
                    </section>
                )}
                <ScoreboardTable board={board} />
                <p className="text-sm text-ink-2">{board.contest.rules === 'icpc' ? t('scoreboard.legend_icpc') : t('scoreboard.legend_ioi')}</p>
            </div>
        </AppLayout>
    );
}
