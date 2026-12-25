import { Link, router, usePage } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { useState } from 'react';
import { Notice } from '@/components/ui';
import { useT } from '@/lib/i18n';
import { applyTheme, currentTheme, type Theme } from '@/lib/theme';

function LocaleSwitch() {
    const { locale, locales } = usePage().props;
    const t = useT();
    return (
        <label className="flex items-center gap-2 text-sm">
            <span className="sr-only">{t('nav.language')}</span>
            <select
                value={locale}
                onChange={(e) => {
                    router.post('/locale', { locale: e.target.value }, { preserveScroll: true });
                }}
                className="h-9 rounded-md border border-line bg-surface px-2 text-sm"
            >
                {locales.map((l) => (
                    <option key={l} value={l}>
                        {t(`lang.${l}`)}
                    </option>
                ))}
            </select>
        </label>
    );
}

function ThemeSwitch() {
    const t = useT();
    const [theme, setTheme] = useState<Theme>(currentTheme);
    const next: Record<Theme, Theme> = { system: 'light', light: 'dark', dark: 'system' };
    const label = t(`theme.${theme}`);
    return (
        <button
            type="button"
            className="h-9 rounded-md border border-line px-2 font-mono text-xs uppercase tracking-wide text-ink-2"
            aria-label={`${t('theme.label')}: ${label}`}
            onClick={() => {
                const n = next[theme];
                applyTheme(n);
                setTheme(n);
            }}
        >
            {label}
        </button>
    );
}

/**
 * Fortify reports outcomes as status codes; they are shown as sentences in the current language.
 * `null` means the page itself already says it (the 2FA setup card shows its own instructions).
 */
const STATUS_KEYS: Record<string, string | null> = {
    'verification-link-sent': 'auth.verify.sent',
    'profile-information-updated': 'settings.saved',
    'password-updated': 'settings.saved',
    'two-factor-authentication-enabled': null,
    'two-factor-authentication-confirmed': 'settings.2fa.enabled',
    'two-factor-authentication-disabled': 'settings.2fa.disabled',
    'recovery-codes-generated': 'settings.saved',
};

export default function AppLayout({ children, narrow = false }: { children: ReactNode; narrow?: boolean }) {
    const { auth, flash } = usePage().props;
    const t = useT();
    const user = auth.user;
    const statusKey = flash.status === null ? null : (STATUS_KEYS[flash.status] ?? flash.status);
    return (
        <div className="min-h-dvh">
            <a href="#main" className="sr-only focus:not-sr-only focus:absolute focus:left-4 focus:top-4 focus:z-10 focus:rounded-md focus:bg-surface focus:px-3 focus:py-2">
                {t('nav.skip')}
            </a>
            <header className="border-b border-line bg-surface">
                <nav className="mx-auto flex max-w-5xl flex-wrap items-center gap-x-6 gap-y-2 px-4 py-3">
                    <Link href="/" className="flex items-baseline gap-2 text-lg font-semibold tracking-tight">
                        <span aria-hidden className="inline-block h-4 w-[3px] translate-y-0.5 bg-brass" />
                        Tarazy
                    </Link>
                    <div className="ml-auto flex flex-wrap items-center gap-3 text-sm">
                        {user ? (
                            <>
                                <Link href="/problems">{t('nav.problems')}</Link>
                                <Link href="/contests">{t('nav.contests')}</Link>
                                <Link href="/submissions">{t('nav.submissions')}</Link>
                                {(user.roles.includes('teacher') || user.roles.includes('admin')) && <Link href="/teach/problems">{t('nav.teach')}</Link>}
                                {user.roles.includes('admin') && <Link href="/admin/users">{t('nav.admin')}</Link>}
                                <Link href="/settings/profile">{t('nav.settings')}</Link>
                                <Link href="/logout" method="post" as="button" className="text-ink-2 hover:text-ink">
                                    {t('nav.logout')}
                                </Link>
                            </>
                        ) : (
                            <>
                                <Link href="/login">{t('nav.login')}</Link>
                                <Link href="/register">{t('nav.register')}</Link>
                            </>
                        )}
                        <LocaleSwitch />
                        <ThemeSwitch />
                    </div>
                </nav>
            </header>
            <main id="main" className={`relative mx-auto px-4 py-10 ${narrow ? 'max-w-md' : 'max-w-5xl'}`}>
                {statusKey && (
                    <div className="mb-6">
                        <Notice tone="ok">{t(statusKey)}</Notice>
                    </div>
                )}
                {children}
            </main>
        </div>
    );
}
