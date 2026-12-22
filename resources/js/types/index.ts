import type { ExplorerObjectType } from '@/types/explorer';
import type { EngineBackup } from '@/types/backups';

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
    | 'users.manage'
    | 'audit.view'
    | 'server.monitor'
    | 'server.kill';

export interface AuthUser {
    id: number;
    name: string;
    email: string;
    role: RoleValue;
    roleLabel: string;
    /** Phase 9A: a password typed by an administrator must be changed before anything else. */
    mustChangePassword?: boolean;
    passwordResetByAdmin?: boolean;
}

/** A user a connection is shared with (owner's view, Phase 9A). */
export interface ConnectionShare {
    userId: number;
    name: string;
    email: string;
    active: boolean;
    access: 'read' | 'write';
    grantedAt: string | null;
}

export interface ShareCandidate {
    id: number;
    name: string;
    email: string;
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
    /** TLS modes this engine offers, in the server's order. */
    sslModes: SslModeValue[];
    /** Whether a CA, client certificate and key can be uploaded. */
    sslFiles: boolean;
    /** Whether query results can be exported in full (the statement runs read-only). */
    queryExport: boolean;
    /** Whether connections can go through an SSH tunnel (switched on, the client found, not a file). */
    ssh: boolean;
    /** False when the driver was built without a real server to test against (Oracle). */
    verified: boolean;
    /** Features this engine does not have yet (Oracle: core only). Absent means none. */
    closedFeatures?: EngineFeature[];
    /** Phase 9B: whether backups can be made, and the tools found on the server. */
    backup?: EngineBackup;
    /** Phase 9C: whether the server can be monitored, and why not. */
    monitor?: { available: boolean; reason: string | null };
}

export type EngineFeature = 'designer' | 'objectEditor' | 'export' | 'import';

export type ConnectionStatus = 'connected' | 'disconnected';

export type SslModeValue = 'disable' | 'prefer' | 'require' | 'verify_ca' | 'verify_full';

export interface CertificateInfo {
    subject: string;
    issuer: string;
    expiresAt: string;
    sha256: string;
}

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
/** How the user reaches a connection (Phase 9A): its owner, or a read-write or read-only share. */
export type ConnectionAccess = 'owner' | 'write' | 'read';

export interface ConnectionProfile {
    id: number;
    name: string;
    /** Phase 9A: absent in payloads older than sharing. */
    access?: ConnectionAccess | null;
    /** The owner's name when the connection is shared with this user. */
    ownerName?: string | null;
    /** What this user may do on this connection: the role limited by the share. */
    permissions?: string[];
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
    /** Oracle only: whether "database" is a service name or a SID. */
    oracleConnectBy?: 'service' | 'sid' | null;
    /** SQLite only: path relative to the server's SQLite directory. */
    filePath: string | null;
    sslMode: SslModeValue;
    /** Uploaded TLS files: described, never returned. */
    ssl: { ca: CertificateInfo | null; cert: CertificateInfo | null; hasKey: boolean };
    /** SSH tunnel: secrets are only said to exist; the pinned host key by its fingerprint. */
    ssh: SshSettings;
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

export type SshAuth = 'password' | 'key';

export interface SshHostKey {
    algorithm: string;
    fingerprint: string;
}

export interface SshSettings {
    enabled: boolean;
    host: string | null;
    port: number;
    username: string | null;
    auth: SshAuth | null;
    hasPassword: boolean;
    hasKey: boolean;
    hasPassphrase: boolean;
    hostKey: SshHostKey | null;
}

export interface ConnectionTestResult {
    success: boolean;
    message: string;
    errorCode: string | null;
    serverVersion: string | null;
    latencyMs: number | null;
    encrypted: boolean;
    /** With errorCode "ssh_host_key_unverified": the key the SSH server showed, to confirm. */
    hostKey?: SshHostKey;
}

/** SSH settings sent to the API. Secrets: a string replaces, null removes, absent keeps. */
export interface SshSettingsPayload {
    enabled: boolean;
    host?: string | null;
    port?: number | null;
    username?: string | null;
    auth?: SshAuth;
    password?: string | null;
    private_key?: string | null;
    passphrase?: string | null;
    /** The host key fingerprint the user confirmed. */
    trusted_fingerprint?: string | null;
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
    /** Oracle only. */
    oracle_connect_by?: 'service' | 'sid';
    file_path?: string | null;
    ssl_mode?: SslModeValue | null;
    /** PEM text replaces, null removes, absent keeps the stored file. */
    ssl_ca?: string | null;
    ssl_cert?: string | null;
    ssl_key?: string | null;
    ssh?: SshSettingsPayload;
    connect_timeout?: number | null;
    query_timeout?: number | null;
    connection_id?: number | null;
}
