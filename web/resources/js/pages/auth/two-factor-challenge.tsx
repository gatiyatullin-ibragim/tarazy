import { useForm } from '@inertiajs/react';
import { useState } from 'react';
import { Button, Field } from '@/components/ui';
import AuthCard from '@/layouts/AuthCard';
import { useT } from '@/lib/i18n';

export default function TwoFactorChallenge() {
    const t = useT();
    const [recovery, setRecovery] = useState(false);
    const form = useForm({ code: '', recovery_code: '' });
    return (
        <AuthCard title={t('auth.two_factor.title')} lead={recovery ? undefined : t('auth.two_factor.body')}>
            <form className="grid gap-4" onSubmit={(e) => {
                e.preventDefault();
                form.transform((d) => (recovery ? { recovery_code: d.recovery_code } : { code: d.code }));
                form.post('/two-factor-challenge');
            }}>
                {recovery ? (
                    <Field key="r" label={t('auth.two_factor.recovery_code')} name="recovery_code" autoComplete="one-time-code" required autoFocus
                        className="font-mono" value={form.data.recovery_code}
                        onChange={(e) => { form.setData('recovery_code', e.target.value); }} error={form.errors.recovery_code} />
                ) : (
                    <Field key="c" label={t('auth.two_factor.code')} name="code" inputMode="numeric" pattern="[0-9]{6}" maxLength={6}
                        autoComplete="one-time-code" required autoFocus className="num"
                        value={form.data.code} onChange={(e) => { form.setData('code', e.target.value.replace(/\D/g, '')); }} error={form.errors.code} />
                )}
                <Button type="submit" busy={form.processing}>{t('auth.two_factor.submit')}</Button>
                <button type="button" className="text-sm text-ink-2 underline underline-offset-4" onClick={() => { setRecovery(!recovery); form.clearErrors(); }}>
                    {recovery ? t('auth.two_factor.use_code') : t('auth.two_factor.use_recovery')}
                </button>
            </form>
        </AuthCard>
    );
}
