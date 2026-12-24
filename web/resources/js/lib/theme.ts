export type Theme = 'system' | 'light' | 'dark';

export function currentTheme(): Theme {
    const t = document.documentElement.dataset.theme;
    return t === 'light' || t === 'dark' ? t : 'system';
}

/** @returns false when storage is unavailable (private mode): the choice then lasts for this page only. */
function persist(theme: Theme): boolean {
    try {
        if (theme === 'system') {
            localStorage.removeItem('theme');
        } else {
            localStorage.setItem('theme', theme);
        }
        return true;
    } catch {
        return false;
    }
}

export function applyTheme(theme: Theme): boolean {
    const root = document.documentElement;
    if (theme === 'system') {
        delete root.dataset.theme;
    } else {
        root.dataset.theme = theme;
    }
    return persist(theme);
}
