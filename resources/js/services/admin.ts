import { http, request } from '@/services/http';
import type { AdminUser, AuditFilters, AuditPage, RoleMatrix, RoleOption, SaveUserPayload, UserConnection } from '@/types/admin';

interface Envelope<T> {
    data: T;
}

const user = (id: number): string => `/admin/users/${id}`;
const userConnection = (owner: number, profile: number): string => `${user(owner)}/connections/${profile}`;

/** Client for the administration API (Phase 9A). The server enforces every rule. */
export const adminApi = {
    users: async (q = ''): Promise<AdminUser[]> => (await request<Envelope<AdminUser[]>>(() => http.get('/admin/users', { params: { q } }))).data,

    createUser: async (payload: SaveUserPayload): Promise<AdminUser> => (await request<Envelope<AdminUser>>(() => http.post('/admin/users', payload))).data,

    updateUser: async (id: number, payload: SaveUserPayload): Promise<AdminUser> => (await request<Envelope<AdminUser>>(() => http.put(user(id), payload))).data,

    deactivate: async (id: number): Promise<AdminUser> => (await request<Envelope<AdminUser>>(() => http.post(`${user(id)}/deactivate`))).data,

    reactivate: async (id: number): Promise<AdminUser> => (await request<Envelope<AdminUser>>(() => http.post(`${user(id)}/reactivate`))).data,

    resetPassword: async (id: number, password: string, confirmation: string): Promise<AdminUser> =>
        (await request<Envelope<AdminUser>>(() => http.post(`${user(id)}/password`, { password, password_confirmation: confirmation }))).data,

    assignableRoles: async (): Promise<RoleOption[]> => (await request<Envelope<RoleOption[]>>(() => http.get('/admin/roles/assignable'))).data,

    userConnections: async (id: number): Promise<UserConnection[]> => (await request<Envelope<UserConnection[]>>(() => http.get(`${user(id)}/connections`))).data,

    changeShare: async (owner: number, profile: number, member: number, access: 'read' | 'write'): Promise<void> => {
        await request(() => http.put(`${userConnection(owner, profile)}/shares/${member}`, { access }));
    },

    revokeShare: async (owner: number, profile: number, member: number): Promise<void> => {
        await request(() => http.delete(`${userConnection(owner, profile)}/shares/${member}`));
    },

    transfer: async (owner: number, profile: number, to: number): Promise<void> => {
        await request(() => http.post(`${userConnection(owner, profile)}/transfer`, { to }));
    },

    roles: (): Promise<RoleMatrix> => request<RoleMatrix>(() => http.get('/admin/roles')),

    saveRole: (role: string, permissions: string[]): Promise<{ added: string[]; removed: string[]; matrix: Record<string, string[]> }> =>
        request(() => http.put(`/admin/roles/${role}`, { permissions })),

    audit: (filters: AuditFilters): Promise<AuditPage> => request<AuditPage>(() => http.get('/admin/audit', { params: filters })),
};
