import { Head, Link, router, useForm } from '@inertiajs/react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { FlashNotices } from '@/components/Problems';
import { Statement } from '@/components/Statement';
import { Button, Card, Field } from '@/components/ui';
import { VerdictBadge } from '@/components/VerdictBadge';
import AppLayout from '@/layouts/AppLayout';
import { postJson } from '@/lib/http';
import { useT } from '@/lib/i18n';
import { getJson } from '@/lib/json';

type Test = { ordinal: number; input_bytes: number; answer_bytes: number; is_sample: boolean; input_sha256: string };
type Subtask = { number: number; title: string; points: number; tests: string };
type Solution = { name: string; language: string; expected: string; source: string };
type Version = {
    number: number;
    is_draft: boolean;
    title: string;
    statement_md: string;
    statement_html: string;
    cpu_ms: number;
    wall_ms: number;
    memory_kib: number;
    output_kib: number;
    checker: string;
    float_epsilon: number | null;
    checker_source: string | null;
    validator_language: string | null;
    validator_source: string | null;
    tests: Test[];
    subtasks: Subtask[];
    solutions: Solution[];
    lint: string[];
};
type Problem = { slug: string; public_id: string; topics: string[]; difficulty: number; listed: boolean; published_version: number | null };
type Language = { id: string; name: string };
type CheckItem = { submission: string; kind: string; role: string; language: string; expected: string; status: string; verdict: string | null; passed: boolean | null };
type Check = { id: string; status: 'running' | 'passed' | 'failed'; fingerprint: string; created_at: string; finished_at: string | null; items: CheckItem[] };
type CheckState = { check: Check | null; fingerprint: string; lint: string[] };

const EXPECTED = ['OK', 'WA', 'TLE', 'MLE', 'RE', 'CE', 'OLE', 'FAIL'];
const input = 'h-11 rounded-md border border-line bg-surface px-3 text-base';
const code = 'rounded-md border border-line bg-bg p-3 font-mono text-sm leading-relaxed text-ink outline-none focus-visible:border-focus';

function Section({ title, children }: { title: string; children: React.ReactNode }) {
    return (
        <Card className="grid gap-4">
            <h2 className="text-lg font-semibold">{title}</h2>
            {children}
        </Card>
    );
}

export default function TeachEdit({ problem, version, languages }: { problem: Problem; version: Version; languages: Language[] }) {
    const t = useT();
    const base = `/teach/problems/${problem.slug}`;
    const readOnly = !version.is_draft;

    return (
        <AppLayout>
            <Head title={`${version.title} · ${t('teach.title')}`} />
            <div className="grid gap-6">
                <header className="grid gap-2">
                    <Link href="/teach/problems" className="text-sm text-ink-2 underline-offset-4 hover:underline">
                        ← {t('teach.title')}
                    </Link>
                    <h1 className="text-2xl font-semibold tracking-tight">{version.title}</h1>
                    <p className="flex flex-wrap items-center gap-x-4 gap-y-2 text-sm text-ink-2">
                        <span className="font-mono">{problem.slug}</span>
                        <span>{version.is_draft ? t('teach.draft_v', { n: version.number }) : t('teach.published_v', { n: version.number })}</span>
                        {problem.published_version !== null && (
                            <Link href={`/problems/${problem.slug}`} className="underline underline-offset-4">
                                {t('teach.open_public', { n: problem.published_version })}
                            </Link>
                        )}
                        {readOnly && (
                            <Button variant="quiet" onClick={() => { router.post(`${base}/draft`); }}>
                                {t('teach.new_version')}
                            </Button>
                        )}
                        {version.is_draft && version.number > 1 && (
                            <Button
                                variant="danger"
                                onClick={() => {
                                    if (window.confirm(t('teach.discard_confirm'))) router.delete(`${base}/draft`);
                                }}
                            >
                                {t('teach.discard')}
                            </Button>
                        )}
                    </p>
                    {readOnly && <p className="text-sm">{t('teach.read_only')}</p>}
                </header>
                <FlashNotices />
                <General base={base} version={version} languages={languages} readOnly={readOnly} />
                {/* Keys reset local form state when a save brings new props (Inertia keeps the component). */}
                <Tests key={version.tests.map((x) => `${x.ordinal}${x.is_sample ? 's' : ''}`).join()} base={base} version={version} readOnly={readOnly} />
                <Subtasks key={JSON.stringify(version.subtasks)} base={base} version={version} readOnly={readOnly} />
                <Solutions base={base} version={version} languages={languages} readOnly={readOnly} />
                <Catalogue key={`${problem.topics.join()}:${String(problem.difficulty)}:${String(problem.listed)}`} base={base} problem={problem} />
                {version.is_draft && <CheckAndPublish base={base} version={version} />}
            </div>
        </AppLayout>
    );
}

