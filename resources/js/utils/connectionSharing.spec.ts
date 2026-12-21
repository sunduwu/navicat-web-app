import { describe, expect, it } from 'vitest';
import type { ConnectionProfile } from '@/types';
import { isShared, sharedDetail, sortWithSharedLast } from '@/utils/connectionSharing';

const profile = (extra: Partial<ConnectionProfile>): ConnectionProfile => ({ id: 1, name: 'A', folder: null, ...extra }) as ConnectionProfile;

describe('connection sharing helpers', () => {
    it('tells owned connections from shared ones', () => {
        expect(isShared(profile({}))).toBe(false);
        expect(isShared(profile({ access: 'owner' }))).toBe(false);
        expect(isShared(profile({ access: 'read', ownerName: 'Ada' }))).toBe(true);
    });

    it('describes who shared it and how', () => {
        expect(sharedDetail(profile({ access: 'read', ownerName: 'Ada' }))).toBe('Shared by Ada · Read-only');
        expect(sharedDetail(profile({ access: 'write', ownerName: 'Ada' }))).toBe('Shared by Ada · Read-write');
        expect(sharedDetail(profile({ folder: 'Prod' }))).toBe('Prod');
        expect(sharedDetail(profile({}))).toBeUndefined();
    });

    it('lists shared connections after the own ones, keeping each group in order', () => {
        const list = [profile({ id: 1, access: 'read' }), profile({ id: 2 }), profile({ id: 3, access: 'write' }), profile({ id: 4, access: 'owner' })];

        expect(sortWithSharedLast(list).map((p) => p.id)).toEqual([2, 4, 1, 3]);
    });
});
