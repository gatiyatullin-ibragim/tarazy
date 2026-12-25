import { useForm } from '@inertiajs/react';
import { Button, Field } from '@/components/ui';
import { useT } from '@/lib/i18n';
import { isoToZonedInput, useZone, zonedInputToIso } from '@/lib/time';

export type ContestSettings = {
    title: string;
    rules: 'icpc' | 'ioi';
    starts_at: string;
    ends_at: string;
    freeze_at: string | null;
    penalty_minutes: number;
    penalize_ce: boolean;
};

/**
 * Contest settings. Times are typed in the user's time zone and sent as UTC. After the start the server refuses
 * changes to rules, start and penalty, so those fields are disabled there too.
 */
export function ContestForm({ initial, url, method, started = false, submitLabel }: {
    initial: ContestSettings;
    url: string;
    method: 'post' | 'put';
    started?: boolean;
    submitLabel: string;
}) {
    const t = useT();
    const { zone } = useZone();
    const form = useForm({
        title: initial.title,
        rules: initial.rules,
        starts_at: isoToZonedInput(initial.starts_at, zone),
        ends_at: isoToZonedInput(initial.ends_at, zone),
        freeze_at: initial.freeze_at === null ? '' : isoToZonedInput(initial.freeze_at, zone),
        penalty_minutes: initial.penalty_minutes,
        penalize_ce: initial.penalize_ce,
    });
    const submit = () => {
        form.transform((d) => ({
            ...d,
            starts_at: zonedInputToIso(d.starts_at, zone),
            ends_at: zonedInputToIso(d.ends_at, zone),
            freeze_at: d.freeze_at === '' ? null : zonedInputToIso(d.freeze_at, zone),
        }));
        form.submit(method, url, { preserveScroll: true });
    };
    return (
        <form className="grid gap-4" onSubmit={(e) => { e.preventDefault(); submit(); }}>
            <Field label={t('contests.form.title')} value={form.data.title} onChange={(e) => { form.setData('title', e.target.value); }} maxLength={200} required error={form.errors.title} />
            <div className="grid gap-4 sm:grid-cols-3">
                <label className="grid gap-1.5 text-sm font-medium">
                    {t('contests.form.rules')}
                    <select value={form.data.rules} disabled={started} onChange={(e) => { form.setData('rules', e.target.value === 'ioi' ? 'ioi' : 'icpc'); }} className="h-11 rounded-md border border-line bg-surface px-3 text-base">
                        <option value="icpc">{t('contests.rules.icpc')}</option>
                        <option value="ioi">{t('contests.rules.ioi')}</option>
                    </select>
                </label>
                <Field label={t('contests.form.penalty')} type="number" min={0} max={120} disabled={started || form.data.rules === 'ioi'} value={form.data.penalty_minutes}
                    onChange={(e) => { form.setData('penalty_minutes', Number(e.target.value)); }} error={form.errors.penalty_minutes} />
                <label className="flex items-center gap-2 self-end pb-3 text-sm">
                    <input type="checkbox" checked={form.data.penalize_ce} disabled={started || form.data.rules === 'ioi'} onChange={(e) => { form.setData('penalize_ce', e.target.checked); }} />
                    {t('contests.form.penalize_ce')}
                </label>
            </div>
            <div className="grid gap-4 sm:grid-cols-3">
                <Field label={t('contests.form.starts_at')} type="datetime-local" required disabled={started} value={form.data.starts_at} onChange={(e) => { form.setData('starts_at', e.target.value); }} error={form.errors.starts_at} />
                <Field label={t('contests.form.ends_at')} type="datetime-local" required value={form.data.ends_at} onChange={(e) => { form.setData('ends_at', e.target.value); }} error={form.errors.ends_at} />
                <Field label={t('contests.form.freeze_at')} type="datetime-local" value={form.data.freeze_at} onChange={(e) => { form.setData('freeze_at', e.target.value); }}
                    hint={t('contests.form.freeze_hint')} error={form.errors.freeze_at} />
            </div>
            <p className="text-sm text-ink-2">{t('contests.form.zone', { zone })}</p>
            <div><Button type="submit" busy={form.processing}>{submitLabel}</Button></div>
        </form>
    );
}
