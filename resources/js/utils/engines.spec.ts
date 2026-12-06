import { describe, expect, it } from 'vitest';
import type { DatabaseEngine } from '@/types';
import { engineStatus } from '@/utils/engines';

const engine = (overrides: Partial<DatabaseEngine>): DatabaseEngine => ({
    type: 'mysql',
    label: 'MySQL',
    defaultPort: 3306,
    fileBased: false,
    supportsSchemas: false,
    objectTypes: [],
    requiredExtension: 'pdo_mysql',
    extensionLoaded: true,
    driverRegistered: false,
    available: false,
    plannedPhase: 2,
    ...overrides,
});

describe('engineStatus', () => {
    it('reports planned engines by phase', () => {
        expect(engineStatus(engine({})).short).toBe('Phase 2');
    });

    it('reports a missing extension when the driver exists', () => {
        const status = engineStatus(engine({ driverRegistered: true, extensionLoaded: false }));
        expect(status.short).toBe('Missing ext.');
        expect(status.description).toContain('pdo_mysql');
    });

    it('reports ready engines', () => {
        expect(engineStatus(engine({ driverRegistered: true, available: true })).short).toBe('Ready');
    });
});
