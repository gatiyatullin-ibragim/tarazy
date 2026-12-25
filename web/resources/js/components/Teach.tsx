import { Link } from '@inertiajs/react';
import { useT } from '@/lib/i18n';

/** Sections of the teacher's area. */
export function TeachNav({ current }: { current: 'problems' | 'contests' | 'groups' }) {
    const t = useT();
    const tabs: [string, string, typeof current][] = [
        ['/teach/problems', t('teach.title'), 'problems'],
        ['/teach/contests', t('teach.contests'), 'contests'],
        ['/teach/groups', t('teach.groups'), 'groups'],
    ];
    return (
        <nav aria-label={t('nav.teach')} className="mb-6 flex flex-wrap gap-4 border-b border-line text-sm">
            {tabs.map(([href, label, key]) => (
                <Link key={key} href={href} aria-current={key === current ? 'page' : undefined}
                    className={`-mb-px border-b-2 pb-2 ${key === current ? 'border-brass font-medium' : 'border-transparent text-ink-2 hover:text-ink'}`}>
                    {label}
                </Link>
            ))}
        </nav>
    );
}
