import type { DatabaseEngine } from '@/types';

export interface EngineStatus {
    short: string;
    description: string;
    dotClass: string;
}

/**
 * Human-readable availability for an engine, derived only from real server facts
 * (driver registered + PHP extension loaded).
 */
export function engineStatus(engine: DatabaseEngine): EngineStatus {
    if (engine.available) {
        return { short: 'Ready', description: `${engine.label} driver is available.`, dotClass: 'bg-success' };
    }

    if (!engine.driverRegistered) {
        return {
            short: `Phase ${engine.plannedPhase}`,
            description: `${engine.label} driver is planned for Phase ${engine.plannedPhase}.`,
            dotClass: 'bg-fg-subtle/50',
        };
    }

    return {
        short: 'Missing ext.',
        description: `${engine.label} driver requires the PHP extension "${engine.requiredExtension}", which is not loaded.`,
        dotClass: 'bg-warning',
    };
}
