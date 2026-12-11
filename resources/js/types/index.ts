import type { ExplorerObjectType } from '@/types/explorer';

/**
 * Shared server ↔ client contracts. Keep in sync with HandleInertiaRequests::share()
 * and the controllers that render each page.
 */

export type RoleValue = 'super_admin' | 'admin' | 'dba' | 'developer' | 'read_only';

export type PermissionValue =
    | 'connections.manage'
    | 'structure.view'
    | 'sql.execute'
    | 'records.modify'
    | 'schema.modify'
    | 'data.import'
    | 'data.export'
    | 'database.backup'
    | 'database.restore'
    | 'users.manage';

export interface AuthUser {
    id: number;
    name: string;
    email: string;
    role: RoleValue;
    roleLabel: string;
}

export interface AppSharedProps {
    [key: string]: unknown;
    app: {
        name: string;
        version: string;
        environment: string;
    };
    auth: {
        user: AuthUser | null;
        permissions: PermissionValue[];
    };
    editor: {
        defaultMaxRows: number;
        hardMaxRows: number;
        maxScriptBytes: number;
    };
    flash: {
        success: string | null;
        error: string | null;
    };
    errors: Record<string, string>;
}

export interface EngineObjectType {
    type: string;
    label: string;
}

export interface DatabaseEngine {
    type: string;
    label: string;
    defaultPort: number | null;
    fileBased: boolean;
    supportsSchemas: boolean;
    objectTypes: EngineObjectType[];
    requiredExtension: string;
    extensionLoaded: boolean;
    driverRegistered: boolean;
    available: boolean;
    plannedPhase: number;
}

export type ConnectionStatus = 'connected' | 'disconnected';

export type SslModeValue = 'disable' | 'prefer' | 'require' | 'verify_ca' | 'verify_full';

export interface ConnectionState {
    status: ConnectionStatus;
    connectedAt: string | null;
    lastActivityAt: string | null;
    serverVersion: string | null;
    encrypted: boolean;
}

/**
 * A saved connection as the server presents it (ConnectionProfilePresenter).
 * Never contains the password: `hasPassword` only says whether one is saved.
 */
export interface ConnectionProfile {
    id: number;
    name: string;
    color: string | null;
    folder: string | null;
    type: string;
    engineLabel: string;
    /** Explorer: databases contain schemas (PostgreSQL) instead of objects directly. */
    supportsSchemas: boolean;
    /** Explorer: the object groups this engine shows, in display order. */
    objectTypes: ExplorerObjectType[];
    host: string | null;
    port: number | null;
    effectivePort: number | null;
    username: string | null;
    database: string | null;
    /** SQLite only: path relative to the server's SQLite directory. */
    filePath: string | null;
    sslMode: SslModeValue;
    connectTimeout: number;
    queryTimeout: number;
    hasPassword: boolean;
    state: ConnectionState;
    lastError: { code: string; message: string | null } | null;
    serverVersion: string | null;
    lastConnectedAt: string | null;
    lastTestedAt: string | null;
    createdAt: string;
    updatedAt: string;
}

/** @deprecated Use ConnectionProfile. */
export type ConnectionSummary = ConnectionProfile;

export interface ConnectionTestResult {
    success: boolean;
    message: string;
    errorCode: string | null;
    serverVersion: string | null;
    latencyMs: number | null;
    encrypted: boolean;
}

/** Fields sent when creating, updating or testing a connection (snake_case, as the API expects). */
export interface ConnectionSettingsPayload {
    name?: string;
    color?: string | null;
    folder?: string | null;
    type: string;
    host?: string | null;
    port?: number | null;
    username?: string | null;
    /** Omitted or empty keeps the saved password on update. */
    password?: string | null;
    clear_password?: boolean;
    database?: string | null;
    file_path?: string | null;
    ssl_mode?: SslModeValue | null;
    connect_timeout?: number | null;
    query_timeout?: number | null;
    connection_id?: number | null;
}
