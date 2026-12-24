import { Link, useForm } from '@inertiajs/react';
import { Button, Field, Notice } from '@/components/ui';
import AuthCard from '@/layouts/AuthCard';
import { useT } from '@/lib/i18n';

export default function ForgotPassword({ status }: { status?: string | null }) {
    const t = useT();
    const form = useForm({ email: '' });
    return (
        <AuthCard title={t('auth.forgot.title')} lead={t('auth.forgot.body')}
            footer={<Link href="/login" className="underline underline-offset-4">{t('auth.back_to_login')}</Link>}>
            {status && <div className="mb-4"><Notice tone="ok">{status}</Notice></div>}
            <form className="grid gap-4" onSubmit={(e) => { e.preventDefault(); form.post('/forgot-password'); }}>
                <Field label={t('auth.email')} type="email" name="email" autoComplete="email" required autoFocus
                    value={form.data.email} onChange={(e) => { form.setData('email', e.target.value); }} error={form.errors.email} />
                <Button type="submit" busy={form.processing}>{t('auth.forgot.submit')}</Button>
            </form>
        </AuthCard>
    );
}
