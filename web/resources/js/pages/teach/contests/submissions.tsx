import { Head, Link } from '@inertiajs/react';
import { TeachNav } from '@/components/Teach';
import { VerdictBadge } from '@/components/VerdictBadge';
import AppLayout from '@/layouts/AppLayout';
import { useT } from '@/lib/i18n';
import { formatDateTime, useZone } from '@/lib/time';

type Row = { id: string; who: string; label: string | null; language: string; status: string; verdict: string | null; score: number | null; created_at: string };

export default function ContestFeed({ contest, submissions }: { contest: { id: string; title: string; rules: string }; submissions: Row[] }) {
    const t = useT();
    const { zone, locale } = useZone();
    return (
        <AppLayout>
            <Head title={`${t('contests.all_submissions')} · ${contest.title}`} />
            <TeachNav current="contests" />
            <Link href={`/teach/contests/${contest.id}`} className="text-sm text-ink-2 hover:text-ink">← {contest.title}</Link>
            <h1 className="mb-6 mt-2 text-2xl font-semibold tracking-tight">{t('contests.all_submissions')}</h1>
            {submissions.length === 0 ? <p className="text-ink-2">{t('contests.no_submissions')}</p> : (
                <div className="overflow-x-auto rounded-lg border border-line bg-surface">
                    <table className="w-full text-left text-sm">
                        <thead className="border-b border-line text-ink-2"><tr>
                            <th scope="col" className="px-4 py-2 font-medium">{t('submissions.when')}</th>
                            <th scope="col" className="px-4 py-2 font-medium">{t('scoreboard.participant')}</th>
                            <th scope="col" className="px-4 py-2 font-medium">{t('submissions.problem')}</th>
                            <th scope="col" className="px-4 py-2 font-medium">{t('submit.language')}</th>
                            <th scope="col" className="px-4 py-2 font-medium">{t('submissions.result')}</th>
                        </tr></thead>
                        <tbody className="divide-y divide-line-2">
                            {submissions.map((s) => (
                                <tr key={s.id}>
                                    <td className="num px-4 py-2 font-mono"><Link href={`/submissions/${s.id}`} className="underline-offset-4 hover:underline">{formatDateTime(s.created_at, locale, zone)}</Link></td>
                                    <td className="px-4 py-2">{s.who}</td>
                                    <td className="px-4 py-2 font-mono">{s.label}</td>
                                    <td className="px-4 py-2 font-mono">{s.language}</td>
                                    <td className="px-4 py-2"><VerdictBadge status={s.status} verdict={s.verdict} />{s.score !== null && <span className="num ml-2 font-mono">{s.score}</span>}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </AppLayout>
    );
}
