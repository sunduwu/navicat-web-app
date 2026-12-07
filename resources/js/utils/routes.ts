/**
 * Application URLs used by the client. Kept in one place so that renaming a route
 * only requires one change here (mirrors routes/web.php and routes/api.php).
 */
export const routes = {
    workspace: () => '/',
    login: () => '/login',
    loginStore: () => '/login',
    logout: () => '/logout',
    settingsPassword: () => '/settings/password',

    /** Relative to the API client's base URL (/api). */
    api: {
        connections: () => '/connections',
        connection: (id: number) => `/connections/${encodeURIComponent(String(id))}`,
        testSettings: () => '/connections/test',
    },
} as const;
