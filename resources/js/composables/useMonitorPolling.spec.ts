import { flushPromises } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { effectScope, ref, type EffectScope } from 'vue';
import { useMonitorPolling } from '@/composables/useMonitorPolling';

let scope: EffectScope;
let visibility: DocumentVisibilityState;

function start(read: (force: boolean) => Promise<boolean | void>, active = ref(true)) {
    return { active, polling: scope.run(() => useMonitorPolling(read, active))! };
}

function setVisibility(value: DocumentVisibilityState): void {
    visibility = value;
    document.dispatchEvent(new Event('visibilitychange'));
}

describe('useMonitorPolling', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        scope = effectScope();
        visibility = 'visible';
        vi.spyOn(document, 'visibilityState', 'get').mockImplementation(() => visibility);
    });

    afterEach(() => {
        scope.stop();
        vi.useRealTimers();
        vi.restoreAllMocks();
    });

    it('reads again 5 s after the last read ended, never twice at once', async () => {
        const finish: (() => void)[] = [];
        const read = vi.fn(() => new Promise<void>((resolve) => finish.push(resolve)));
        const { polling } = start(read);

        expect(read).toHaveBeenCalledTimes(1);
        await vi.advanceTimersByTimeAsync(20_000);
        expect(read).toHaveBeenCalledTimes(1);
        expect(polling.reading.value).toBe(true);

        finish[0]!();
        await flushPromises();
        expect(polling.updatedAt.value).not.toBeNull();
        await vi.advanceTimersByTimeAsync(4_999);
        expect(read).toHaveBeenCalledTimes(1);
        await vi.advanceTimersByTimeAsync(1);
        expect(read).toHaveBeenCalledTimes(2);

        // Asked for while one runs: read once more after it, not beside it.
        void polling.read();
        void polling.refresh();
        expect(read).toHaveBeenCalledTimes(2);
        finish[1]!();
        await flushPromises();
        expect(read).toHaveBeenCalledTimes(3);
        expect(read).toHaveBeenLastCalledWith(true);
    });

    it('does not read while the tab or the page is hidden', async () => {
        const read = vi.fn(async () => undefined);
        const { active } = start(read, ref(false));

        await vi.advanceTimersByTimeAsync(30_000);
        expect(read).not.toHaveBeenCalled();

        active.value = true;
        await flushPromises();
        expect(read).toHaveBeenCalledTimes(1);

        setVisibility('hidden');
        await vi.advanceTimersByTimeAsync(30_000);
        expect(read).toHaveBeenCalledTimes(1);

        setVisibility('visible');
        await flushPromises();
        expect(read).toHaveBeenCalledTimes(2);

        active.value = false;
        await vi.advanceTimersByTimeAsync(30_000);
        expect(read).toHaveBeenCalledTimes(2);
    });

    it('pauses after 10 minutes without activity and says so', async () => {
        const read = vi.fn(async () => undefined);
        const { polling } = start(read);

        await vi.advanceTimersByTimeAsync(9 * 60_000);
        window.dispatchEvent(new KeyboardEvent('keydown', { key: 'a' }));
        await vi.advanceTimersByTimeAsync(9 * 60_000);
        expect(polling.paused.value).toBeNull();

        await vi.advanceTimersByTimeAsync(61_000 + 5_000);
        expect(polling.paused.value).toBe('idle');
        const count = read.mock.calls.length;
        await vi.advanceTimersByTimeAsync(60_000);
        expect(read).toHaveBeenCalledTimes(count);

        await polling.refresh();
        expect(polling.paused.value).toBeNull();
        await vi.advanceTimersByTimeAsync(5_000);
        expect(read).toHaveBeenCalledTimes(count + 2);
    });

    it('stops after an error until Refresh', async () => {
        const read = vi.fn(async () => undefined as void);
        const { polling } = start(read);
        await flushPromises();
        const updated = polling.updatedAt.value;

        read.mockRejectedValueOnce(new Error('The server has gone away'));
        await vi.advanceTimersByTimeAsync(5_000);
        expect(polling.paused.value).toBe('error');
        expect(polling.error.value).toBe('The server has gone away');
        expect(polling.updatedAt.value).toBe(updated);
        await vi.advanceTimersByTimeAsync(60_000);
        expect(read).toHaveBeenCalledTimes(2);

        await polling.refresh();
        expect(polling.error.value).toBeNull();
        expect(polling.paused.value).toBeNull();
    });

    it('a user pause stops the timer; one read on its own keeps the pause', async () => {
        const read = vi.fn(async () => undefined);
        const { polling } = start(read);
        await flushPromises();

        polling.pause();
        await vi.advanceTimersByTimeAsync(30_000);
        expect(read).toHaveBeenCalledTimes(1);

        await polling.read();
        await vi.advanceTimersByTimeAsync(30_000);
        expect(read).toHaveBeenCalledTimes(2);
        expect(polling.paused.value).toBe('user');
    });

    it('nothing runs after the tab is closed', async () => {
        const read = vi.fn(async () => undefined);
        start(read);
        await flushPromises();
        scope.stop();
        await vi.advanceTimersByTimeAsync(30_000);
        setVisibility('visible');
        expect(read).toHaveBeenCalledTimes(1);
    });
});
