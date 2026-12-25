import { Head, Link } from '@inertiajs/react';
import AppLayout from '@/layouts/AppLayout';
import { useT } from '@/lib/i18n';

type Row = { slug: string; title: string; cpu_ms: number; memory_kib: number };

export default function ProblemsIndex({ problems }: { problems: Row[] }) {
    const t = useT();
    return (
        <AppLayout>
            <Head title={t('problems.title')} />
            <h1 className="mb-6 text-2xl font-semibold tracking-tight">{t('problems.title')}</h1>
            {problems.length === 0 ? (
                <p className="text-ink-2">{t('problems.empty')}</p>
            ) : (
                <ul className="divide-y divide-line rounded-lg border border-line bg-surface">
                    {problems.map((p) => (
                        <li key={p.slug} className="flex flex-wrap items-baseline gap-x-6 gap-y-1 px-5 py-4">
                            <Link href={`/problems/${p.slug}`} className="font-medium underline-offset-4 hover:underline">
                                {p.title}
                            </Link>
                            <span className="num ml-auto font-mono text-sm text-ink-2">
                                {t('problems.limits', { ms: p.cpu_ms, mib: Math.round(p.memory_kib / 1024) })}
                            </span>
                        </li>
                    ))}
                </ul>
            )}
        </AppLayout>
    );
}
