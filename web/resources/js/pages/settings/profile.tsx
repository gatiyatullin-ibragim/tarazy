import { useForm, usePage } from '@inertiajs/react';
import { Button, Card, Field } from '@/components/ui';
import SettingsLayout from '@/layouts/SettingsLayout';
import { useT } from '@/lib/i18n';

export default function Profile({ locales, timezones }: { locales: string[]; timezones: string[] }) {
    const t = useT();
    const user = usePage().props.auth.user;
    if (!user) {
        throw new Error('Settings need a signed-in user');
    }
    const profile = useForm({ name: user.name, email: user.email, locale: user.locale, timezone: user.timezone });
    const password = useForm({ current_password: '', password: '', password_confirmation: '' });
    const select = 'h-11 rounded-md border border-line bg-surface px-3 text-base';

    return (
        <SettingsLayout title={t('settings.profile')}>
            <Card>
                <form className="grid gap-4" onSubmit={(e) => {
                    e.preventDefault();
                    profile.put('/user/profile-information', { errorBag: 'updateProfileInformation', preserveScroll: true });
                }}>
                    <Field label={t('auth.name')} name="name" autoComplete="name" required maxLength={120}
                        value={profile.data.name} onChange={(e) => { profile.setData('name', e.target.value); }} error={profile.errors.name} />
                    <Field label={t('auth.email')} type="email" name="email" autoComplete="email" required hint={t('settings.profile.email_hint')}
                        value={profile.data.email} onChange={(e) => { profile.setData('email', e.target.value); }} error={profile.errors.email} />
                    <label className="grid gap-1.5 text-sm font-medium">
                        {t('settings.profile.locale')}
                        <select className={select} value={profile.data.locale} onChange={(e) => { profile.setData('locale', e.target.value); }}>
                            {locales.map((l) => <option key={l} value={l}>{t(`lang.${l}`)}</option>)}
                        </select>
                    </label>
                    <label className="grid gap-1.5 text-sm font-medium">
                        {t('settings.profile.timezone')}
                        <select className={select} value={profile.data.timezone} onChange={(e) => { profile.setData('timezone', e.target.value); }}>
                            {timezones.map((z) => <option key={z} value={z}>{z}</option>)}
                        </select>
                        <span className="font-normal text-ink-2">{t('settings.profile.timezone_hint')}</span>
                    </label>
                    <Button type="submit" busy={profile.processing} className="justify-self-start">{t('settings.profile.save')}</Button>
                </form>
            </Card>
            <Card>
                <h2 className="text-lg font-semibold">{t('settings.password.title')}</h2>
                <form className="mt-4 grid gap-4" onSubmit={(e) => {
                    e.preventDefault();
                    password.put('/user/password', { errorBag: 'updatePassword', preserveScroll: true, onSuccess: () => { password.reset(); } });
                }}>
                    <Field label={t('settings.password.current')} type="password" name="current_password" autoComplete="current-password" required
                        value={password.data.current_password} onChange={(e) => { password.setData('current_password', e.target.value); }} error={password.errors.current_password} />
                    <Field label={t('settings.password.new')} type="password" name="password" autoComplete="new-password" required minLength={10}
                        hint={t('auth.register.password_hint')}
                        value={password.data.password} onChange={(e) => { password.setData('password', e.target.value); }} error={password.errors.password} />
                    <Field label={t('auth.password_confirmation')} type="password" name="password_confirmation" autoComplete="new-password" required
                        value={password.data.password_confirmation} onChange={(e) => { password.setData('password_confirmation', e.target.value); }} />
                    <Button type="submit" busy={password.processing} className="justify-self-start">{t('settings.password.save')}</Button>
                </form>
            </Card>
        </SettingsLayout>
    );
}
