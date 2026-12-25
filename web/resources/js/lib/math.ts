/**
 * Turns `<span class="math">TeX</span>` (from StatementRenderer) into MathML. Temml output is parsed in an inert
 * document and stripped of `style` and `href` attributes before it is adopted: the CSP forbids inline styles, and a
 * formula never carries a link. A formula Temml cannot parse stays as its TeX text. Temml loads only on pages with
 * formulas.
 */
export async function renderMath(root: HTMLElement): Promise<void> {
    const pending = Array.from(root.querySelectorAll<HTMLElement>('span.math')).filter((el) => el.dataset.rendered !== '1');
    if (pending.length === 0) return;
    const temml = (await import('temml')).default;
    for (const el of pending) {
        const tex = el.textContent;
        let markup: string;
        try {
            markup = temml.renderToString(tex, {
                displayMode: el.classList.contains('math-display'),
                throwOnError: true,
                trust: false,
                maxExpand: 500,
            });
        } catch {
            el.classList.add('math-error');
            el.dataset.rendered = '1';
            continue;
        }
        const doc = new DOMParser().parseFromString(`<body>${markup}</body>`, 'text/html');
        for (const node of Array.from(doc.body.querySelectorAll('*'))) {
            node.removeAttribute('style');
            node.removeAttribute('href');
        }
        el.replaceChildren(...Array.from(doc.body.childNodes));
        el.dataset.rendered = '1';
    }
}
