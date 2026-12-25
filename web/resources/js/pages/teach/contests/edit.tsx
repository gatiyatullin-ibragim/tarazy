import { Head, Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { Countdown, type Phase, PhaseBadge } from '@/components/Contest';
import { ContestForm, type ContestSettings } from '@/components/ContestForm';
import { FlashNotices } from '@/components/Problems';
import { TeachNav } from '@/components/Teach';
import { Button, Card, Field } from '@/components/ui';
import AppLayout from '@/layouts/AppLayout';
import { useT } from '@/lib/i18n';
import { formatDateTime, useZone } from '@/lib/time';

type Contest = ContestSettings & { id: string; unfrozen_at: string | null; phase: Phase; started: boolean };
type ProblemRow = { label: string; slug: string; title: string; version: number; listed: boolean; newer_version: boolean };
type Person = { key: number; name: string; email: string; extra_minutes: number };
type Question = { id: string; from: string; label: string | null; question: string; answer: string | null; public: boolean; at: string };

export default function TeachContestEdit({ now, contest, problems, participants, groups, announcements, questions }: {
    now: string;
    contest: Contest;
    problems: ProblemRow[];
    participants: Person[];
    groups: { id: string; name: string; size: number }[];
    announcements: { id: number; body: string; at: string }[];
    questions: Question[];
}) {
    const t = useT();
    const { zone, locale } = useZone();
    const base = `/teach/contests/${contest.id}`;
    const frozen = contest.freeze_at !== null && contest.unfrozen_at === null && new Date(contest.freeze_at).getTime() <= new Date(now).getTime();
    const post = (url: string, confirmText?: string) => {
        if (confirmText !== undefined && !window.confirm(confirmText)) {
            return;
        }
        router.post(url, {}, { preserveScroll: true });
    };

    return (
        <AppLayout>
            <Head title={contest.title} />
            <TeachNav current="contests" />
            <div className="grid gap-6">
                <header className="grid gap-3">
                    <div className="flex flex-wrap items-baseline gap-3">
                        <h1 className="text-2xl font-semibold tracking-tight">{contest.title}</h1>
                        <PhaseBadge phase={contest.phase} />
                        {frozen && <span className="rounded border border-brass px-1.5 py-0.5 text-xs text-ink">{t('contests.frozen')}</span>}
                    </div>
                    <Countdown now={now} startsAt={contest.starts_at} endsAt={contest.ends_at} />
                    <nav aria-label={t('contests.jury_links')} className="flex flex-wrap gap-4 text-sm">
                        <Link href={`/contests/${contest.id}`} className="underline underline-offset-4">{t('contests.participant_view')}</Link>
                        <Link href={`/contests/${contest.id}/scoreboard`} className="underline underline-offset-4">{t('contests.scoreboard')}</Link>
                        <Link href={`${base}/submissions`} className="underline underline-offset-4">{t('contests.all_submissions')}</Link>
                        <Link href={`${base}/rejudge`} className="underline underline-offset-4">{t('rejudge.title')}</Link>
                        <a href={`${base}/results.csv`} className="underline underline-offset-4">{t('contests.export_csv')}</a>
                    </nav>
                    <div className="flex flex-wrap gap-3">
                        {contest.phase === 'running' && !frozen && <Button variant="quiet" onClick={() => { post(`${base}/freeze`, t('contests.confirm_freeze')); }}>{t('contests.freeze_now')}</Button>}
                        {contest.phase === 'running' && <Button variant="danger" onClick={() => { post(`${base}/end`, t('contests.confirm_end')); }}>{t('contests.end_now')}</Button>}
                        {contest.phase === 'ended' && frozen && <Button onClick={() => { post(`${base}/unfreeze`, t('contests.confirm_unfreeze')); }}>{t('contests.unfreeze')}</Button>}
                    </div>
                </header>
                <FlashNotices />

                <Card className="grid gap-4">
                    <h2 className="text-lg font-semibold">{t('contests.settings')}</h2>
                    {contest.started && <p className="text-sm text-ink-2">{t('contests.locked_hint')}</p>}
                    <ContestForm key={`${contest.ends_at}-${contest.freeze_at ?? ''}`} initial={contest} url={base} method="put" started={contest.started} submitLabel={t('teach.save')} />
                </Card>

                <ProblemsSection base={base} problems={problems} started={contest.started} />
                <ParticipantsSection base={base} participants={participants} groups={groups} started={contest.started} />

                <Card className="grid gap-4">
                    <h2 className="text-lg font-semibold">{t('contests.announcements')}</h2>
                    <Announce base={base} />
                    {announcements.map((a) => (
                        <p key={a.id} className="whitespace-pre-wrap border-l-2 border-line pl-3 text-sm">
                            <span className="num mr-2 font-mono text-xs text-ink-2">{formatDateTime(a.at, locale, zone)}</span>
                            {a.body}
                        </p>
                    ))}
                </Card>

                <Card className="grid gap-4">
                    <h2 className="text-lg font-semibold">{t('contests.questions')} ({questions.filter((q) => q.answer === null).length})</h2>
                    {questions.length === 0 && <p className="text-sm text-ink-2">{t('contests.no_questions')}</p>}
                    {questions.map((q) => <Answer key={q.id} base={base} q={q} />)}
                </Card>
            </div>
        </AppLayout>
    );
}

function ProblemsSection({ base, problems, started }: { base: string; problems: ProblemRow[]; started: boolean }) {
    const t = useT();
    const add = useForm({ slug: '' });
    return (
        <Card className="grid gap-4">
            <h2 className="text-lg font-semibold">{t('contests.problems')} ({problems.length})</h2>
            {problems.length > 0 && (
                <ul className="divide-y divide-line-2">
                    {problems.map((p) => (
                        <li key={p.label} className="flex flex-wrap items-center gap-x-4 gap-y-1 py-2 text-sm">
                            <span className="font-mono font-semibold">{p.label}</span>
                            <span>{p.title}</span>
                            <span className="font-mono text-ink-2">{p.slug} · v{p.version}</span>
                            {!p.listed && <span className="rounded border border-line px-1.5 text-xs text-ink-2">{t('contests.unlisted')}</span>}
                            {p.newer_version && <span className="rounded border border-brass px-1.5 text-xs text-ink">{t('contests.newer_version')}</span>}
                            {!started && (
                                <Button variant="danger" className="ml-auto h-9" onClick={() => { router.delete(`${base}/problems/${p.label}`, { preserveScroll: true }); }}>
                                    {t('teach.remove')}
                                </Button>
                            )}
                        </li>
                    ))}
                </ul>
            )}
            {started ? (
                <p className="text-sm text-ink-2">{t('contests.problems_locked')}</p>
            ) : (
                <form className="flex flex-wrap items-end gap-3" onSubmit={(e) => { e.preventDefault(); add.post(`${base}/problems`, { preserveScroll: true, onSuccess: () => { add.reset(); } }); }}>
                    <Field label={t('contests.problem_slug')} value={add.data.slug} onChange={(e) => { add.setData('slug', e.target.value); }} hint={t('contests.problem_slug_hint')} className="min-w-64" />
                    <Button type="submit" variant="quiet" busy={add.processing} disabled={add.data.slug.trim() === ''} className="mb-7">{t('contests.add_problem')}</Button>
                </form>
            )}
        </Card>
    );
}

function ParticipantsSection({ base, participants, groups, started }: { base: string; participants: Person[]; groups: { id: string; name: string; size: number }[]; started: boolean }) {
    const t = useT();
    const emails = useForm({ emails: '' });
    const [group, setGroup] = useState(groups[0]?.id ?? '');
    return (
        <Card className="grid gap-4">
            <h2 className="text-lg font-semibold">{t('contests.participants')} ({participants.length})</h2>
            <div className="grid gap-4 md:grid-cols-2">
                <form className="grid content-start gap-3" onSubmit={(e) => { e.preventDefault(); router.post(`${base}/participants/group`, { group }, { preserveScroll: true }); }}>
                    <label className="grid gap-1.5 text-sm font-medium">
                        {t('contests.from_group')}
                        <select value={group} onChange={(e) => { setGroup(e.target.value); }} className="h-11 rounded-md border border-line bg-surface px-3 text-base" disabled={groups.length === 0}>
                            {groups.map((g) => <option key={g.id} value={g.id}>{g.name} ({g.size})</option>)}
                        </select>
                    </label>
                    {groups.length === 0 && <p className="text-sm text-ink-2"><Link href="/teach/groups" className="underline underline-offset-4">{t('contests.make_group')}</Link></p>}
                    <div><Button type="submit" variant="quiet" disabled={group === ''}>{t('contests.add_group')}</Button></div>
                </form>
                <form className="grid content-start gap-3" onSubmit={(e) => { e.preventDefault(); emails.post(`${base}/participants`, { preserveScroll: true, onSuccess: () => { emails.reset(); } }); }}>
                    <label className="grid gap-1.5 text-sm font-medium">
                        {t('contests.by_email')}
                        <textarea value={emails.data.emails} onChange={(e) => { emails.setData('emails', e.target.value); }} rows={3} className="rounded-md border border-line bg-bg p-3 font-mono text-sm" />
                    </label>
                    <div><Button type="submit" variant="quiet" busy={emails.processing} disabled={emails.data.emails.trim() === ''}>{t('contests.add_people')}</Button></div>
                </form>
            </div>
            {participants.length > 0 && (
                <div className="overflow-x-auto">
                    <table className="w-full text-left text-sm">
                        <thead className="text-ink-2">
                            <tr>
                                <th scope="col" className="py-2 font-medium">{t('contests.name')}</th>
                                <th scope="col" className="py-2 font-medium">{t('auth.email')}</th>
                                <th scope="col" className="py-2 font-medium">{t('contests.extra_minutes')}</th>
                                <th scope="col" className="py-2"><span className="sr-only">{t('teach.remove')}</span></th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-line-2">
                            {participants.map((p) => <ParticipantRow key={p.key} base={base} p={p} started={started} />)}
                        </tbody>
                    </table>
                </div>
            )}
        </Card>
    );
}

function ParticipantRow({ base, p, started }: { base: string; p: Person; started: boolean }) {
    const t = useT();
    const [extra, setExtra] = useState(p.extra_minutes);
    return (
        <tr>
            <td className="py-2">{p.name}</td>
            <td className="py-2 font-mono">{p.email}</td>
            <td className="py-2">
                <form className="flex items-center gap-2" onSubmit={(e) => { e.preventDefault(); router.put(`${base}/participants/${String(p.key)}/extra`, { minutes: extra }, { preserveScroll: true }); }}>
                    <input type="number" min={0} max={1440} value={extra} onChange={(e) => { setExtra(Number(e.target.value)); }} aria-label={t('contests.extra_for', { name: p.name })}
                        className="h-9 w-20 rounded-md border border-line bg-surface px-2 font-mono" />
                    {extra !== p.extra_minutes && <Button type="submit" variant="quiet" className="h-9">{t('teach.save')}</Button>}
                </form>
            </td>
            <td className="py-2 text-right">
                {!started && (
                    <Button variant="danger" className="h-9" onClick={() => { router.delete(`${base}/participants/${String(p.key)}`, { preserveScroll: true }); }}>
                        {t('teach.remove')}
                    </Button>
                )}
            </td>
        </tr>
    );
}

function Announce({ base }: { base: string }) {
    const t = useT();
    const form = useForm({ body: '' });
    return (
        <form className="grid gap-3" onSubmit={(e) => { e.preventDefault(); form.post(`${base}/announcements`, { preserveScroll: true, onSuccess: () => { form.reset(); } }); }}>
            <label className="grid gap-1.5 text-sm font-medium">
                {t('contests.new_announcement')}
                <textarea value={form.data.body} onChange={(e) => { form.setData('body', e.target.value); }} rows={2} maxLength={2000} className="rounded-md border border-line bg-bg p-3 text-sm" />
            </label>
            <div><Button type="submit" variant="quiet" busy={form.processing} disabled={form.data.body.trim() === ''}>{t('contests.announce')}</Button></div>
        </form>
    );
}

function Answer({ base, q }: { base: string; q: Question }) {
    const t = useT();
    const form = useForm({ answer: q.answer ?? '', public: q.public });
    return (
        <form className="grid gap-2 border-l-2 border-line pl-3 text-sm" onSubmit={(e) => { e.preventDefault(); form.put(`${base}/questions/${q.id}`, { preserveScroll: true }); }}>
            <p><span className="font-medium">{q.from}</span> · <span className="font-mono">{q.label ?? t('contests.general')}</span> · {q.question}</p>
            <label className="grid gap-1">
                <span className="sr-only">{t('contests.answer')}</span>
                <textarea value={form.data.answer} onChange={(e) => { form.setData('answer', e.target.value); }} rows={2} maxLength={2000} placeholder={t('contests.answer')} className="rounded-md border border-line bg-bg p-2" />
            </label>
            <div className="flex flex-wrap items-center gap-3">
                <label className="flex items-center gap-2">
                    <input type="checkbox" checked={form.data.public} onChange={(e) => { form.setData('public', e.target.checked); }} />
                    {t('contests.answer_to_all')}
                </label>
                <Button type="submit" variant="quiet" className="h-9" busy={form.processing} disabled={form.data.answer.trim() === ''}>{t('contests.send_answer')}</Button>
            </div>
        </form>
    );
}
