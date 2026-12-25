import { useT } from '@/lib/i18n';

export type IcpcCell = { solved: boolean; minute: number | null; tries: number; pending: number };
export type IoiCell = { score: number; tried: boolean; pending: number };
export type BoardRow = { rank?: number; name?: string; me?: boolean; solved?: number; penalty?: number; score?: number; cells: Record<string, IcpcCell | IoiCell | undefined> };
export type Board = {
    contest: { id: string; title: string; rules: 'icpc' | 'ioi'; frozen: boolean; starts_at: string; ends_at: string };
    problems: { label: string; title: string }[];
    rows: BoardRow[];
    me: BoardRow | null;
    audience: 'jury' | 'public';
    version: number;
};

function isIcpc(c: IcpcCell | IoiCell): c is IcpcCell {
    return 'solved' in c;
}

/** One cell: "+1 / 0:42" style for ICPC, the score for IOI, "?" with a count for submissions not shown yet. */
export function Cell({ cell }: { cell: IcpcCell | IoiCell | undefined }) {
    const t = useT();
    if (cell === undefined) {
        return <span className="text-ink-2">·</span>;
    }
    const pending = cell.pending > 0 ? <span className="font-semibold text-ink-2" title={t('scoreboard.pending_title', { n: cell.pending })}> ?{cell.pending}</span> : null;
    if (isIcpc(cell)) {
        if (cell.solved) {
            return (
                <span className="text-ok">
                    <span className="font-semibold">+{cell.tries > 0 ? cell.tries : ''}</span>
                    <span className="block text-xs text-ink-2">{cell.minute !== null ? `${Math.floor(cell.minute / 60)}:${String(cell.minute % 60).padStart(2, '0')}` : ''}</span>
                </span>
            );
        }
        return (
            <span>
                {cell.tries > 0 && <span className="text-wa">−{cell.tries}</span>}
                {pending}
                {cell.tries === 0 && cell.pending === 0 && <span className="text-ink-2">·</span>}
            </span>
        );
    }
    return (
        <span>
            {cell.tried ? <span className={cell.score === 100 ? 'font-semibold text-ok' : ''}>{cell.score}</span> : cell.pending === 0 && <span className="text-ink-2">·</span>}
            {pending}
        </span>
    );
}

export function ScoreboardTable({ board }: { board: Board }) {
    const t = useT();
    const icpc = board.contest.rules === 'icpc';
    return (
        <div className="overflow-x-auto rounded-lg border border-line bg-surface">
            <table className="w-full text-sm">
                <caption className="sr-only">{t('contests.scoreboard')}</caption>
                <thead className="border-b border-line text-ink-2">
                    <tr>
                        <th scope="col" className="px-3 py-2 text-right font-medium">{t('scoreboard.rank')}</th>
                        <th scope="col" className="px-3 py-2 text-left font-medium">{t('scoreboard.participant')}</th>
                        {icpc ? (
                            <>
                                <th scope="col" className="px-3 py-2 text-right font-medium">{t('scoreboard.solved')}</th>
                                <th scope="col" className="px-3 py-2 text-right font-medium">{t('scoreboard.penalty')}</th>
                            </>
                        ) : (
                            <th scope="col" className="px-3 py-2 text-right font-medium">{t('scoreboard.score')}</th>
                        )}
                        {board.problems.map((p) => (
                            <th key={p.label} scope="col" className="px-3 py-2 text-center font-mono font-medium" title={p.title}>
                                {p.label}
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody className="divide-y divide-line-2">
                    {board.rows.map((r, i) => (
                        <tr key={`${r.name ?? ''}-${String(i)}`} className={r.me ? 'bg-bg' : undefined} aria-current={r.me ? 'true' : undefined}>
                            <td className="num px-3 py-2 text-right font-mono">{r.rank}</td>
                            <th scope="row" className="px-3 py-2 text-left font-normal">{r.name}{r.me && <span className="ml-2 text-xs text-ink-2">({t('scoreboard.you')})</span>}</th>
                            {icpc ? (
                                <>
                                    <td className="num px-3 py-2 text-right font-mono font-semibold">{r.solved}</td>
                                    <td className="num px-3 py-2 text-right font-mono">{r.penalty}</td>
                                </>
                            ) : (
                                <td className="num px-3 py-2 text-right font-mono font-semibold">{r.score}</td>
                            )}
                            {board.problems.map((p) => (
                                <td key={p.label} className="num px-3 py-2 text-center font-mono">
                                    <Cell cell={r.cells[p.label]} />
                                </td>
                            ))}
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}
