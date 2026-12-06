/**
 * Application URLs used by the client. Kept in one place so that renaming a route
 * only requires one change here (mirrors routes/web.php).
 */
export const routes = {
    workspace: () => '/',
    login: () => '/login',
    loginStore: () => '/login',
    logout: () => '/logout',
    settingsPassword: () => '/settings/password',
} as const;
