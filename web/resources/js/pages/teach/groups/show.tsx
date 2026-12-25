import { Head, Link, router, useForm } from '@inertiajs/react';
import { FlashNotices } from '@/components/Problems';
import { TeachNav } from '@/components/Teach';
import { Button, Card, Field } from '@/components/ui';
import AppLayout from '@/layouts/AppLayout';
import { useT } from '@/lib/i18n';

export default function Group({ group, members }: { group: { id: string; name: string }; members: { key: number; name: string; email: string }[] }) {
    const t = useT();
    const base = `/teach/groups/${group.id}`;
    const rename = useForm({ name: group.name });
    const add = useForm({ emails: '' });
    return (
        <AppLayout>
            <Head title={group.name} />
            <TeachNav current="groups" />
            <Link href="/teach/groups" className="text-sm text-ink-2 hover:text-ink">← {t('teach.groups')}</Link>
            <h1 className="mb-6 mt-2 text-2xl font-semibold tracking-tight">{group.name}</h1>
            <div className="grid gap-6">
                <FlashNotices />
                <Card className="grid gap-4">
                    <h2 className="text-lg font-semibold">{t('groups.members')} ({members.length})</h2>
                    <form className="grid gap-3" onSubmit={(e) => { e.preventDefault(); add.post(`${base}/members`, { preserveScroll: true, onSuccess: () => { add.reset(); } }); }}>
                        <label className="grid gap-1.5 text-sm font-medium">
                            {t('groups.add_by_email')}
                            <textarea value={add.data.emails} onChange={(e) => { add.setData('emails', e.target.value); }} rows={4} className="rounded-md border border-line bg-bg p-3 font-mono text-sm" />
                        </label>
                        <p className="text-sm text-ink-2">{t('groups.email_hint')}</p>
                        <div><Button type="submit" variant="quiet" busy={add.processing} disabled={add.data.emails.trim() === ''}>{t('groups.add')}</Button></div>
                    </form>
                    {members.length > 0 && (
                        <ul className="divide-y divide-line-2">
                            {members.map((m) => (
                                <li key={m.key} className="flex flex-wrap items-center gap-4 py-2 text-sm">
                                    <span>{m.name}</span>
                                    <span className="font-mono text-ink-2">{m.email}</span>
                                    <Button variant="danger" className="ml-auto h-9" onClick={() => { router.delete(`${base}/members/${String(m.key)}`, { preserveScroll: true }); }}>{t('groups.remove')}</Button>
                                </li>
                            ))}
                        </ul>
                    )}
                </Card>
                <Card className="grid gap-4">
                    <form className="flex flex-wrap items-end gap-3" onSubmit={(e) => { e.preventDefault(); rename.put(base, { preserveScroll: true }); }}>
                        <Field label={t('groups.name')} value={rename.data.name} onChange={(e) => { rename.setData('name', e.target.value); }} maxLength={120} className="min-w-64" />
                        <Button type="submit" variant="quiet" busy={rename.processing}>{t('teach.save')}</Button>
                    </form>
                    <div>
                        <Button variant="danger" onClick={() => { if (window.confirm(t('groups.confirm_delete'))) router.delete(base); }}>{t('groups.delete')}</Button>
                    </div>
                </Card>
            </div>
        </AppLayout>
    );
}
