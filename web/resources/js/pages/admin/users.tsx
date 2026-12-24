import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { Button, Notice } from '@/components/ui';
import AppLayout from '@/layouts/AppLayout';
import { useT } from '@/lib/i18n';
import type { RoleName } from '@/types/global';

type Row = { id: string; name: string; email: string; verified: boolean; roles: RoleName[] };

function GrantRole({ user, allRoles }: { user: Row; allRoles: RoleName[] }) {
    const t = useT();
    const missing = allRoles.filter((r) => !user.roles.includes(r));
    const [role, setRole] = useState<RoleName | ''>('');
    if (missing.length === 0) return null;
    return (
        <form className="flex gap-2" onSubmit={(e) => {
            e.preventDefault();
            if (role) router.post(`/admin/users/${user.id}/roles`, { role }, { preserveScroll: true, onSuccess: () => { setRole(''); } });
        }}>
            <label className="sr-only" htmlFor={`grant-${user.id}`}>{t('admin.users.grant')}</label>
            <select id={`grant-${user.id}`} value={role} onChange={(e) => { setRole(e.target.value as RoleName | ''); }}
                className="h-9 rounded-md border border-line bg-surface px-2 text-sm">
                <option value="">{t('admin.users.grant')}</option>
                {missing.map((r) => <option key={r} value={r}>{t(`roles.${r}`)}</option>)}
            </select>
            <Button type="submit" variant="quiet" className="h-9" disabled={!role}>+</Button>
        </form>
    );
}

export default function Users({ q, users, next, prev, allRoles }: { q: string; users: Row[]; next: string | null; prev: string | null; allRoles: RoleName[] }) {
    const t = useT();
    const { errors } = usePage().props;
    const search = useForm({ q });
    return (
        <AppLayout>
            <Head title={t('admin.users.title')} />
            <h1 className="text-2xl font-semibold tracking-tight">{t('admin.users.title')}</h1>
            <p className="mt-2 text-sm text-ink-2">{t('admin.users.audited')}</p>
            {errors.role && <div className="mt-4"><Notice tone="warn">{errors.role}</Notice></div>}
            <form role="search" className="mt-6 flex max-w-md gap-2" onSubmit={(e) => { e.preventDefault(); search.get('/admin/users', { preserveState: true }); }}>
                <label htmlFor="q" className="sr-only">{t('admin.users.search')}</label>
                <input id="q" type="search" value={search.data.q} onChange={(e) => { search.setData('q', e.target.value); }}
                    placeholder={t('admin.users.search')} className="h-11 flex-1 rounded-md border border-line bg-surface px-3" />
                <Button type="submit" variant="quiet">{t('admin.users.search_submit')}</Button>
            </form>
            <div className="relative mt-6 overflow-x-auto rounded-lg border border-line bg-surface">
                <table className="w-full text-left text-sm">
                    <thead className="border-b border-line text-ink-2">
                        <tr>
                            <th scope="col" className="px-4 py-3 font-medium">{t('admin.users.name')}</th>
                            <th scope="col" className="px-4 py-3 font-medium">{t('admin.users.email')}</th>
                            <th scope="col" className="px-4 py-3 font-medium">{t('admin.users.roles')}</th>
                            <th scope="col" className="px-4 py-3"><span className="sr-only">{t('admin.users.grant')}</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        {users.length === 0 && (
                            <tr><td colSpan={4} className="px-4 py-8 text-center text-ink-2">{t('admin.users.empty')}</td></tr>
                        )}
                        {users.map((u) => (
                            <tr key={u.id} className="border-b border-line-2 last:border-0">
                                <td className="px-4 py-3">{u.name}</td>
                                <td className="px-4 py-3">
                                    {u.email}
                                    {!u.verified && <span className="ml-2 text-xs text-ink-2">({t('admin.users.unverified')})</span>}
                                </td>
                                <td className="px-4 py-3">
                                    <ul className="flex flex-wrap gap-1.5">
                                        {u.roles.map((r) => (
                                            <li key={r} className="inline-flex items-center gap-1 rounded border border-line px-2 py-0.5">
                                                {t(`roles.${r}`)}
                                                <button type="button" className="text-ink-2 hover:text-wa" aria-label={t('admin.users.revoke', { role: t(`roles.${r}`) })}
                                                    onClick={() => {
                                                        if (window.confirm(t('admin.users.revoke_confirm', { role: t(`roles.${r}`), name: u.name }))) {
                                                            router.delete(`/admin/users/${u.id}/roles/${r}`, { preserveScroll: true });
                                                        }
                                                    }}>
                                                    ×
                                                </button>
                                            </li>
                                        ))}
                                    </ul>
                                </td>
                                <td className="px-4 py-3"><GrantRole user={u} allRoles={allRoles} /></td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
            <nav className="mt-4 flex gap-4 text-sm">
                {prev && <Link href={prev} preserveScroll>{t('admin.users.prev')}</Link>}
                {next && <Link href={next} preserveScroll>{t('admin.users.next')}</Link>}
            </nav>
        </AppLayout>
    );
}
