import { Head, Link, usePage } from '@inertiajs/react';
import type { ReactNode } from 'react';
import AppLayout from '@/layouts/AppLayout';
import { useT } from '@/lib/i18n';

export default function SettingsLayout({ title, children }: { title: string; children: ReactNode }) {
    const t = useT();
    const { url } = usePage();
    const tabs = [
        ['/settings/profile', t('settings.profile')],
        ['/settings/security', t('settings.security')],
    ] as const;
    return (
        <AppLayout>
            <Head title={title} />
            <h1 className="text-2xl font-semibold tracking-tight">{t('settings.title')}</h1>
            <nav className="mt-4 flex gap-6 border-b border-line text-sm" aria-label={t('settings.title')}>
                {tabs.map(([href, label]) => {
                    const active = url.startsWith(href);
                    return (
                        <Link key={href} href={href} aria-current={active ? 'page' : undefined}
                            className={`-mb-px border-b-2 py-2 ${active ? 'border-brass font-medium' : 'border-transparent text-ink-2'}`}>
                            {label}
                        </Link>
                    );
                })}
            </nav>
            <div className="mt-8 grid max-w-xl gap-8">{children}</div>
        </AppLayout>
    );
}
