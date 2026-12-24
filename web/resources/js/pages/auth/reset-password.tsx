import { useForm } from '@inertiajs/react';
import { Button, Field } from '@/components/ui';
import AuthCard from '@/layouts/AuthCard';
import { useT } from '@/lib/i18n';

export default function ResetPassword({ token, email }: { token: string; email: string }) {
    const t = useT();
    const form = useForm({ token, email, password: '', password_confirmation: '' });
    return (
        <AuthCard title={t('auth.reset.title')}>
            <form className="grid gap-4" onSubmit={(e) => {
                e.preventDefault();
                form.post('/reset-password', { onFinish: () => { form.reset('password', 'password_confirmation'); } });
            }}>
                <Field label={t('auth.email')} type="email" name="email" autoComplete="username" required
                    value={form.data.email} onChange={(e) => { form.setData('email', e.target.value); }} error={form.errors.email} />
                <Field label={t('auth.password')} type="password" name="password" autoComplete="new-password" required minLength={10} autoFocus
                    hint={t('auth.register.password_hint')}
                    value={form.data.password} onChange={(e) => { form.setData('password', e.target.value); }} error={form.errors.password} />
                <Field label={t('auth.password_confirmation')} type="password" name="password_confirmation" autoComplete="new-password" required
                    value={form.data.password_confirmation} onChange={(e) => { form.setData('password_confirmation', e.target.value); }} />
                <Button type="submit" busy={form.processing}>{t('auth.reset.submit')}</Button>
            </form>
        </AuthCard>
    );
}
