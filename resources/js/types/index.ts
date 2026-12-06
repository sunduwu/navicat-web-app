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

/** Saved connection summary — populated from Phase 2. Never contains secrets. */
export interface ConnectionSummary {
    id: number;
    name: string;
    type: string;
    color: string | null;
    folder: string | null;
}
