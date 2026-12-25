import { Head, Link, usePage } from '@inertiajs/react';
import { VerdictBadge } from '@/components/VerdictBadge';
import AppLayout from '@/layouts/AppLayout';
import { useT } from '@/lib/i18n';

type Row = { id: string; problem: { slug: string; title: string } | null; language: string; status: string; verdict: string | null; created_at: string };

export default function SubmissionsIndex({ submissions }: { submissions: Row[] }) {
    const t = useT();
    const { locale } = usePage().props;
    const fmt = new Intl.DateTimeFormat(locale, { dateStyle: 'short', timeStyle: 'medium' });
    return (
        <AppLayout>
            <Head title={t('submissions.title')} />
            <h1 className="mb-6 text-2xl font-semibold tracking-tight">{t('submissions.title')}</h1>
            {submissions.length === 0 ? (
                <p className="text-ink-2">
                    {t('submissions.empty')} <Link href="/problems" className="underline underline-offset-4">{t('nav.problems')}</Link>
                </p>
            ) : (
                <div className="overflow-x-auto rounded-lg border border-line bg-surface">
                    <table className="w-full text-left text-sm">
                        <thead className="border-b border-line text-ink-2">
                            <tr>
                                <th scope="col" className="px-4 py-3 font-medium">{t('submissions.when')}</th>
                                <th scope="col" className="px-4 py-3 font-medium">{t('submissions.problem')}</th>
                                <th scope="col" className="px-4 py-3 font-medium">{t('submit.language')}</th>
                                <th scope="col" className="px-4 py-3 font-medium">{t('submissions.result')}</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-line-2">
                            {submissions.map((s) => (
                                <tr key={s.id}>
                                    <td className="num px-4 py-3 font-mono">
                                        <Link href={`/submissions/${s.id}`} className="underline-offset-4 hover:underline">
                                            {fmt.format(new Date(s.created_at))}
                                        </Link>
                                    </td>
                                    <td className="px-4 py-3">{s.problem?.title ?? '—'}</td>
                                    <td className="px-4 py-3 font-mono">{s.language}</td>
                                    <td className="px-4 py-3"><VerdictBadge status={s.status} verdict={s.verdict} /></td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </AppLayout>
    );
}
