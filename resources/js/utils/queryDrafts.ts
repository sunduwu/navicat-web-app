/**
 * Unsaved SQL of query tabs, kept in localStorage per user and tab so a reload does not
 * lose it (like a desktop editor). Only the text the user typed is stored, never
 * results. Drafts larger than MAX_DRAFT_CHARS are not kept.
 */
export const MAX_DRAFT_CHARS = 262_144;

const PREFIX = 'dbstudio.query-draft.';

function key(owner: string | null, tabId: string): string {
    return `${PREFIX}${owner ?? 'anonymous'}.${tabId}`;
}

export function loadDraft(owner: string | null, tabId: string): string | null {
    try {
        return localStorage.getItem(key(owner, tabId));
    } catch {
        return null;
    }
}

export function saveDraft(owner: string | null, tabId: string, sql: string): void {
    try {
        if (sql === '' || sql.length > MAX_DRAFT_CHARS) {
            localStorage.removeItem(key(owner, tabId));
        } else {
            localStorage.setItem(key(owner, tabId), sql);
        }
    } catch {
        // Quota or storage errors must not break the editor.
    }
}

export function removeDraft(owner: string | null, tabId: string): void {
    try {
        localStorage.removeItem(key(owner, tabId));
    } catch {
        // ignore
    }
}

/** Drop the drafts of this user's tabs that are no longer open. */
export function pruneDrafts(owner: string | null, openTabIds: string[]): void {
    try {
        const prefix = `${PREFIX}${owner ?? 'anonymous'}.`;
        const open = new Set(openTabIds);

        for (let i = localStorage.length - 1; i >= 0; i--) {
            const name = localStorage.key(i);

            if (name?.startsWith(prefix) && !open.has(name.slice(prefix.length))) {
                localStorage.removeItem(name);
            }
        }
    } catch {
        // ignore
    }
}
