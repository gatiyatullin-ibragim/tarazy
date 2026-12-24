import { Link, useForm } from '@inertiajs/react';
import { Button, Field } from '@/components/ui';
import AuthCard from '@/layouts/AuthCard';
import { useT } from '@/lib/i18n';

export default function Register() {
    const t = useT();
    const form = useForm({ name: '', email: '', password: '', password_confirmation: '' });
    return (
        <AuthCard
            title={t('auth.register.title')}
            lead={t('auth.register.privacy')}
            footer={
                <>
                    {t('auth.register.has_account')} <Link href="/login" className="text-ink underline underline-offset-4">{t('nav.login')}</Link>
                </>
            }
        >
            <form
                className="grid gap-4"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.post('/register', { onFinish: () => { form.reset('password', 'password_confirmation'); } });
                }}
            >
                <Field label={t('auth.name')} name="name" autoComplete="name" required autoFocus maxLength={120}
                    value={form.data.name} onChange={(e) => { form.setData('name', e.target.value); }} error={form.errors.name} />
                <Field label={t('auth.email')} type="email" name="email" autoComplete="email" required
                    value={form.data.email} onChange={(e) => { form.setData('email', e.target.value); }} error={form.errors.email} />
                <Field label={t('auth.password')} type="password" name="password" autoComplete="new-password" required minLength={10}
                    hint={t('auth.register.password_hint')}
                    value={form.data.password} onChange={(e) => { form.setData('password', e.target.value); }} error={form.errors.password} />
                <Field label={t('auth.password_confirmation')} type="password" name="password_confirmation" autoComplete="new-password" required
                    value={form.data.password_confirmation} onChange={(e) => { form.setData('password_confirmation', e.target.value); }} />
                <Button type="submit" busy={form.processing}>{t('auth.register.submit')}</Button>
            </form>
        </AuthCard>
    );
}
