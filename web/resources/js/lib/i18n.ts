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

/** Topic label: a known topic is translated, any other is shown as the author wrote it. */
export function useTopic(): (topic: string) => string {
    const t = useT();
    return (topic) => {
        const key = `topic.${topic}`;
        const label = t(key);
        return label === key ? topic : label;
    };
}
