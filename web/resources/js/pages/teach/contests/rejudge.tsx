import { Head, Link, router } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { FlashNotices } from '@/components/Problems';
import { TeachNav } from '@/components/Teach';
import { Button, Card, Notice } from '@/components/ui';
import AppLayout from '@/layouts/AppLayout';
import { useT } from '@/lib/i18n';

type Result = { verdict: string | null; score: number | null };
type Totals = { rank: number; solved: number; penalty: number; score: number };
type Batch = {
    id: string;
    status: 'running' | 'applied' | 'cancelled';
    created_at: string;
    total: number;
    finished: number;
    ready: boolean;
    internal_errors: number;
    changes: { submission: string; who: string; label: string; old: Result; new: Result }[];
    standings: { name: string; before: Totals; after: Totals }[];
};

/** Rejudge with a preview: start, watch the background judging, see whose verdicts and places change, then apply. */
export default function Rejudge({ contest, problems, batch }: {
    contest: { id: string; title: string; rules: 'icpc' | 'ioi' };
    problems: { label: string; title: string; version: number; newer_version: boolean }[];
    batch: Batch | null;
}) {
    const t = useT();
    const base = `/teach/contests/${contest.id}/rejudge`;
    const [labels, setLabels] = useState<string[]>([]);
    const [update, setUpdate] = useState<string[]>([]);
    const [confirmed, setConfirmed] = useState(false);
    const running = batch?.status === 'running';
    const toggle = (list: string[], set: (v: string[]) => void, l: string) => { set(list.includes(l) ? list.filter((x) => x !== l) : [...list, l]); };
    const show = (r: Result) => (contest.rules === 'ioi' ? `${r.verdict ?? '—'} · ${String(r.score ?? 0)}` : (r.verdict ?? '—'));

    useEffect(() => {
        if (!running || batch.ready) {
            return;
        }
        const timer = window.setInterval(() => { router.reload({ only: ['batch'] }); }, 3000);
        return () => { window.clearInterval(timer); };
    }, [running, batch?.ready]);

    return (
        <AppLayout>
            <Head title={`${t('rejudge.title')} · ${contest.title}`} />
            <TeachNav current="contests" />
            <div className="grid gap-6">
                <header className="grid gap-2">
                    <Link href={`/teach/contests/${contest.id}`} className="text-sm text-ink-2 hover:text-ink">← {contest.title}</Link>
                    <h1 className="text-2xl font-semibold tracking-tight">{t('rejudge.title')}</h1>
                    <p className="text-sm text-ink-2">{t('rejudge.explain')}</p>
                </header>
                <FlashNotices />

                {batch !== null && (
                    <Card className="grid gap-4">
                        <h2 className="text-lg font-semibold">{t(`rejudge.status.${batch.status}`)}</h2>
                        <p className="num font-mono text-sm" aria-live="polite">{t('rejudge.progress', { done: batch.finished, total: batch.total })}</p>
                        {batch.internal_errors > 0 && <Notice tone="warn">{t('rejudge.internal_errors', { n: batch.internal_errors })}</Notice>}
                        <h3 className="font-semibold">{t('rejudge.verdict_changes')} ({batch.changes.length})</h3>
                        {batch.changes.length === 0 ? <p className="text-sm text-ink-2">{t('rejudge.no_changes')}</p> : (
                            <table className="w-full text-left text-sm">
                                <thead className="text-ink-2"><tr>
                                    <th scope="col" className="py-1 font-medium">{t('scoreboard.participant')}</th>
                                    <th scope="col" className="py-1 font-medium">{t('submissions.problem')}</th>
                                    <th scope="col" className="py-1 font-medium">{t('rejudge.before')}</th>
                                    <th scope="col" className="py-1 font-medium">{t('rejudge.after')}</th>
                                </tr></thead>
                                <tbody className="divide-y divide-line-2">
                                    {batch.changes.map((c) => (
                                        <tr key={c.submission}>
                                            <td className="py-1">{c.who}</td>
                                            <td className="py-1 font-mono"><Link href={`/submissions/${c.submission}`} className="underline underline-offset-4">{c.label}</Link></td>
                                            <td className="py-1 font-mono">{show(c.old)}</td>
                                            <td className="py-1 font-mono font-semibold">{show(c.new)}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        )}
                        {running && (
                            <>
                                <h3 className="font-semibold">{t('rejudge.place_changes')} ({batch.standings.length})</h3>
                                {batch.standings.length === 0 ? <p className="text-sm text-ink-2">{t('rejudge.no_place_changes')}</p> : (
                                    <table className="w-full text-left text-sm">
                                        <thead className="text-ink-2"><tr>
                                            <th scope="col" className="py-1 font-medium">{t('scoreboard.participant')}</th>
                                            <th scope="col" className="py-1 font-medium">{t('rejudge.before')}</th>
                                            <th scope="col" className="py-1 font-medium">{t('rejudge.after')}</th>
                                        </tr></thead>
                                        <tbody className="divide-y divide-line-2">
                                            {batch.standings.map((r) => (
                                                <tr key={r.name}>
                                                    <td className="py-1">{r.name}</td>
                                                    <td className="num py-1 font-mono">{t('rejudge.totals', { rank: r.before.rank, solved: contest.rules === 'ioi' ? r.before.score : r.before.solved, penalty: r.before.penalty })}</td>
                                                    <td className="num py-1 font-mono font-semibold">{t('rejudge.totals', { rank: r.after.rank, solved: contest.rules === 'ioi' ? r.after.score : r.after.solved, penalty: r.after.penalty })}</td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                )}
                                <div className="flex flex-wrap items-center gap-4 border-t border-line pt-4">
                                    <label className="flex items-center gap-2 text-sm">
                                        <input type="checkbox" checked={confirmed} disabled={!batch.ready} onChange={(e) => { setConfirmed(e.target.checked); }} />
                                        {t('rejudge.confirm')}
                                    </label>
                                    <Button disabled={!batch.ready || !confirmed} onClick={() => { router.post(`${base}/${batch.id}/apply`, { confirm: '1' }, { preserveScroll: true }); }}>{t('rejudge.apply')}</Button>
                                    <Button variant="quiet" onClick={() => { router.post(`${base}/${batch.id}/cancel`, {}, { preserveScroll: true }); }}>{t('rejudge.cancel')}</Button>
                                </div>
                            </>
                        )}
                    </Card>
                )}

                {!running && (
                    <Card className="grid gap-4">
                        <h2 className="text-lg font-semibold">{t('rejudge.start_title')}</h2>
                        <fieldset className="grid gap-2">
                            <legend className="mb-2 text-sm font-medium">{t('rejudge.which')}</legend>
                            {problems.map((p) => (
                                <div key={p.label} className="flex flex-wrap items-center gap-4 text-sm">
                                    <label className="flex items-center gap-2">
                                        <input type="checkbox" checked={labels.includes(p.label)} onChange={() => { toggle(labels, setLabels, p.label); }} />
                                        <span className="font-mono font-semibold">{p.label}</span> {p.title} <span className="font-mono text-ink-2">v{p.version}</span>
                                    </label>
                                    {p.newer_version && (
                                        <label className="flex items-center gap-2">
                                            <input type="checkbox" checked={update.includes(p.label)} onChange={() => { toggle(update, setUpdate, p.label); }} />
                                            {t('rejudge.update_version')}
                                        </label>
                                    )}
                                </div>
                            ))}
                            <p className="text-sm text-ink-2">{t('rejudge.none_means_all')}</p>
                        </fieldset>
                        {update.length > 0 && <Notice tone="warn">{t('rejudge.update_warning')}</Notice>}
                        <div><Button onClick={() => { router.post(base, { labels, update }, { preserveScroll: true }); }}>{t('rejudge.start')}</Button></div>
                    </Card>
                )}
            </div>
        </AppLayout>
    );
}
