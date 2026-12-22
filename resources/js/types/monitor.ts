import type { ExportWorker } from '@/types/exports';

/** Server monitor (Phase 9C): shapes of /connections/{id}/monitor. */

export interface ServerSession {
    /** Sent back to stop or kill it. */
    id: string;
    /** What people see. */
    number: string;
    user: string | null;
    host: string | null;
    database: string | null;
    program: string | null;
    state: string;
    /** It runs a query now; otherwise `query` is its last one. */
    active: boolean;
    seconds: number | null;
    /** Numbers of the sessions it waits for. */
    blockedBy: string[];
    /** Secrets are masked by the server. */
    query: string | null;
    system: boolean;
    own: boolean;
    /** Names the query on screen, so that Stop Query cannot hit a later one. */
    /** Of the session and its query; Stop Query sends it back. */
    fingerprint: string;
    /** Of the session alone; Kill Session sends it back. */
    identity: string;
}

export interface ProcessData {
    sessions: ServerSession[];
    truncated: boolean;
    notice: string | null;
    /** Why this engine or login cannot stop one query. */
    stopUnavailable: string | null;
    canKill: boolean;
}

export interface ServerValue {
    name: string;
    value: string | null;
}

export interface StatusData {
    version: string | null;
    uptimeSeconds: number | null;
    connections: number | null;
    maxConnections: number | null;
    /** Counts up since the server started. */
    counter: number | null;
    counterLabel: string;
    values: ServerValue[];
    notice: string | null;
    /** Server time of the read, in ms. */
    readAt: number;
}

export interface VariableData {
    variables: ServerValue[];
    notice: string | null;
}

export interface ConnectionJob {
    kind: 'export' | 'import' | 'backup' | 'restore';
    id: string;
    name: string;
    user: string;
    status: string;
    progress: string | null;
    startedAt: string | null;
}

export interface JobData {
    jobs: ConnectionJob[];
    worker: ExportWorker;
}

export type MonitorSection = 'processes' | 'status' | 'variables' | 'jobs';
export type MonitorAction = 'stop' | 'kill';
