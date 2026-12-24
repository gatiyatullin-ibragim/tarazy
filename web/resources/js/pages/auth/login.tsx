import { Link, useForm } from '@inertiajs/react';
import { Button, Field, Notice } from '@/components/ui';
import AuthCard from '@/layouts/AuthCard';
import { useT } from '@/lib/i18n';

export default function Login({ status }: { status?: string | null }) {
    const t = useT();
    const form = useForm({ email: '', password: '', remember: false });
    return (
        <AuthCard
            title={t('auth.login.title')}
            footer={
                <>
                    {t('auth.login.no_account')} <Link href="/register" className="text-ink underline underline-offset-4">{t('auth.login.register')}</Link>
                </>
            }
        >
            {status && <div className="mb-4"><Notice tone="ok">{status}</Notice></div>}
            <form
                className="grid gap-4"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.post('/login', { onFinish: () => { form.reset('password'); } });
                }}
            >
                <Field label={t('auth.email')} type="email" name="email" autoComplete="username" required autoFocus
                    value={form.data.email} onChange={(e) => { form.setData('email', e.target.value); }} error={form.errors.email} />
                <Field label={t('auth.password')} type="password" name="password" autoComplete="current-password" required
                    value={form.data.password} onChange={(e) => { form.setData('password', e.target.value); }} error={form.errors.password} />
                <label className="flex items-center gap-2 text-sm">
                    <input type="checkbox" checked={form.data.remember} onChange={(e) => { form.setData('remember', e.target.checked); }} className="size-4 accent-ink" />
                    {t('auth.remember')}
                </label>
                <Button type="submit" busy={form.processing}>{t('auth.login.submit')}</Button>
                <Link href="/forgot-password" className="text-sm text-ink-2 underline underline-offset-4">{t('auth.login.forgot')}</Link>
            </form>
        </AuthCard>
    );
}
