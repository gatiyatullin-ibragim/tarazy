export type VerdictCode = 'OK' | 'WA' | 'TLE' | 'MLE' | 'RE' | 'CE' | 'OLE' | 'SV' | 'IE';

/** CSS colour token of each verdict (direction A palette, resources/css/app.css). */
export const VERDICT_COLOR: Record<VerdictCode, string> = {
    OK: 'var(--ok)', WA: 'var(--wa)', TLE: 'var(--tle)', MLE: 'var(--mle)', RE: 'var(--re)',
    CE: 'var(--ce)', OLE: 'var(--ole)', SV: 'var(--sv)', IE: 'var(--ie)',
};

export function isVerdict(v: unknown): v is VerdictCode {
    return typeof v === 'string' && v in VERDICT_COLOR;
}
