import '../css/app.css';
import { createInertiaApp } from '@inertiajs/react';
import type { ComponentType } from 'react';
import { createRoot } from 'react-dom/client';

const pages = import.meta.glob<{ default: ComponentType }>('./pages/**/*.tsx');

// The nonce is read from the meta tag the server renders; Inertia uses it for the styles it injects (CSP, brief §9).
const nonce = document.querySelector<HTMLMetaElement>('meta[property="csp-nonce"]')?.nonce ?? '';

void createInertiaApp({
    title: (title) => (title ? `${title} · Tarazy` : 'Tarazy'),
    resolve: async (name) => {
        const load = pages[`./pages/${name}.tsx`];
        if (!load) {
            throw new Error(`Unknown page: ${name}`);
        }
        return (await load()).default;
    },
    setup({ el, App, props }) {
        createRoot(el).render(<App {...props} />);
    },
    nonce,
    progress: { color: 'var(--brass)', delay: 250 },
});
