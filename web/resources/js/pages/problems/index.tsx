import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { Difficulty } from '@/components/Difficulty';
import { Button } from '@/components/ui';
import AppLayout from '@/layouts/AppLayout';
import { useT, useTopic } from '@/lib/i18n';

type Row = {
    slug: string;
    title: string;
    topics: string[];
    difficulty: number;
    cpu_ms: number;
    memory_kib: number;
    status: 'solved' | 'tried' | null;
};
type Filters = { q: string; topic: string; difficulty: number | null; status: string };

const select = 'h-11 rounded-md border border-line bg-surface px-3 text-base';

export default function ProblemsIndex({ problems, topics, filters }: { problems: Row[]; topics: string[]; filters: Filters }) {
    const t = useT();
    const topic_ = useTopic();
    const [q, setQ] = useState(filters.q);
    const apply = (next: Partial<Filters>) => {
        const f = { ...filters, q, ...next };
        const query: Record<string, string> = {};
        if (f.q) query.q = f.q;
        if (f.topic) query.topic = f.topic;
        if (f.difficulty) query.difficulty = String(f.difficulty);
        if (f.status) query.status = f.status;
        router.get('/problems', query, { preserveState: true, replace: true });
    };

    return (
        <AppLayout>
            <Head title={t('problems.title')} />
            <h1 className="mb-6 text-2xl font-semibold tracking-tight">{t('problems.title')}</h1>
            <form
                role="search"
                className="mb-6 flex flex-wrap items-end gap-3"
                onSubmit={(e) => {
                    e.preventDefault();
                    apply({});
                }}
            >
                <label className="grid gap-1.5 text-sm font-medium">
                    {t('problems.search')}
                    <input type="search" value={q} onChange={(e) => { setQ(e.target.value); }} className={`${select} w-64`} />
                </label>
                <label className="grid gap-1.5 text-sm font-medium">
                    {t('problems.topic')}
                    <select value={filters.topic} onChange={(e) => { apply({ topic: e.target.value }); }} className={select}>
                        <option value="">{t('problems.any')}</option>
                        {topics.map((topic) => (
                            <option key={topic} value={topic}>
                                {topic_(topic)}
                            </option>
                        ))}
                    </select>
                </label>
                <label className="grid gap-1.5 text-sm font-medium">
                    {t('problems.difficulty')}
                    <select value={filters.difficulty ?? ''} onChange={(e) => { apply({ difficulty: e.target.value ? Number(e.target.value) : null }); }} className={select}>
                        <option value="">{t('problems.any')}</option>
                        {[1, 2, 3, 4, 5].map((d) => (
                            <option key={d} value={d}>
                                {d}
                            </option>
                        ))}
                    </select>
                </label>
                <label className="grid gap-1.5 text-sm font-medium">
                    {t('problems.status')}
                    <select value={filters.status} onChange={(e) => { apply({ status: e.target.value }); }} className={select}>
                        <option value="">{t('problems.any')}</option>
                        <option value="solved">{t('problems.solved')}</option>
                        <option value="unsolved">{t('problems.unsolved')}</option>
                    </select>
                </label>
                <Button type="submit" variant="quiet">
                    {t('problems.find')}
                </Button>
            </form>
            {problems.length === 0 ? (
                <p className="text-ink-2">{t('problems.empty')}</p>
            ) : (
                <ul className="divide-y divide-line rounded-lg border border-line bg-surface">
                    {problems.map((p) => (
                        <li key={p.slug} className="flex flex-wrap items-center gap-x-6 gap-y-2 px-5 py-4">
                            <span className="w-20 text-sm">
                                {p.status === 'solved' && <span className="font-medium text-ok">✓ {t('problems.solved')}</span>}
                                {p.status === 'tried' && <span className="text-ink-2">{t('problems.tried')}</span>}
                            </span>
                            <Link href={`/problems/${p.slug}`} className="font-medium underline-offset-4 hover:underline">
                                {p.title}
                            </Link>
                            <span className="flex flex-wrap gap-1.5">
                                {p.topics.map((topic) => (
                                    <span key={topic} className="rounded border border-line px-1.5 py-0.5 text-xs text-ink-2">
                                        {topic_(topic)}
                                    </span>
                                ))}
                            </span>
                            <span className="ml-auto flex items-center gap-4">
                                <Difficulty level={p.difficulty} />
                                <span className="num font-mono text-sm text-ink-2">
                                    {t('problems.limits', { ms: p.cpu_ms, mib: Math.round(p.memory_kib / 1024) })}
                                </span>
                            </span>
                        </li>
                    ))}
                </ul>
            )}
        </AppLayout>
    );
}
