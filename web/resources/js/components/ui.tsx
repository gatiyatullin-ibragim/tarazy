import type { ButtonHTMLAttributes, InputHTMLAttributes, ReactNode } from 'react';
import { useId } from 'react';

type FieldProps = Omit<InputHTMLAttributes<HTMLInputElement>, 'id'> & {
    label: string;
    error?: string | undefined;
    hint?: string | undefined;
};

/** Label above, error below and tied to the input by aria-describedby; the error replaces nothing, it adds. */
export function Field({ label, error, hint, className = '', ...input }: FieldProps) {
    const id = useId();
    const described = [hint ? `${id}-hint` : '', error ? `${id}-err` : ''].filter(Boolean).join(' ') || undefined;
    return (
        <div className={`grid gap-1.5 ${className}`}>
            <label htmlFor={id} className="text-sm font-medium">
                {label}
            </label>
            <input
                id={id}
                aria-invalid={error ? true : undefined}
                aria-describedby={described}
                className="h-11 rounded-md border border-line bg-surface px-3 text-base text-ink outline-none transition-colors placeholder:text-ink-2 focus-visible:border-focus aria-invalid:border-wa"
                {...input}
            />
            {hint && (
                <p id={`${id}-hint`} className="text-sm text-ink-2">
                    {hint}
                </p>
            )}
            {error && (
                <p id={`${id}-err`} className="text-sm text-wa" role="alert">
                    {error}
                </p>
            )}
        </div>
    );
}

type ButtonProps = ButtonHTMLAttributes<HTMLButtonElement> & { variant?: 'primary' | 'quiet' | 'danger'; busy?: boolean };

export function Button({ variant = 'primary', busy = false, className = '', children, disabled, ...rest }: ButtonProps) {
    const look = {
        primary: 'bg-ink text-bg hover:opacity-90',
        quiet: 'border border-line bg-surface text-ink hover:border-ink-2',
        danger: 'border border-wa text-wa hover:bg-wa hover:text-bg',
    }[variant];
    return (
        <button
            className={`inline-flex h-11 items-center justify-center gap-2 rounded-md px-4 text-sm font-medium transition disabled:cursor-not-allowed disabled:opacity-60 ${look} ${className}`}
            disabled={disabled === true || busy}
            aria-busy={busy || undefined}
            {...rest}
        >
            {children}
        </button>
    );
}

export function Notice({ children, tone = 'info' }: { children: ReactNode; tone?: 'info' | 'ok' | 'warn' }) {
    const border = { info: 'border-line', ok: 'border-ok', warn: 'border-brass' }[tone];
    return (
        <div role="status" className={`rounded-md border-l-4 ${border} bg-surface px-4 py-3 text-sm`}>
            {children}
        </div>
    );
}

export function Card({ children, className = '' }: { children: ReactNode; className?: string }) {
    return <section className={`rounded-lg border border-line bg-surface p-6 ${className}`}>{children}</section>;
}
