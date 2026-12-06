import type { AppSharedProps } from '@/types';

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        sharedPageProps: AppSharedProps;
    }
}

export {};
