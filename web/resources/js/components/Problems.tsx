import { usePage } from '@inertiajs/react';
import { Notice } from '@/components/ui';
import { useT } from '@/lib/i18n';

/** The list of reasons an action was refused (the layout shows the status line). */
export function FlashNotices() {
    const t = useT();
    const { flash } = usePage().props;
    return (
        <>
            {flash.problems && flash.problems.length > 0 && (
                <Notice tone="warn">
                    <ul className="list-disc pl-5">
                        {flash.problems.map((p) => (
                            <li key={p}>{t(p)}</li>
                        ))}
                    </ul>
                </Notice>
            )}
        </>
    );
}
