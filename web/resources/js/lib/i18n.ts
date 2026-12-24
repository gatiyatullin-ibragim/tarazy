import { usePage } from '@inertiajs/react';

type Replacements = Record<string, string | number>;

/** Interface strings come from lang/<locale>.json through the shared `t` prop; a missing key shows the key itself. */
export function useT(): (key: string, replace?: Replacements) => string {
    const { t } = usePage().props;
    return (key, replace) => {
        let s = t[key] ?? key;
        if (replace) {
            for (const [k, v] of Object.entries(replace)) {
                s = s.replaceAll(`:${k}`, String(v));
            }
        }
        return s;
    };
}
