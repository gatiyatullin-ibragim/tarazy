import { Link, useForm } from '@inertiajs/react';
import { Button, Notice } from '@/components/ui';
import AuthCard from '@/layouts/AuthCard';
import { useT } from '@/lib/i18n';

export default function VerifyEmail({ status }: { status?: string | null }) {
    const t = useT();
    const form = useForm({});
    return (
        <AuthCard title={t('auth.verify.title')} lead={t('auth.verify.body')}
            footer={<Link href="/logout" method="post" as="button" className="underline underline-offset-4">{t('nav.logout')}</Link>}>
            {status === 'verification-link-sent' && <div className="mb-4"><Notice tone="ok">{t('auth.verify.sent')}</Notice></div>}
            <form onSubmit={(e) => { e.preventDefault(); form.post('/email/verification-notification'); }}>
                <Button type="submit" busy={form.processing} className="w-full">{t('auth.verify.resend')}</Button>
            </form>
        </AuthCard>
    );
}
