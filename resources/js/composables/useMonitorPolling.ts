import { onScopeDispose, readonly, ref, shallowRef, watch, type Ref } from 'vue';

/** From the end of one read to the start of the next. */
export const REFRESH_MS = 5_000;
/** An open monitor must not keep a signed-in session alive for ever. */
export const IDLE_MS = 10 * 60_000;

const ACTIVITY = ['pointerdown', 'pointermove', 'keydown', 'wheel'] as const;

export type MonitorPause = 'user' | 'idle' | 'error';

/**
 * Reads again and again while the tab and the page are shown (Phase 9C), never twice at
 * once. `read` gets whether the user asked for it, and answers false when it had nothing
 * to read.
 */
export function useMonitorPolling(read: (force: boolean) => Promise<boolean | void>, active: Ref<boolean>) {
    const paused = ref<MonitorPause | null>(null);
    const reading = ref(false);
    const updatedAt = shallowRef<Date | null>(null);
    const error = ref<string | null>(null);

    let timer: ReturnType<typeof setTimeout> | undefined;
    let lastActivity = Date.now();
    let running: Promise<void> | null = null;
    /** Asked for while a read runs: null, or whether the user asked. */
    let again: boolean | null = null;
    let disposed = false;

    const wanted = (): boolean => !disposed && active.value && paused.value === null && document.visibilityState !== 'hidden';

    function schedule(): void {
        clearTimeout(timer);

        if (wanted()) {
            timer = setTimeout(tick, REFRESH_MS);
        }
    }

    function tick(): void {
        if (Date.now() - lastActivity >= IDLE_MS) {
            paused.value = 'idle';
        } else if (wanted()) {
            void run(false);
        }
    }

    async function readOnce(force: boolean): Promise<void> {
        try {
            if ((await read(force)) !== false) {
                updatedAt.value = new Date();
            }
            error.value = null;
            if (paused.value === 'error') {
                paused.value = null;
            }
        } catch (exception) {
            error.value = exception instanceof Error ? exception.message : 'The server could not be read.';
            paused.value = 'error';
        }
    }

    function run(force: boolean): Promise<void> {
        clearTimeout(timer);

        if (running) {
            again = again === true || force;

            return running;
        }

        reading.value = true;
        running = (async () => {
            let next: boolean | null = force;

            while (next !== null && !disposed) {
                await readOnce(next);
                next = again;
                again = null;
            }
            running = null;
            reading.value = false;
            schedule();
        })();

        return running;
    }

    /** Shown again: read at once; a read that still runs goes on to the next one by itself. */
    function onShown(): void {
        lastActivity = Date.now();
        if (wanted() && !running) {
            void run(false);
        }
    }

    function pause(): void {
        paused.value = 'user';
        clearTimeout(timer);
    }

    /** Reads now; also ends any pause. */
    function refresh(): Promise<void> {
        lastActivity = Date.now();
        paused.value = null;

        return run(true);
    }

    function onActivity(): void {
        lastActivity = Date.now();
    }

    function onVisibility(): void {
        if (document.visibilityState === 'hidden') {
            clearTimeout(timer);
        } else {
            onShown();
        }
    }

    watch(
        active,
        (shown) => {
            if (shown) {
                onShown();
            } else {
                clearTimeout(timer);
            }
        },
        { immediate: true },
    );
    ACTIVITY.forEach((event) => window.addEventListener(event, onActivity, { passive: true }));
    document.addEventListener('visibilitychange', onVisibility);

    onScopeDispose(() => {
        disposed = true;
        clearTimeout(timer);
        ACTIVITY.forEach((event) => window.removeEventListener(event, onActivity));
        document.removeEventListener('visibilitychange', onVisibility);
    });

    return { paused: readonly(paused), reading: readonly(reading), updatedAt, error: readonly(error), pause, refresh, read: () => run(false) };
}
