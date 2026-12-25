import { router, usePage } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { useState } from 'react';
import { Difficulty } from '@/components/Difficulty';
import { Statement } from '@/components/Statement';
import { Button, Card, Notice } from '@/components/ui';
import { useT, useTopic } from '@/lib/i18n';

export type ViewedProblem = {
    title: string;
    version: number;
    statement_html: string;
    cpu_ms: number;
    memory_kib: number;
    checker: string;
    topics: string[];
    difficulty: number;
};
export type Sample = { ordinal: number; input: string; answer: string };
export type Language = { id: string; name: string };

const LANG_KEY = 'tarazy.language';

/**
 * A problem as a participant sees it: title, limits, statement with formulas, samples and the submit form. Used by
 * the practice catalogue and by contests (which hide topics and difficulty and post to their own URL).
 */
export function ProblemView({ problem, samples, languages, submitUrl, before }: {
    problem: ViewedProblem;
    samples: Sample[];
    languages: Language[];
    submitUrl: string;
    before?: ReactNode;
}) {
    const t = useT();
    const topic_ = useTopic();
    const { errors } = usePage().props as { errors?: Record<string, string> };
    const [language, setLanguage] = useState(() => {
        const saved = window.localStorage.getItem(LANG_KEY);
        return languages.some((l) => l.id === saved) ? (saved as string) : (languages[0]?.id ?? '');
    });
    const [source, setSource] = useState('');
    const [busy, setBusy] = useState(false);
    // One key per attempt to submit this text: a double click or a retried request is the same submission.
    const [key, setKey] = useState(() => crypto.randomUUID());
    const [failure, setFailure] = useState<string | null>(null);

    const submit = () => {
        setBusy(true);
        setFailure(null);
        window.localStorage.setItem(LANG_KEY, language);
        router.post(
            submitUrl,
            { language, source },
            {
                headers: { 'Idempotency-Key': key },
                onError: () => { setBusy(false); },
                onHttpException: (response) => {
                    setBusy(false);
                    setFailure(response.status === 429 ? t('submit.throttled') : response.status === 503 ? t('submit.busy') : t('submit.failed'));
                    return false;
                },
                onFinish: () => { setBusy(false); },
            },
        );
    };

    return (
        <article className="grid gap-8">
                {before}
                <header className="grid gap-2">
                    <h1 className="text-2xl font-semibold tracking-tight">{problem.title}</h1>
                    <p className="num flex flex-wrap items-center gap-x-4 gap-y-1 font-mono text-sm text-ink-2">
                        <span>
                            {t('problems.limits', { ms: problem.cpu_ms, mib: Math.round(problem.memory_kib / 1024) })}
                            {problem.checker === 'float' && ` · ${t('problems.float')}`}
                        </span>
                        {problem.difficulty > 0 && <Difficulty level={problem.difficulty} />}
                        {problem.topics.map((topic) => (
                            <span key={topic} className="rounded border border-line px-1.5 py-0.5 font-sans text-xs">
                                {topic_(topic)}
                            </span>
                        ))}
                    </p>
                </header>
                <Statement html={problem.statement_html} />
                {samples.length > 0 && (
                    <section className="grid gap-4">
                        <h2 className="text-lg font-semibold">{t('problems.samples')}</h2>
                        {samples.map((s) => (
                            <div key={s.ordinal} className="grid gap-3 md:grid-cols-2">
                                <figure className="m-0">
                                    <figcaption className="mb-1 text-sm text-ink-2">{t('problems.input')}</figcaption>
                                    <pre className="overflow-x-auto rounded-md border border-line bg-surface p-3 font-mono text-sm">{s.input}</pre>
                                </figure>
                                <figure className="m-0">
                                    <figcaption className="mb-1 text-sm text-ink-2">{t('problems.answer')}</figcaption>
                                    <pre className="overflow-x-auto rounded-md border border-line bg-surface p-3 font-mono text-sm">{s.answer}</pre>
                                </figure>
                            </div>
                        ))}
                    </section>
                )}
                <Card>
                    <form
                        className="grid gap-4"
                        onSubmit={(e) => {
                            e.preventDefault();
                            submit();
                        }}
                    >
                        <h2 className="text-lg font-semibold">{t('submit.title')}</h2>
                        <label className="grid gap-1.5 text-sm font-medium">
                            {t('submit.programming_language')}
                            <select
                                value={language}
                                onChange={(e) => {
                                    setLanguage(e.target.value);
                                    setKey(crypto.randomUUID());
                                }}
                                className="h-11 max-w-xs rounded-md border border-line bg-surface px-3 text-base"
                            >
                                {languages.map((l) => (
                                    <option key={l.id} value={l.id}>
                                        {l.name}
                                    </option>
                                ))}
                            </select>
                        </label>
                        <label className="grid gap-1.5 text-sm font-medium">
                            {t('submit.source')}
                            <textarea
                                value={source}
                                onChange={(e) => {
                                    setSource(e.target.value);
                                    setKey(crypto.randomUUID());
                                }}
                                spellCheck={false}
                                rows={16}
                                aria-invalid={errors?.source ? true : undefined}
                                className="min-h-64 rounded-md border border-line bg-bg p-3 font-mono text-sm leading-relaxed text-ink outline-none focus-visible:border-focus"
                            />
                        </label>
                        {errors?.source && <p className="text-sm text-wa" role="alert">{errors.source}</p>}
                        {errors?.language && <p className="text-sm text-wa" role="alert">{errors.language}</p>}
                        {failure && <Notice tone="warn">{failure}</Notice>}
                        <div>
                            <Button type="submit" busy={busy} disabled={source.trim() === ''}>
                                {busy ? t('submit.sending') : t('submit.send')}
                            </Button>
                        </div>
                    </form>
                </Card>
        </article>
    );
}
