import type { ConnectionProfile } from '@/types';

/** Phase 9A: a connection another user shared with this one (not theirs to edit or share). */
export const isShared = (profile: ConnectionProfile): boolean => profile.access !== undefined && profile.access !== 'owner';

/** The explorer's grey detail: the folder of an own connection, the owner of a shared one. */
export function sharedDetail(profile: ConnectionProfile): string | undefined {
    if (!isShared(profile)) {
        return profile.folder ?? undefined;
    }

    return `Shared by ${profile.ownerName ?? 'another user'} · ${profile.access === 'read' ? 'Read-only' : 'Read-write'}`;
}

/** Own connections first, then the shared ones; each group keeps the given order. */
export const sortWithSharedLast = (profiles: ConnectionProfile[]): ConnectionProfile[] => [
    ...profiles.filter((profile) => !isShared(profile)),
    ...profiles.filter(isShared),
];
