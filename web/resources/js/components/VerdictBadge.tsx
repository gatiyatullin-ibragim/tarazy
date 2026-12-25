import { useT } from '@/lib/i18n';
import { isVerdict, VERDICT_COLOR } from '@/lib/verdicts';

/** Verdict code plus its name: colour is never the only carrier of meaning (brief §10). */
export function VerdictBadge({ status, verdict }: { status: string; verdict: string | null }) {
    const t = useT();
    if (verdict === null || !isVerdict(verdict)) {
        return (
            <span className="inline-flex items-center gap-2 text-sm text-ink-2">
                <span aria-hidden className="inline-block size-2 animate-pulse rounded-full bg-pending motion-reduce:animate-none" />
                {t(`status.${status}`)}
            </span>
        );
    }
    return (
        <span className="inline-flex items-center gap-2 text-sm">
            <span className="rounded px-1.5 py-0.5 font-mono text-xs font-semibold text-bg" style={{ backgroundColor: VERDICT_COLOR[verdict] }}>
                {verdict}
            </span>
            <span>{t(`verdict.${verdict}`)}</span>
        </span>
    );
}
