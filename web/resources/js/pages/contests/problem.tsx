import { Head, Link } from '@inertiajs/react';
import { type Language, ProblemView, type Sample, type ViewedProblem } from '@/components/ProblemView';
import AppLayout from '@/layouts/AppLayout';
import { useT } from '@/lib/i18n';

export default function ContestProblem({ contest, label, labels, problem, samples, languages, submit_url }: {
    contest: { id: string; title: string; rules: string };
    label: string;
    labels: string[];
    problem: ViewedProblem;
    samples: Sample[];
    languages: Language[];
    submit_url: string;
}) {
    const t = useT();
    return (
        <AppLayout>
            <Head title={`${label}. ${problem.title}`} />
            <ProblemView
                problem={{ ...problem, title: `${label}. ${problem.title}` }}
                samples={samples}
                languages={languages}
                submitUrl={submit_url}
                before={
                    <nav aria-label={t('contests.problems')} className="flex flex-wrap items-center gap-3 text-sm">
                        <Link href={`/contests/${contest.id}`} className="text-ink-2 hover:text-ink">← {contest.title}</Link>
                        <span className="ml-auto flex gap-1">
                            {labels.map((l) => (
                                <Link key={l} href={`/contests/${contest.id}/problems/${l}`} aria-current={l === label ? 'page' : undefined}
                                    className={`grid h-8 w-8 place-items-center rounded border font-mono ${l === label ? 'border-ink' : 'border-line text-ink-2'}`}>
                                    {l}
                                </Link>
                            ))}
                        </span>
                    </nav>
                }
            />
        </AppLayout>
    );
}
