import { describe, expect, it } from 'vitest';
import type { DatabaseEngine } from '@/types';
import { engineStatus, exportsQueryResults } from '@/utils/engines';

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
    sslModes: ['disable', 'prefer'],
    sslFiles: false,
    queryExport: true,
    ssh: false,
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

describe('exportsQueryResults', () => {
    const engines = [engine({ type: 'mysql' }), engine({ type: 'sqlsrv', label: 'Microsoft SQL Server', queryExport: false })];

    it('offers full query results only where a statement can run read-only', () => {
        expect(exportsQueryResults(engines, 'mysql')).toBe(true);
        expect(exportsQueryResults(engines, 'sqlsrv')).toBe(false);
    });

    it('does not offer them for an engine it does not know', () => {
        expect(exportsQueryResults(engines, 'oracle')).toBe(false);
        expect(exportsQueryResults(engines, undefined)).toBe(false);
    });
});
