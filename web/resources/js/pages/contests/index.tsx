import { Head, Link } from '@inertiajs/react';
import { type Phase, PhaseBadge } from '@/components/Contest';
import AppLayout from '@/layouts/AppLayout';
import { useT } from '@/lib/i18n';
import { formatDateTime, useZone } from '@/lib/time';

type Row = { id: string; title: string; rules: string; starts_at: string; ends_at: string; phase: Phase };

export default function ContestsIndex({ contests }: { contests: Row[] }) {
    const t = useT();
    const { zone, locale } = useZone();
    return (
        <AppLayout>
            <Head title={t('contests.title')} />
            <h1 className="mb-6 text-2xl font-semibold tracking-tight">{t('contests.title')}</h1>
            {contests.length === 0 ? (
                <p className="text-ink-2">{t('contests.none')}</p>
            ) : (
                <ul className="grid gap-3">
                    {contests.map((c) => (
                        <li key={c.id} className="flex flex-wrap items-baseline gap-x-4 gap-y-1 rounded-lg border border-line bg-surface px-4 py-3">
                            <Link href={`/contests/${c.id}`} className="font-medium underline-offset-4 hover:underline">{c.title}</Link>
                            <PhaseBadge phase={c.phase} />
                            <span className="text-xs uppercase text-ink-2">{c.rules}</span>
                            <span className="num ml-auto font-mono text-sm text-ink-2">{formatDateTime(c.starts_at, locale, zone)} — {formatDateTime(c.ends_at, locale, zone)}</span>
                        </li>
                    ))}
                </ul>
            )}
        </AppLayout>
    );
}
