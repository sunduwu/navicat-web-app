import { describe, expect, it } from 'vitest';
import type { ConnectionProfile, DatabaseEngine } from '@/types';
import { duration, monitorHint, rate } from '@/utils/monitor';

describe('rate', () => {
    it('is the growth per second between two reads', () => {
        expect(rate({ counter: 100, readAt: 1_000 }, { counter: 150, readAt: 6_000 })).toBe(10);
    });

    it('shows no rate on the first read, when the counter went back, or without a figure', () => {
        expect(rate(null, { counter: 150, readAt: 6_000 })).toBeNull();
        expect(rate({ counter: 200, readAt: 1_000 }, { counter: 150, readAt: 6_000 })).toBeNull();
        expect(rate({ counter: null, readAt: 1_000 }, { counter: 150, readAt: 6_000 })).toBeNull();
        expect(rate({ counter: 100, readAt: 6_000 }, { counter: 150, readAt: 6_000 })).toBeNull();
    });
});

describe('duration', () => {
    it.each([
        [0, '00:00'],
        [42, '00:42'],
        [3_723, '1:02:03'],
        [2 * 86_400 + 3 * 3_600, '2 d 03:00'],
        [null, '–'],
    ])('%s seconds', (seconds, text) => {
        expect(duration(seconds)).toBe(text);
    });
});

describe('monitorHint', () => {
    const engines = [
        { type: 'sqlite', label: 'SQLite', monitor: { available: false, reason: 'SQLite has no server to monitor.' } },
        { type: 'mariadb', label: 'MariaDB', monitor: { available: true, reason: null } },
    ] as unknown as DatabaseEngine[];
    const profile = (type: string, permissions?: string[]) => ({ type, permissions }) as unknown as ConnectionProfile;

    it('names the permission, then the engine’s reason', () => {
        expect(monitorHint(profile('mariadb', []), engines, ['server.monitor'])).toBe('Requires the “Monitor servers” permission');
        expect(monitorHint(profile('mariadb'), engines, [])).toBe('Requires the “Monitor servers” permission');
        expect(monitorHint(profile('sqlite', ['server.monitor']), engines, [])).toBe('SQLite has no server to monitor.');
        expect(monitorHint(profile('mariadb', ['server.monitor']), engines, [])).toBeUndefined();
        expect(monitorHint(profile('mariadb'), engines, ['server.monitor'])).toBeUndefined();
    });
});
