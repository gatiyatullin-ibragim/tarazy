import { Head, Link, usePage } from '@inertiajs/react';
import { Scale } from '@/components/Scale';
import { Card, Notice } from '@/components/ui';
import AppLayout from '@/layouts/AppLayout';
import { useT } from '@/lib/i18n';

// Illustrative scale for the landing page: fixed shape, not data from any real submission.
const EXAMPLE = Array.from({ length: 40 }, (_, i) => ({
    ms: i < 33 ? 180 + ((i * 137) % 520) : i === 33 ? 1040 : 0,
    verdict: i < 33 ? ('OK' as const) : i === 33 ? ('TLE' as const) : ('pending' as const),
}));

export default function Home() {
    const t = useT();
    const { auth } = usePage().props;
    const user = auth.user;

    if (!user) {
        return (
            <AppLayout>
                <Head title={t('app.tagline')} />
                <div className="grid gap-10 md:grid-cols-[1.1fr_1fr] md:items-center">
                    <div className="grid gap-5">
                        <h1 className="text-3xl font-semibold leading-tight tracking-tight text-balance md:text-4xl">{t('home.guest.title')}</h1>
                        <p className="max-w-prose text-lg text-ink-2">{t('home.guest.body')}</p>
                        <div className="flex flex-wrap gap-3">
                            <Link href="/login" className="inline-flex h-11 items-center rounded-md bg-ink px-5 text-sm font-medium text-bg">
                                {t('home.guest.cta')}
                            </Link>
                            <Link href="/register" className="inline-flex h-11 items-center rounded-md border border-line bg-surface px-5 text-sm font-medium">
                                {t('home.guest.register')}
                            </Link>
                        </div>
                    </div>
                    <Card>
                        <Scale ticks={EXAMPLE} limitMs={1000} caption={t('home.scale.caption')} />
                    </Card>
                </div>
            </AppLayout>
        );
    }

    return (
        <AppLayout>
            <Head title={t('nav.home')} />
            <div className="grid gap-6">
                <h1 className="text-2xl font-semibold tracking-tight">{t('home.user.title', { name: user.name })}</h1>
                {!user.emailVerified && <Notice tone="warn">{t('home.unverified')}</Notice>}
                <p className="text-ink-2">
                    {t('home.user.roles')}: {user.roles.map((r) => t(`roles.${r}`)).join(', ')}
                </p>
                <p className="max-w-prose">{t('home.user.next')}</p>
                <div className="flex flex-wrap gap-3 text-sm">
                    <Link href="/problems" className="underline underline-offset-4">{t('nav.problems')}</Link>
                    <Link href="/submissions" className="underline underline-offset-4">{t('nav.submissions')}</Link>
                    <Link href="/settings/profile" className="underline underline-offset-4">{t('home.user.profile')}</Link>
                    <Link href="/settings/security" className="underline underline-offset-4">{t('home.user.security')}</Link>
                    {user.roles.includes('admin') && (
                        <Link href="/admin/users" className="underline underline-offset-4">{t('home.user.admin')}</Link>
                    )}
                </div>
            </div>
        </AppLayout>
    );
}
