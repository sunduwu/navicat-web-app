import { computed, ref, watch, type Ref } from 'vue';
import { ApiError } from '@/services/http';
import { useMessagesStore } from '@/stores/messages';
import { useWorkspaceStore } from '@/stores/workspace';
import type { ExportWorker } from '@/types/exports';

const TAB_INTERVAL_MS = 2_000;
const BACKGROUND_INTERVAL_MS = 10_000;

export interface PolledListOptions<T> {
    load: () => Promise<{ data: T[]; worker: ExportWorker }>;
    /** Whether the worker still has to finish it (the list is then read again on a timer). */
    isPending: (item: T) => boolean;
    /** Called once for each item that was pending and is not any more. */
    report: (item: T) => void;
    /** The workspace tab that shows the list: read often while it is shown. */
    tab: string;
    readError: string;
}

/**
 * A list of background jobs the worker runs (exports, imports). While one is pending the
 * list is read again on a timer: often when its tab is shown, rarely otherwise, and not
 * at all while the page is hidden. Use it inside a Pinia setup store.
 */
export function usePolledList<T extends { id: string }>(options: PolledListOptions<T>) {
    const messages = useMessagesStore();
    const workspace = useWorkspaceStore();

    const items = ref<T[]>([]) as Ref<T[]>;
    const worker = ref<ExportWorker>({ status: 'offline', extensions: [] });
    /** Whether the list was read at least once (until then `worker` means nothing). */
    const loaded = ref(false);
    const error = ref<string | null>(null);

    const pending = computed(() => items.value.filter(options.isPending).length);
    const tabActive = computed(() => workspace.activeTab?.kind === options.tab);
    const pageHidden = ref(false);

    let requestId = 0;
    let timer: ReturnType<typeof setTimeout> | undefined;
    let unwatch: (() => void) | null = null;

    function show(next: T[]): void {
        const waiting = new Set(items.value.filter(options.isPending).map((item) => item.id));
        items.value = next;
        next.filter((item) => waiting.has(item.id) && !options.isPending(item)).forEach(options.report);
    }

    function replace(item: T): void {
        show(items.value.some((known) => known.id === item.id) ? items.value.map((known) => (known.id === item.id ? item : known)) : [item, ...items.value]);
    }

    async function refresh(): Promise<void> {
        const id = ++requestId;

        try {
            const list = await options.load();

            if (id === requestId) {
                worker.value = list.worker;
                loaded.value = true;
                error.value = null;
                show(list.data);
            }
        } catch (caught) {
            if (id === requestId) {
                error.value = caught instanceof ApiError ? caught.message : options.readError;
            }
        } finally {
            if (id === requestId) {
                schedule();
            }
        }
    }

    function schedule(): void {
        clearTimeout(timer);

        if (unwatch && pending.value > 0 && !pageHidden.value) {
            timer = setTimeout(() => void refresh(), tabActive.value ? TAB_INTERVAL_MS : BACKGROUND_INTERVAL_MS);
        }
    }

    function onVisibilityChange(): void {
        pageHidden.value = document.hidden;
    }

    /** Read the list now and keep it current until stopWatching(). */
    function startWatching(): void {
        stopWatching();
        onVisibilityChange();
        document.addEventListener('visibilitychange', onVisibilityChange);
        unwatch = watch([tabActive, pageHidden], ([active, hidden]) => {
            // Shown again: what is on screen may be old.
            if (!hidden && (active || pending.value > 0)) {
                void refresh();
            } else {
                schedule();
            }
        });
        void refresh();
    }

    function stopWatching(): void {
        clearTimeout(timer);
        document.removeEventListener('visibilitychange', onVisibilityChange);
        unwatch?.();
        unwatch = null;
    }

    /** Run a change; a failure is shown in the Messages panel and the list read again. */
    async function attempt(action: () => Promise<void>): Promise<void> {
        try {
            await action();
            // An answer that is still on its way may be older than this change.
            requestId++;
            schedule();
        } catch (caught) {
            messages.push('error', caught instanceof ApiError ? caught.message : 'The request failed.');
            await refresh();
        }
    }

    return { items, worker, loaded, error, pending, refresh, startWatching, stopWatching, replace, attempt };
}
