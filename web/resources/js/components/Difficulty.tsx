import { useT } from '@/lib/i18n';

/** Five graduation marks, `level` of them filled; the number is also in the text for screen readers. */
export function Difficulty({ level }: { level: number }) {
    const t = useT();
    return (
        <span className="inline-flex items-center gap-1.5" title={t('problems.difficulty_n', { n: level })}>
            <span aria-hidden className="inline-flex items-end gap-0.5">
                {[1, 2, 3, 4, 5].map((i) => (
                    <span key={i} className={`inline-block w-1 rounded-sm ${i <= level ? 'bg-brass' : 'bg-line'} ${['h-1.5', 'h-2', 'h-2.5', 'h-3', 'h-3.5'][i - 1]}`} />
                ))}
            </span>
            <span className="sr-only">{t('problems.difficulty_n', { n: level })}</span>
        </span>
    );
}
