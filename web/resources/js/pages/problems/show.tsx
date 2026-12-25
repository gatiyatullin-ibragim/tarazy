import { Head } from '@inertiajs/react';
import { type Language, ProblemView, type Sample, type ViewedProblem } from '@/components/ProblemView';
import AppLayout from '@/layouts/AppLayout';

export default function ProblemShow({ problem, samples, languages, submit_url }: { problem: ViewedProblem; samples: Sample[]; languages: Language[]; submit_url: string }) {
    return (
        <AppLayout>
            <Head title={problem.title} />
            <ProblemView problem={problem} samples={samples} languages={languages} submitUrl={submit_url} />
        </AppLayout>
    );
}
