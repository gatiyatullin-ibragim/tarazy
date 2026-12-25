import '@inertiajs/core';

export type RoleName = 'student' | 'teacher' | 'admin';

export interface CurrentUser {
    id: string;
    name: string;
    email: string;
    roles: RoleName[];
    emailVerified: boolean;
    twoFactorEnabled: boolean;
    locale: string;
    timezone: string;
}

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        sharedPageProps: {
            auth: { user: CurrentUser | null };
            locale: string;
            locales: string[];
            t: Record<string, string>;
            flash: { status: string | null; problems: string[] | null };
            live: { key: string };
        };
    }
}
