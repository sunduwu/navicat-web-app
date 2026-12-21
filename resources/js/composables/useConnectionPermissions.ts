import { usePage } from '@inertiajs/vue3';
import { computed, toValue, type ComputedRef, type MaybeRefOrGetter } from 'vue';
import { useConnectionsStore } from '@/stores/connections';
import type { ConnectionAccess, ConnectionProfile } from '@/types';

/**
 * Whether a permission holds on a connection (Phase 9A): its own effective list (the role,
 * limited by a share), else the account's list until the profile is known. The server
 * enforces the same rules; this only decides what the UI offers.
 */
export function profileCan(profile: Pick<ConnectionProfile, 'permissions'> | null | undefined, global: readonly string[], permission: string): boolean {
    return Array.isArray(profile?.permissions) ? profile.permissions.includes(permission) : global.includes(permission);
}

export function useConnectionPermissions(connectionId: MaybeRefOrGetter<number | null | undefined>): {
    can: (permission: string) => boolean;
    access: ComputedRef<ConnectionAccess | null>;
    permissions: ComputedRef<string[]>;
} {
    const page = usePage();
    const store = useConnectionsStore();
    const profile = computed(() => {
        const id = toValue(connectionId);

        return id === null || id === undefined ? undefined : store.byId(id);
    });
    const global = computed<string[]>(() => page.props.auth?.permissions ?? []);

    return {
        can: (permission) => profileCan(profile.value, global.value, permission),
        access: computed(() => profile.value?.access ?? null),
        permissions: computed(() => (Array.isArray(profile.value?.permissions) ? profile.value.permissions : global.value)),
    };
}
