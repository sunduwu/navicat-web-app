import { usePage } from '@inertiajs/vue3';
import type { DatabaseEngine, EngineFeature } from '@/types';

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
    if (engine.available && !engine.verified) {
        return {
            short: 'Untested',
            description: `${engine.label} driver is available but untested on a real server.`,
            dotClass: 'bg-warning',
        };
    }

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

/**
 * Whether a query's full result can be exported on this engine: the export runs the
 * statement again in read-only mode, which SQL Server does not have.
 */
export function exportsQueryResults(engines: DatabaseEngine[], type: string | undefined): boolean {
    return engines.find((candidate) => candidate.type === type)?.queryExport ?? false;
}

const FEATURE_LABELS: Record<EngineFeature, string> = {
    designer: 'The table designer',
    objectEditor: 'The object editor',
    export: 'Export',
    import: 'Import',
};

/**
 * Why a feature cannot be used on an engine ("The table designer is not available for
 * Oracle Database yet."), or null when it can. Reads the engines the page shares.
 */
export function closedFeatureHint(type: string | undefined, feature: EngineFeature, engines?: DatabaseEngine[]): string | null {
    const list = engines ?? sharedEngines();
    const engine = list.find((candidate) => candidate.type === type);

    return engine?.closedFeatures?.includes(feature) ? `${FEATURE_LABELS[feature]} is not available for ${engine.label} yet.` : null;
}

/** The engines the Inertia page shares; none outside a page (unit tests of stores). */
function sharedEngines(): DatabaseEngine[] {
    try {
        return (usePage()?.props as { engines?: DatabaseEngine[] } | undefined)?.engines ?? [];
    } catch {
        return [];
    }
}
