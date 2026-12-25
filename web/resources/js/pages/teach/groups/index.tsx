import { Head, Link, useForm } from '@inertiajs/react';
import { FlashNotices } from '@/components/Problems';
import { TeachNav } from '@/components/Teach';
import { Button, Card, Field } from '@/components/ui';
import AppLayout from '@/layouts/AppLayout';
import { useT } from '@/lib/i18n';

export default function Groups({ groups }: { groups: { id: string; name: string; size: number }[] }) {
    const t = useT();
    const form = useForm({ name: '' });
    return (
        <AppLayout>
            <Head title={t('teach.groups')} />
            <TeachNav current="groups" />
            <h1 className="mb-6 text-2xl font-semibold tracking-tight">{t('teach.groups')}</h1>
            <div className="grid gap-6">
                <FlashNotices />
                {groups.length > 0 && (
                    <ul className="divide-y divide-line-2 rounded-lg border border-line bg-surface">
                        {groups.map((g) => (
                            <li key={g.id} className="flex items-center gap-4 px-4 py-3">
                                <Link href={`/teach/groups/${g.id}`} className="font-medium underline-offset-4 hover:underline">{g.name}</Link>
                                <span className="num ml-auto font-mono text-sm text-ink-2">{t('groups.size', { n: g.size })}</span>
                            </li>
                        ))}
                    </ul>
                )}
                <Card>
                    <form className="flex flex-wrap items-end gap-3" onSubmit={(e) => { e.preventDefault(); form.post('/teach/groups'); }}>
                        <Field label={t('groups.new')} value={form.data.name} onChange={(e) => { form.setData('name', e.target.value); }} maxLength={120} error={form.errors.name} className="min-w-64" />
                        <Button type="submit" busy={form.processing} disabled={form.data.name.trim() === ''}>{t('groups.create')}</Button>
                    </form>
                </Card>
            </div>
        </AppLayout>
    );
}