function General({ base, version, languages, readOnly }: { base: string; version: Version; languages: Language[]; readOnly: boolean }) {
    const t = useT();
    const form = useForm({
        title: version.title,
        statement_md: version.statement_md,
        cpu_ms: version.cpu_ms,
        wall_ms: version.wall_ms,
        memory_kib: version.memory_kib,
        output_kib: version.output_kib,
        checker: version.checker,
        float_epsilon: version.float_epsilon ?? 0.000001,
        checker_source: version.checker_source ?? '',
        validator_language: version.validator_language ?? languages[0]?.id ?? '',
        validator_source: version.validator_source ?? '',
    });
    const [preview, setPreview] = useState(version.statement_html);
    const timer = useRef<number | undefined>(undefined);
    const onStatement = (value: string) => {
        form.setData('statement_md', value);
        window.clearTimeout(timer.current);
        timer.current = window.setTimeout(() => {
            postJson<{ html: string }>('/teach/problems/preview', { markdown: value })
                .then((r) => { setPreview(r.html); })
                .catch(() => { setPreview(''); });
        }, 400);
    };
    const e = form.errors;

    return (
        <form
            className="grid gap-6"
            onSubmit={(ev) => {
                ev.preventDefault();
                form.transform((d) => ({
                    ...d,
                    float_epsilon: d.checker === 'float' ? d.float_epsilon : null,
                    checker_source: d.checker === 'custom' ? d.checker_source : null,
                    validator_source: d.validator_source === '' ? null : d.validator_source,
                    validator_language: d.validator_source === '' ? null : d.validator_language,
                }));
                form.put(base, { preserveScroll: true });
            }}
        >
            <fieldset disabled={readOnly} className="grid gap-6">
                <Section title={t('teach.statement')}>
                    <Field label={t('teach.problem_title')} value={form.data.title} onChange={(ev) => { form.setData('title', ev.target.value); }} error={e.title} required maxLength={200} />
                    <div className="grid gap-4 lg:grid-cols-2">
                        <label className="grid gap-1.5 text-sm font-medium">
                            {t('teach.markdown')}
                            <textarea value={form.data.statement_md} onChange={(ev) => { onStatement(ev.target.value); }} rows={22} spellCheck className={code} aria-invalid={e.statement_md ? true : undefined} />
                            <span className="font-normal text-ink-2">{t('teach.markdown_hint')}</span>
                        </label>
                        <div className="grid content-start gap-1.5">
                            <span className="text-sm font-medium">{t('teach.preview')}</span>
                            <div className="rounded-md border border-line p-4">
                                <Statement html={preview} />
                            </div>
                        </div>
                    </div>
                    {e.statement_md && <p className="text-sm text-wa" role="alert">{e.statement_md}</p>}
                </Section>
                <Section title={t('teach.limits')}>
                    <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                        <Field label={t('teach.cpu_ms')} type="number" min={100} max={20000} value={form.data.cpu_ms} onChange={(ev) => { form.setData('cpu_ms', Number(ev.target.value)); }} error={e.cpu_ms} />
                        <Field label={t('teach.wall_ms')} type="number" min={100} max={60000} value={form.data.wall_ms} onChange={(ev) => { form.setData('wall_ms', Number(ev.target.value)); }} error={e.wall_ms} />
                        <Field label={t('teach.memory_mib')} type="number" min={16} max={2048} value={Math.round(form.data.memory_kib / 1024)} onChange={(ev) => { form.setData('memory_kib', Number(ev.target.value) * 1024); }} error={e.memory_kib} />
                        <Field label={t('teach.output_kib')} type="number" min={1} max={262144} value={form.data.output_kib} onChange={(ev) => { form.setData('output_kib', Number(ev.target.value)); }} error={e.output_kib} />
                    </div>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <label className="grid gap-1.5 text-sm font-medium">
                            {t('teach.checker')}
                            <select value={form.data.checker} onChange={(ev) => { form.setData('checker', ev.target.value); }} className={input}>
                                {['tokens', 'exact', 'float', 'custom'].map((c) => (
                                    <option key={c} value={c}>
                                        {t(`checker.${c}`)}
                                    </option>
                                ))}
                            </select>
                        </label>
                        {form.data.checker === 'float' && (
                            <Field label={t('teach.epsilon')} type="number" step="any" min={0} max={1} value={form.data.float_epsilon} onChange={(ev) => { form.setData('float_epsilon', Number(ev.target.value)); }} error={e.float_epsilon} />
                        )}
                    </div>
                    {form.data.checker === 'custom' && (
                        <label className="grid gap-1.5 text-sm font-medium">
                            {t('teach.checker_source')}
                            <textarea value={form.data.checker_source} onChange={(ev) => { form.setData('checker_source', ev.target.value); }} rows={14} spellCheck={false} className={code} aria-invalid={e.checker_source ? true : undefined} />
                            <span className="font-normal text-ink-2">{t('teach.checker_hint')}</span>
                            {e.checker_source && <span className="text-wa" role="alert">{e.checker_source}</span>}
                        </label>
                    )}
                </Section>
                <Section title={t('teach.validator')}>
                    <p className="text-sm text-ink-2">{t('teach.validator_hint')}</p>
                    <label className="grid max-w-xs gap-1.5 text-sm font-medium">
                        {t('submit.programming_language')}
                        <select value={form.data.validator_language} onChange={(ev) => { form.setData('validator_language', ev.target.value); }} className={input}>
                            {languages.map((l) => (
                                <option key={l.id} value={l.id}>
                                    {l.name}
                                </option>
                            ))}
                        </select>
                    </label>
                    <label className="grid gap-1.5 text-sm font-medium">
                        {t('teach.validator_source')}
                        <textarea value={form.data.validator_source} onChange={(ev) => { form.setData('validator_source', ev.target.value); }} rows={12} spellCheck={false} className={code} />
                        {e.validator_source && <span className="text-wa" role="alert">{e.validator_source}</span>}
                    </label>
                </Section>
                {!readOnly && (
                    <div>
                        <Button type="submit" busy={form.processing}>
                            {t('teach.save')}
                        </Button>
                    </div>
                )}
            </fieldset>
        </form>
    );
}

