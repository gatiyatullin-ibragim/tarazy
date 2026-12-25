import { Head, Link } from '@inertiajs/react';
import { type Phase, PhaseBadge } from '@/components/Contest';
import { ContestForm } from '@/components/ContestForm';
import { FlashNotices } from '@/components/Problems';
import { TeachNav } from '@/components/Teach';
import { Card } from '@/components/ui';
import AppLayout from '@/layouts/AppLayout';
import { useT } from '@/lib/i18n';
import { formatDateTime, useZone } from '@/lib/time';

type Row = { id: string; title: string; rules: string; starts_at: string; ends_at: string; phase: Phase };

function inHours(now: string, h: number): string {
    const d = new Date(now);
    d.setUTCMinutes(0, 0, 0);
    return new Date(d.getTime() + h * 3600_000).toISOString();
}

export default function TeachContests({ now, contests }: { now: string; contests: Row[] }) {
    const t = useT();
    const { zone, locale } = useZone();
    return (
        <AppLayout>
            <Head title={t('teach.contests')} />
            <TeachNav current="contests" />
            <h1 className="mb-6 text-2xl font-semibold tracking-tight">{t('teach.contests')}</h1>
            <div className="grid gap-6">
                <FlashNotices />
                {contests.length > 0 && (
                    <ul className="grid gap-3">
                        {contests.map((c) => (
                            <li key={c.id} className="flex flex-wrap items-baseline gap-x-4 gap-y-1 rounded-lg border border-line bg-surface px-4 py-3">
                                <Link href={`/teach/contests/${c.id}`} className="font-medium underline-offset-4 hover:underline">{c.title}</Link>
                                <PhaseBadge phase={c.phase} />
                                <span className="text-xs uppercase text-ink-2">{c.rules}</span>
                                <span className="num ml-auto font-mono text-sm text-ink-2">{formatDateTime(c.starts_at, locale, zone)}</span>
                            </li>
                        ))}
                    </ul>
                )}
                <Card className="grid gap-4">
                    <h2 className="text-lg font-semibold">{t('contests.new')}</h2>
                    <ContestForm
                        url="/teach/contests"
                        method="post"
                        submitLabel={t('contests.create')}
                        initial={{ title: '', rules: 'icpc', starts_at: inHours(now, 1), ends_at: inHours(now, 6), freeze_at: inHours(now, 5), penalty_minutes: 20, penalize_ce: false }}
                    />
                </Card>
            </div>
        </AppLayout>
    );
}
