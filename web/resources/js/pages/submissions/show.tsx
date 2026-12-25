import { Head, Link, router, usePage } from '@inertiajs/react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { Scale, type Tick } from '@/components/Scale';
import { Card, Notice } from '@/components/ui';
import { VerdictBadge } from '@/components/VerdictBadge';
import AppLayout from '@/layouts/AppLayout';
import { useT } from '@/lib/i18n';
import { live } from '@/lib/live';
import { isVerdict } from '@/lib/verdicts';

type TestRow = { ordinal: number; verdict: string; cpu_ms: number; wall_ms: number; memory_kib: number };
type Submission = {
    id: string;
    problem: { slug: string; title: string } | null;
    language: string;
    language_name: string;
    source: string;
    status: string;
    verdict: string | null;
    score: number | null;
    own: boolean;
    contest: { id: string; title: string; label: string | null } | null;
    attempt_no: number;
    created_at: string;
    finished_at: string | null;
    compile_log: string | null;
    queue_position: number | null;
    limits: { cpu_ms: number; memory_kib: number };
    tests_total: number;
    tests: TestRow[];
};
type Progress = { attempt_no: number; seq: number; stage: string; tests_total?: number; test?: TestRow };

const FINAL = new Set(['judged', 'failed']);

export default function SubmissionShow({ submission }: { submission: Submission }) {
    const t = useT();
    const { live: liveConfig } = usePage().props;
    const [stage, setStage] = useState<string | null>(null);
    const [streamed, setStreamed] = useState<Record<number, TestRow>>({});
    // Progress is lossy and may arrive out of order (redelivery restarts seq higher): keep only newer events.
    const lastSeq = useRef(-1);
    const final = FINAL.has(submission.status);

    // Live: progress fills the scale tick by tick; the final event reloads the server's truth.
    useEffect(() => {
        if (final) {
            return;
        }
        const echo = live(liveConfig.key);
        if (echo === null) {
            return;
        }
        const channel = echo.private(`submissions.${submission.id}`);
        channel.listen('.submission.progress', (p: Progress) => {
            if (p.attempt_no !== submission.attempt_no) {
                return;
            }
            if (p.seq <= lastSeq.current) {
                return;
            }
            if (Math.floor(p.seq / 1_000_000) > Math.floor(lastSeq.current / 1_000_000)) {
                // A new delivery of the job starts the scale again.
                setStreamed({});
            }
            lastSeq.current = p.seq;
            setStage(p.stage);
            const test = p.test;
            if (test !== undefined) {
                setStreamed((s) => ({ ...s, [test.ordinal]: test }));
            }
        });
        channel.listen('.submission.updated', () => { router.reload({ only: ['submission'] }); });
        // A verdict published before the subscription was confirmed would be missed: read the state once more.
        channel.subscribed(() => { router.reload({ only: ['submission'] }); });
        return () => { echo.leave(`submissions.${submission.id}`); };
    }, [final, liveConfig.key, submission.id, submission.attempt_no]);

    // Fallback without WebSocket (or a missed event): the page asks the server every few seconds.
    useEffect(() => {
        if (final) {
            return;
        }
        const timer = window.setInterval(() => { router.reload({ only: ['submission'] }); }, 5000);
        return () => { window.clearInterval(timer); };
    }, [final]);

    const ticks: Tick[] = useMemo(() => {
        const known: Record<number, TestRow> = { ...streamed };
        for (const r of submission.tests) {
            known[r.ordinal] = r;
        }
        return Array.from({ length: submission.tests_total }, (_, i) => {
            const r = known[i + 1];
            return r && isVerdict(r.verdict) ? { ms: r.cpu_ms, verdict: r.verdict } : { ms: 0, verdict: 'pending' as const };
        });
    }, [streamed, submission.tests, submission.tests_total]);

    const status = final ? submission.status : (stage ?? submission.status);
    const done = ticks.filter((k) => k.verdict !== 'pending').length;
    const failedTest = submission.tests.find((r) => r.verdict !== 'OK');

    return (
        <AppLayout>
            <Head title={t('submission.title')} />
            <div className="grid gap-6">
                <header className="flex flex-wrap items-baseline gap-x-4 gap-y-2">
                    <h1 className="text-2xl font-semibold tracking-tight">
                        {submission.problem ? (
                            <Link href={submission.contest?.label ? `/contests/${submission.contest.id}/problems/${submission.contest.label}` : `/problems/${submission.problem.slug}`} className="underline-offset-4 hover:underline">
                                {submission.problem.title}
                            </Link>
                        ) : (
                            t('submission.title')
                        )}
                    </h1>
                    <span className="font-mono text-sm text-ink-2">{submission.language_name}</span>
                    {submission.contest && (
                        <Link href={`/contests/${submission.contest.id}`} className="rounded border border-line px-1.5 py-0.5 text-xs text-ink-2 hover:text-ink">
                            {submission.contest.title}{submission.contest.label !== null && ` · ${submission.contest.label}`}
                        </Link>
                    )}
                </header>

                <Card className="grid gap-4">
                    <div aria-live="polite" className="flex flex-wrap items-center gap-x-6 gap-y-2">
                        <VerdictBadge status={status} verdict={final ? submission.verdict : null} />
                        {final && submission.score !== null && <span className="num font-mono text-lg">{t('submission.score', { n: submission.score })}</span>}
                        {!final && submission.queue_position !== null && stage === null && (
                            <span className="text-sm text-ink-2">{t('submission.queue', { n: submission.queue_position })}</span>
                        )}
                        {!final && status === 'running' && (
                            <span className="num font-mono text-sm text-ink-2">{t('submission.progress', { done, total: submission.tests_total })}</span>
                        )}
                        {final && failedTest && submission.verdict !== 'OK' && (
                            <span className="text-sm text-ink-2">{t('submission.failed_on', { n: failedTest.ordinal })}</span>
                        )}
                    </div>
                    <Scale
                        ticks={ticks}
                        limitMs={submission.limits.cpu_ms}
                        caption={t('submission.scale', { total: submission.tests_total, ms: submission.limits.cpu_ms })}
                    />
                    {submission.status === 'failed' && <Notice tone="warn">{t('submission.internal')}</Notice>}
                </Card>

                {submission.compile_log && (
                    <section className="grid gap-2">
                        <h2 className="text-lg font-semibold">{t('submission.compile_log')}</h2>
                        <pre className="max-h-96 overflow-auto rounded-md border border-line bg-surface p-3 font-mono text-xs">{submission.compile_log}</pre>
                    </section>
                )}

                {submission.tests.length > 0 && (
                    <section className="grid gap-2">
                        <h2 className="text-lg font-semibold">{t('submission.tests')}</h2>
                        <div className="overflow-x-auto rounded-lg border border-line bg-surface">
                            <table className="w-full text-left text-sm">
                                <thead className="border-b border-line text-ink-2">
                                    <tr>
                                        <th scope="col" className="px-4 py-2 font-medium">#</th>
                                        <th scope="col" className="px-4 py-2 font-medium">{t('submissions.result')}</th>
                                        <th scope="col" className="px-4 py-2 text-right font-medium">{t('submission.cpu')}</th>
                                        <th scope="col" className="px-4 py-2 text-right font-medium">{t('submission.memory')}</th>
                                    </tr>
                                </thead>
                                <tbody className="num divide-y divide-line-2 font-mono">
                                    {submission.tests.map((r) => (
                                        <tr key={r.ordinal}>
                                            <td className="px-4 py-2">{r.ordinal}</td>
                                            <td className="px-4 py-2 font-sans"><VerdictBadge status="judged" verdict={r.verdict} /></td>
                                            <td className="px-4 py-2 text-right">{r.cpu_ms}</td>
                                            <td className="px-4 py-2 text-right">{(r.memory_kib / 1024).toFixed(1)}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </section>
                )}

                <details className="rounded-lg border border-line bg-surface">
                    <summary className="cursor-pointer px-4 py-3 text-sm font-medium">{t('submission.source')}</summary>
                    <pre className="overflow-x-auto border-t border-line p-4 font-mono text-sm">{submission.source}</pre>
                </details>
            </div>
        </AppLayout>
    );
}