function Tests({ base, version, readOnly }: { base: string; version: Version; readOnly: boolean }) {
    const t = useT();
    const upload = useForm<{ tests: File | null }>({ tests: null });
    const add = useForm({ input: '', answer: '', sample: false });
    const [samples, setSamples] = useState(() => version.tests.filter((x) => x.is_sample).map((x) => x.ordinal));

    return (
        <Section title={t('teach.tests', { n: version.tests.length })}>
            {version.tests.length > 0 && (
                <div className="overflow-x-auto">
                    <table className="w-full text-sm">
                        <thead className="text-left text-ink-2">
                            <tr>
                                <th className="py-1 pr-4 font-medium">№</th>
                                <th className="py-1 pr-4 font-medium">{t('teach.input_bytes')}</th>
                                <th className="py-1 pr-4 font-medium">{t('teach.answer_bytes')}</th>
                                <th className="py-1 pr-4 font-medium">{t('teach.sample')}</th>
                                <th className="py-1 font-medium">SHA-256</th>
                            </tr>
                        </thead>
                        <tbody className="num font-mono">
                            {version.tests.map((x) => (
                                <tr key={x.ordinal} className="border-t border-line-2">
                                    <td className="py-1 pr-4">{x.ordinal}</td>
                                    <td className="py-1 pr-4">{x.input_bytes}</td>
                                    <td className="py-1 pr-4">{x.answer_bytes}</td>
                                    <td className="py-1 pr-4">
                                        <input
                                            type="checkbox"
                                            aria-label={t('teach.sample_n', { n: x.ordinal })}
                                            disabled={readOnly}
                                            checked={samples.includes(x.ordinal)}
                                            onChange={(ev) => { setSamples(ev.target.checked ? [...samples, x.ordinal].sort((a, b) => a - b) : samples.filter((s) => s !== x.ordinal)); }}
                                        />
                                    </td>
                                    <td className="py-1 text-ink-2">{x.input_sha256.slice(0, 12)}…</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
            {!readOnly && (
                <>
                    {version.tests.length > 0 && (
                        <div>
                            <Button variant="quiet" onClick={() => { router.put(`${base}/samples`, { samples }, { preserveScroll: true }); }}>
                                {t('teach.save_samples')}
                            </Button>
                        </div>
                    )}
                    <form
                        className="grid gap-3 border-t border-line-2 pt-4"
                        onSubmit={(ev) => {
                            ev.preventDefault();
                            upload.post(`${base}/tests`, { forceFormData: true, preserveScroll: true, onSuccess: () => { upload.reset(); } });
                        }}
                    >
                        <label className="grid gap-1.5 text-sm font-medium">
                            {t('teach.tests_zip')}
                            <input type="file" accept=".zip,application/zip" onChange={(ev) => { upload.setData('tests', ev.target.files?.[0] ?? null); }} className="text-sm" />
                            <span className="font-normal text-ink-2">{t('teach.tests_zip_hint')}</span>
                        </label>
                        {upload.errors.tests && <p className="text-sm text-wa" role="alert">{upload.errors.tests}</p>}
                        <div>
                            <Button type="submit" variant="quiet" busy={upload.processing} disabled={upload.data.tests === null}>
                                {t('teach.replace_tests')}
                            </Button>
                        </div>
                    </form>
                    <form
                        className="grid gap-3 border-t border-line-2 pt-4"
                        onSubmit={(ev) => {
                            ev.preventDefault();
                            add.post(`${base}/tests/add`, { preserveScroll: true, onSuccess: () => { add.reset(); } });
                        }}
                    >
                        <h3 className="font-medium">{t('teach.add_test')}</h3>
                        <div className="grid gap-3 md:grid-cols-2">
                            <label className="grid gap-1.5 text-sm font-medium">
                                {t('problems.input')}
                                <textarea value={add.data.input} onChange={(ev) => { add.setData('input', ev.target.value); }} rows={5} spellCheck={false} className={code} />
                            </label>
                            <label className="grid gap-1.5 text-sm font-medium">
                                {t('problems.answer')}
                                <textarea value={add.data.answer} onChange={(ev) => { add.setData('answer', ev.target.value); }} rows={5} spellCheck={false} className={code} />
                            </label>
                        </div>
                        <label className="flex items-center gap-2 text-sm">
                            <input type="checkbox" checked={add.data.sample} onChange={(ev) => { add.setData('sample', ev.target.checked); }} />
                            {t('teach.show_as_sample')}
                        </label>
                        <div>
                            <Button type="submit" variant="quiet" busy={add.processing}>
                                {t('teach.add_test_button')}
                            </Button>
                        </div>
                    </form>
                </>
            )}
        </Section>
    );
}

function Subtasks({ base, version, readOnly }: { base: string; version: Version; readOnly: boolean }) {
    const t = useT();
    const [rows, setRows] = useState(version.subtasks.map((s) => ({ title: s.title, points: s.points, tests: s.tests })));
    const total = rows.reduce((a, r) => a + (Number.isFinite(r.points) ? r.points : 0), 0);
    const update = (i: number, patch: Partial<(typeof rows)[number]>) => { setRows(rows.map((r, j) => (j === i ? { ...r, ...patch } : r))); };

    return (
        <Section title={t('teach.subtasks')}>
            <p className="text-sm text-ink-2">{t('teach.subtasks_hint')}</p>
            {rows.map((r, i) => (
                <fieldset key={i} disabled={readOnly} className="grid items-end gap-3 sm:grid-cols-[1fr_8rem_12rem_auto]">
                    <Field label={t('teach.subtask_title', { n: i + 1 })} value={r.title} onChange={(ev) => { update(i, { title: ev.target.value }); }} maxLength={200} />
                    <Field label={t('teach.points')} type="number" min={0} max={100} value={r.points} onChange={(ev) => { update(i, { points: Number(ev.target.value) }); }} />
                    <Field label={t('teach.subtask_tests')} value={r.tests} onChange={(ev) => { update(i, { tests: ev.target.value.replace(/\s+/g, '') }); }} placeholder="1-5,7" />
                    {!readOnly && (
                        <Button variant="quiet" onClick={() => { setRows(rows.filter((_, j) => j !== i)); }}>
                            {t('teach.remove')}
                        </Button>
                    )}
                </fieldset>
            ))}
            {rows.length > 0 && <p className={`text-sm ${total === 100 ? 'text-ink-2' : 'text-wa'}`}>{t('teach.points_total', { n: total })}</p>}
            {!readOnly && (
                <div className="flex flex-wrap gap-3">
                    <Button variant="quiet" onClick={() => { setRows([...rows, { title: '', points: 0, tests: '' }]); }}>
                        {t('teach.add_subtask')}
                    </Button>
                    <Button onClick={() => { router.put(`${base}/subtasks`, { subtasks: rows }, { preserveScroll: true }); }}>{t('teach.save_subtasks')}</Button>
                </div>
            )}
        </Section>
    );
}

function Solutions({ base, version, languages, readOnly }: { base: string; version: Version; languages: Language[]; readOnly: boolean }) {
    const t = useT();
    const form = useForm({ name: '', language: languages[0]?.id ?? '', expected: 'OK', source: '' });

    return (
        <Section title={t('teach.solutions')}>
            <p className="text-sm text-ink-2">{t('teach.solutions_hint')}</p>
            {version.solutions.length > 0 && (
                <ul className="divide-y divide-line-2">
                    {version.solutions.map((s) => (
                        <li key={s.name} className="grid gap-2 py-3">
                            <div className="flex flex-wrap items-center gap-x-4 gap-y-1">
                                <span className="font-mono font-medium">{s.name}</span>
                                <span className="text-sm text-ink-2">{languages.find((l) => l.id === s.language)?.name ?? s.language}</span>
                                <span className="text-sm">{t('teach.expected_v', { v: s.expected })}</span>
                                {!readOnly && (
                                    <span className="ml-auto flex gap-2">
                                        <Button variant="quiet" onClick={() => { form.setData({ name: s.name, language: s.language, expected: s.expected, source: s.source }); }}>
                                            {t('teach.edit')}
                                        </Button>
                                        <Button variant="danger" onClick={() => { router.delete(`${base}/solutions/${encodeURIComponent(s.name)}`, { preserveScroll: true }); }}>
                                            {t('teach.remove')}
                                        </Button>
                                    </span>
                                )}
                            </div>
                        </li>
                    ))}
                </ul>
            )}
            {!readOnly && (
                <form
                    className="grid gap-3 border-t border-line-2 pt-4"
                    onSubmit={(ev) => {
                        ev.preventDefault();
                        form.post(`${base}/solutions`, { preserveScroll: true, onSuccess: () => { form.reset(); } });
                    }}
                >
                    <h3 className="font-medium">{t('teach.add_solution')}</h3>
                    <div className="grid gap-3 sm:grid-cols-3">
                        <Field label={t('teach.solution_name')} value={form.data.name} onChange={(ev) => { form.setData('name', ev.target.value); }} error={form.errors.name} placeholder="main.cpp" required />
                        <label className="grid gap-1.5 text-sm font-medium">
                            {t('submit.programming_language')}
                            <select value={form.data.language} onChange={(ev) => { form.setData('language', ev.target.value); }} className={input}>
                                {languages.map((l) => (
                                    <option key={l.id} value={l.id}>
                                        {l.name}
                                    </option>
                                ))}
                            </select>
                        </label>
                        <label className="grid gap-1.5 text-sm font-medium">
                            {t('teach.expected')}
                            <select value={form.data.expected} onChange={(ev) => { form.setData('expected', ev.target.value); }} className={input}>
                                {EXPECTED.map((v) => (
                                    <option key={v} value={v}>
                                        {v === 'FAIL' ? t('teach.expected_fail') : `${v} · ${t(`verdict.${v}`)}`}
                                    </option>
                                ))}
                            </select>
                        </label>
                    </div>
                    <label className="grid gap-1.5 text-sm font-medium">
                        {t('submit.source')}
                        <textarea value={form.data.source} onChange={(ev) => { form.setData('source', ev.target.value); }} rows={12} spellCheck={false} className={code} aria-invalid={form.errors.source ? true : undefined} />
                        {form.errors.source && <span className="text-wa" role="alert">{form.errors.source}</span>}
                    </label>
                    <div>
                        <Button type="submit" variant="quiet" busy={form.processing}>
                            {t('teach.save_solution')}
                        </Button>
                    </div>
                </form>
            )}
        </Section>
    );
}

function Catalogue({ base, problem }: { base: string; problem: Problem }) {
    const t = useT();
    const [topics, setTopics] = useState(problem.topics.join(', '));
    const [difficulty, setDifficulty] = useState(problem.difficulty);
    const [listed, setListed] = useState(problem.listed);
    return (
        <Section title={t('teach.catalogue')}>
            <div className="grid gap-4 sm:grid-cols-[1fr_12rem]">
                <Field label={t('teach.topics')} hint={t('teach.topics_hint')} value={topics} onChange={(ev) => { setTopics(ev.target.value); }} />
                <label className="grid content-start gap-1.5 text-sm font-medium">
                    {t('problems.difficulty')}
                    <select value={difficulty} onChange={(ev) => { setDifficulty(Number(ev.target.value)); }} className={input}>
                        {[1, 2, 3, 4, 5].map((d) => (
                            <option key={d} value={d}>
                                {d}
                            </option>
                        ))}
                    </select>
                </label>
            </div>
            <label className="flex items-start gap-2 text-sm">
                <input type="checkbox" className="mt-1" checked={listed} onChange={(ev) => { setListed(ev.target.checked); }} />
                <span>
                    {t('teach.listed')}
                    <span className="block text-ink-2">{t('teach.listed_hint')}</span>
                </span>
            </label>
            <div>
                <Button
                    variant="quiet"
                    onClick={() => { router.put(
                            `${base}/catalogue`,
                            { topics: topics.split(',').map((s) => s.trim().toLowerCase()).filter((s) => s !== ''), difficulty, listed },
                            { preserveScroll: true },
                        ); }
                    }
                >
                    {t('teach.save')}
                </Button>
            </div>
        </Section>
    );
}

function CheckAndPublish({ base, version }: { base: string; version: Version }) {
    const t = useT();
    const [state, setState] = useState<CheckState | null>(null);
    const [error, setError] = useState(false);
    const load = useCallback(() => {
        getJson(`${base}/check`)
            .then((r) => {
                setState(r as CheckState);
                setError(false);
            })
            .catch(() => { setError(true); });
    }, [base]);
    // Every save reloads the page props: the check state (lint, fingerprint) is read again then.
    useEffect(load, [load, version]);
    // Poll while the check runs; every item is an ordinary submission with its own live page.
    useEffect(() => {
        if (state?.check?.status !== 'running') return;
        const id = window.setInterval(load, 2000);
        return () => { window.clearInterval(id); };
    }, [state?.check?.status, load]);

    const check = state?.check ?? null;
    const current = check !== null && state !== null && check.fingerprint === state.fingerprint;
    const blocking = (state?.lint ?? []).filter((l) => l !== 'problems.lint.statement');
    // `current` implies a loaded state.
    const canPublish = check?.status === 'passed' && current && state.lint.length === 0;

    return (
        <Section title={t('teach.check_publish')}>
            <p className="text-sm text-ink-2">{t('teach.check_hint')}</p>
            {error && <p className="text-sm text-wa">{t('teach.check_unavailable')}</p>}
            {state && state.lint.length > 0 && (
                <ul className="list-disc pl-5 text-sm">
                    {state.lint.map((l) => (
                        <li key={l}>{t(l)}</li>
                    ))}
                </ul>
            )}
            {check && (
                <div className="grid gap-2">
                    <p className="text-sm" aria-live="polite">
                        {t(`teach.check_${check.status}`)}
                        {!current && ` · ${t('teach.check_outdated')}`}
                    </p>
                    <ul className="divide-y divide-line-2 text-sm">
                        {check.items.map((i) => (
                            <li key={i.submission} className="flex flex-wrap items-center gap-x-4 gap-y-1 py-2">
                                <span className="w-6" aria-label={i.passed === null ? undefined : i.passed ? t('teach.item_ok') : t('teach.item_bad')}>
                                    {i.passed === null ? '' : i.passed ? '✓' : '✗'}
                                </span>
                                <span className="font-mono">{i.kind === 'validation' ? t('teach.validator') : i.role}</span>
                                <span className="text-ink-2">{t('teach.expected_v', { v: i.kind === 'validation' ? 'OK' : i.expected })}</span>
                                <span className="ml-auto">
                                    <Link href={`/submissions/${i.submission}`} className="underline-offset-4 hover:underline">
                                        <VerdictBadge status={i.status} verdict={i.verdict} />
                                    </Link>
                                </span>
                            </li>
                        ))}
                    </ul>
                </div>
            )}
            <div className="flex flex-wrap gap-3">
                <Button variant="quiet" disabled={blocking.length > 0 || check?.status === 'running'} onClick={() => { router.post(`${base}/check`, {}, { preserveScroll: true, onSuccess: load }); }}>
                    {t('teach.run_check')}
                </Button>
                <Button disabled={!canPublish} onClick={() => { router.post(`${base}/publish`, {}, { preserveScroll: true }); }}>
                    {t('teach.publish')}
                </Button>
            </div>
        </Section>
    );
}
