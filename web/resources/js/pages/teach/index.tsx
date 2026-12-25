import { Head, Link, useForm } from '@inertiajs/react';
import { FlashNotices } from '@/components/Problems';
import { TeachNav } from '@/components/Teach';
import { Button, Card, Field } from '@/components/ui';
import AppLayout from '@/layouts/AppLayout';
import { useT } from '@/lib/i18n';

type Row = { slug: string; title: string; published_version: number | null; draft_version: number | null; updated_at: string | null };

export default function TeachIndex({ problems }: { problems: Row[] }) {
    const t = useT();
    const create = useForm({ slug: '', title: '' });
    const upload = useForm<{ package: File | null }>({ package: null });

    return (
        <AppLayout>
            <Head title={t('teach.title')} />
            <TeachNav current="problems" />
            <div className="grid gap-8">
                <h1 className="text-2xl font-semibold tracking-tight">{t('teach.title')}</h1>
                <FlashNotices />
                <div className="grid gap-6 md:grid-cols-2">
                    <Card>
                        <form
                            className="grid gap-4"
                            onSubmit={(e) => {
                                e.preventDefault();
                                create.post('/teach/problems');
                            }}
                        >
                            <h2 className="text-lg font-semibold">{t('teach.create')}</h2>
                            <Field label={t('teach.problem_title')} value={create.data.title} onChange={(e) => { create.setData('title', e.target.value); }} error={create.errors.title} required maxLength={200} />
                            <Field
                                label={t('teach.slug')}
                                hint={t('teach.slug_hint')}
                                value={create.data.slug}
                                onChange={(e) => { create.setData('slug', e.target.value.toLowerCase()); }}
                                error={create.errors.slug}
                                required
                                pattern="[a-z0-9]+(-[a-z0-9]+)*"
                                maxLength={64}
                                autoCapitalize="off"
                                spellCheck={false}
                            />
                            <div>
                                <Button type="submit" busy={create.processing}>
                                    {t('teach.create_button')}
                                </Button>
                            </div>
                        </form>
                    </Card>
                    <Card>
                        <form
                            className="grid gap-4"
                            onSubmit={(e) => {
                                e.preventDefault();
                                upload.post('/teach/problems/import', { forceFormData: true });
                            }}
                        >
                            <h2 className="text-lg font-semibold">{t('teach.import')}</h2>
                            <p className="text-sm text-ink-2">{t('teach.import_hint')}</p>
                            <label className="grid gap-1.5 text-sm font-medium">
                                {t('teach.package_file')}
                                <input type="file" accept=".zip,application/zip" onChange={(e) => { upload.setData('package', e.target.files?.[0] ?? null); }} className="text-sm" />
                            </label>
                            {upload.errors.package && <p className="text-sm text-wa" role="alert">{upload.errors.package}</p>}
                            <div>
                                <Button type="submit" variant="quiet" busy={upload.processing} disabled={upload.data.package === null}>
                                    {t('teach.import_button')}
                                </Button>
                            </div>
                        </form>
                    </Card>
                </div>
                <section className="grid gap-3">
                    <h2 className="text-lg font-semibold">{t('teach.mine')}</h2>
                    {problems.length === 0 ? (
                        <p className="text-ink-2">{t('teach.none')}</p>
                    ) : (
                        <ul className="divide-y divide-line rounded-lg border border-line bg-surface">
                            {problems.map((p) => (
                                <li key={p.slug} className="flex flex-wrap items-baseline gap-x-6 gap-y-1 px-5 py-4">
                                    <Link href={`/teach/problems/${p.slug}`} className="font-medium underline-offset-4 hover:underline">
                                        {p.title}
                                    </Link>
                                    <span className="font-mono text-sm text-ink-2">{p.slug}</span>
                                    <span className="ml-auto text-sm text-ink-2">
                                        {p.published_version !== null ? t('teach.published_v', { n: p.published_version }) : t('teach.unpublished')}
                                        {p.draft_version !== null && ` · ${t('teach.draft_v', { n: p.draft_version })}`}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    )}
                </section>
            </div>
        </AppLayout>
    );
}
