import { Head } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { Card } from '@/components/ui';
import AppLayout from '@/layouts/AppLayout';

export default function AuthCard({ title, lead, children, footer }: { title: string; lead?: string | undefined; children: ReactNode; footer?: ReactNode }) {
    return (
        <AppLayout narrow>
            <Head title={title} />
            <Card>
                <h1 className="text-xl font-semibold tracking-tight">{title}</h1>
                {lead && <p className="mt-2 text-sm text-ink-2">{lead}</p>}
                <div className="mt-6">{children}</div>
            </Card>
            {footer && <div className="mt-4 text-center text-sm text-ink-2">{footer}</div>}
        </AppLayout>
    );
}
