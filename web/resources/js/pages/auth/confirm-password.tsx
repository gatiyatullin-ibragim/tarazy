import { useForm } from '@inertiajs/react';
import { Button, Field } from '@/components/ui';
import AuthCard from '@/layouts/AuthCard';
import { useT } from '@/lib/i18n';

export default function ConfirmPassword() {
    const t = useT();
    const form = useForm({ password: '' });
    return (
        <AuthCard title={t('auth.confirm.title')} lead={t('auth.confirm.body')}>
            <form className="grid gap-4" onSubmit={(e) => {
                e.preventDefault();
                form.post('/user/confirm-password', { onFinish: () => { form.reset('password'); } });
            }}>
                <Field label={t('auth.password')} type="password" name="password" autoComplete="current-password" required autoFocus
                    value={form.data.password} onChange={(e) => { form.setData('password', e.target.value); }} error={form.errors.password} />
                <Button type="submit" busy={form.processing}>{t('auth.confirm.submit')}</Button>
            </form>
        </AuthCard>
    );
}
