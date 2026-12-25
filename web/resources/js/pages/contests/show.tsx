import { Head, Link, router, useForm } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { ContestTabs, Countdown, type Phase, PhaseBadge } from '@/components/Contest';
import { FlashNotices } from '@/components/Problems';
import { Cell, type Board } from '@/components/ScoreboardTable';
import { Button, Card, Notice } from '@/components/ui';
import AppLayout from '@/layouts/AppLayout';
import { useT } from '@/lib/i18n';
import { getJson } from '@/lib/json';
import { formatDateTime, useZone } from '@/lib/time';

type Contest = { id: string; title: string; rules: 'icpc' | 'ioi'; starts_at: string; ends_at: string; extra_minutes: number; frozen: boolean; phase: Phase; jury: boolean };
type Question = { id: string; mine: boolean; label: string | null; question: string; answer: string | null; public: boolean; at: string };

export default function ContestShow({ now, contest, problems, announcements, questions }: {
    now: string;
    contest: Contest;
    problems: { label: string; title: string }[];
    announcements: { id: number; body: string; at: string }[];
    questions: Question[];
}) {
    const t = useT();
    const { zone, locale } = useZone();
    const [mine, setMine] = useState<Board['me']>(null);
    const ask = useForm({ label: '', question: '' });

    // Own results per problem come from the scoreboard API (the participant's live row, also during a freeze).
    useEffect(() => {
        if (contest.phase === 'upcoming' || contest.jury) {
            return;
        }
        let gone = false;
        const load = () => {
            getJson(`/api/v1/contests/${contest.id}/scoreboard`).then((b) => { if (!gone) setMine((b as Board).me); }).catch(() => undefined);
        };
        load();
        const timer = window.setInterval(load, 30000);
        return () => { gone = true; window.clearInterval(timer); };
    }, [contest.id, contest.phase, contest.jury]);

    // Announcements and answers: re-read every 30 seconds while the contest runs.
    useEffect(() => {
        if (contest.phase !== 'running') {
            return;
        }
        const timer = window.setInterval(() => { router.reload({ only: ['announcements', 'questions'] }); }, 30000);
        return () => { window.clearInterval(timer); };
    }, [contest.phase]);

    return (
        <AppLayout>
            <Head title={contest.title} />
            <div className="grid gap-6">
                <header className="grid gap-3">
                    <div className="flex flex-wrap items-baseline gap-3">
                        <h1 className="text-2xl font-semibold tracking-tight">{contest.title}</h1>
                        <PhaseBadge phase={contest.phase} />
                        <span className="text-xs uppercase text-ink-2">{contest.rules}</span>
                    </div>
                    <Countdown now={now} startsAt={contest.starts_at} endsAt={contest.ends_at} />
                    <p className="num font-mono text-sm text-ink-2">
                        {formatDateTime(contest.starts_at, locale, zone)} — {formatDateTime(contest.ends_at, locale, zone)}
                        {contest.extra_minutes > 0 && ` · ${t('contests.extra', { n: contest.extra_minutes })}`}
                    </p>
                    {contest.frozen && <Notice tone="warn">{t('contests.frozen_notice')}</Notice>}
                    <ContestTabs id={contest.id} current="overview" jury={contest.jury} />
                </header>
                <FlashNotices />
                {announcements.length > 0 && (
                    <section aria-labelledby="announcements" className="grid gap-2">
                        <h2 id="announcements" className="text-lg font-semibold">{t('contests.announcements')}</h2>
                        {announcements.map((a) => (
                            <Notice key={a.id}>
                                <span className="num mr-2 font-mono text-xs text-ink-2">{formatDateTime(a.at, locale, zone)}</span>
                                <span className="whitespace-pre-wrap">{a.body}</span>
                            </Notice>
                        ))}
                    </section>
                )}
                <section aria-labelledby="problems" className="grid gap-2">
                    <h2 id="problems" className="text-lg font-semibold">{t('contests.problems')}</h2>
                    {problems.length === 0 ? (
                        <p className="text-ink-2">{t('contests.problems_after_start')}</p>
                    ) : (
                        <ul className="divide-y divide-line-2 rounded-lg border border-line bg-surface">
                            {problems.map((p) => (
                                <li key={p.label} className="flex items-center gap-4 px-4 py-3">
                                    <span className="font-mono font-semibold">{p.label}</span>
                                    <Link href={`/contests/${contest.id}/problems/${p.label}`} className="underline-offset-4 hover:underline">{p.title}</Link>
                                    {mine && <span className="num ml-auto font-mono" aria-label={t('contests.your_result')}><Cell cell={mine.cells[p.label]} /></span>}
                                </li>
                            ))}
                        </ul>
                    )}
                </section>
                {!contest.jury && (
                    <Card className="grid gap-4">
                        <h2 className="text-lg font-semibold">{t('contests.questions')}</h2>
                        {questions.map((q) => (
                            <div key={q.id} className="grid gap-1 border-l-2 border-line pl-3 text-sm">
                                <p><span className="font-mono">{q.label ?? t('contests.general')}</span> · {q.question}</p>
                                <p className={q.answer ? '' : 'text-ink-2'}>{q.answer ?? t('contests.no_answer_yet')}{q.public && q.answer && <span className="ml-2 text-xs text-ink-2">({t('contests.answer_public')})</span>}</p>
                            </div>
                        ))}
                        {contest.phase === 'running' && (
                            <form className="grid gap-3" onSubmit={(e) => { e.preventDefault(); ask.post(`/contests/${contest.id}/questions`, { preserveScroll: true, onSuccess: () => { ask.reset(); } }); }}>
                                <label className="grid max-w-xs gap-1.5 text-sm font-medium">
                                    {t('contests.question_about')}
                                    <select value={ask.data.label} onChange={(e) => { ask.setData('label', e.target.value); }} className="h-11 rounded-md border border-line bg-surface px-3 text-base">
                                        <option value="">{t('contests.general')}</option>
                                        {problems.map((p) => <option key={p.label} value={p.label}>{p.label}. {p.title}</option>)}
                                    </select>
                                </label>
                                <label className="grid gap-1.5 text-sm font-medium">
                                    {t('contests.question')}
                                    <textarea value={ask.data.question} onChange={(e) => { ask.setData('question', e.target.value); }} rows={3} maxLength={2000} className="rounded-md border border-line bg-bg p-3 text-sm" />
                                </label>
                                {ask.errors.question && <p className="text-sm text-wa" role="alert">{ask.errors.question}</p>}
                                <div><Button type="submit" variant="quiet" busy={ask.processing} disabled={ask.data.question.trim() === ''}>{t('contests.ask')}</Button></div>
                            </form>
                        )}
                    </Card>
                )}
            </div>
        </AppLayout>
    );
}
