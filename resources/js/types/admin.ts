import type { ConnectionAccess } from '@/types';

/** Phase 9A: what the administration tabs exchange with /api/admin. */
export interface AdminUser {
    id: number;
    name: string;
    email: string;
    role: string;
    roleLabel: string;
    active: boolean;
    lastLoginAt: string | null;
    mustChangePassword: boolean;
}

export interface RoleOption {
    value: string;
    label: string;
}

export interface SaveUserPayload {
    name: string;
    email: string;
    role: string;
    password?: string;
    password_confirmation?: string;
}

export interface RoleMatrix {
    roles: (RoleOption & { editable: boolean })[];
    permissions: RoleOption[];
    /** Role value → permission values. */
    matrix: Record<string, string[]>;
    /** Only the Super Administrator saves. */
    canEdit: boolean;
}

export interface UserConnectionShare {
    userId: number;
    name: string;
    access: Exclude<ConnectionAccess, 'owner'>;
}

export interface UserConnection {
    id: number;
    name: string;
    engine: string;
    type: string;
    host: string | null;
    shares: UserConnectionShare[];
}

export type AuditContextValue = string | number | boolean | null;

export interface AuditEntry {
    id: number;
    occurredAt: string;
    user: { id: number; name: string } | null;
    action: string;
    ip: string | null;
    connection: { id: number; name: string | null } | null;
    subject: { type: string; id: number | null } | null;
    context: Record<string, AuditContextValue>;
}

export interface AuditFilters {
    user?: number | null;
    action?: string;
    connection?: number | null;
    from?: string;
    to?: string;
    page?: number;
}

export interface AuditPage {
    data: AuditEntry[];
    meta: { page: number; lastPage: number; total: number };
}
