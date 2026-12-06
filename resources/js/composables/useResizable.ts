import { onBeforeUnmount, ref, type Ref } from 'vue';

interface ResizableOptions {
    storageKey: string;
    initial: number;
    min: number;
    max: number;
    /** 'x' resizes width from a vertical handle; 'y' resizes height from a horizontal handle. */
    axis?: 'x' | 'y';
    /** When true, dragging towards negative coordinates grows the panel (e.g. bottom panels). */
    invert?: boolean;
}

function clamp(value: number, min: number, max: number): number {
    return Math.min(max, Math.max(min, value));
}

/**
 * Pointer-driven panel resizing with a persisted size.
 */
export function useResizable(options: ResizableOptions): {
    size: Ref<number>;
    resizing: Ref<boolean>;
    startResize: (event: PointerEvent) => void;
    nudge: (delta: number) => void;
    reset: () => void;
} {
    const axis = options.axis ?? 'x';
    const stored = Number(localStorage.getItem(options.storageKey));
    const size = ref(Number.isFinite(stored) && stored > 0 ? clamp(stored, options.min, options.max) : options.initial);
    const resizing = ref(false);

    let origin = 0;
    let startSize = 0;

    function persist(): void {
        localStorage.setItem(options.storageKey, String(Math.round(size.value)));
    }

    function onMove(event: PointerEvent): void {
        const position = axis === 'x' ? event.clientX : event.clientY;
        const delta = (position - origin) * (options.invert ? -1 : 1);
        size.value = clamp(startSize + delta, options.min, options.max);
    }

    function stop(): void {
        resizing.value = false;
        document.body.style.cursor = '';
        document.body.style.userSelect = '';
        window.removeEventListener('pointermove', onMove);
        window.removeEventListener('pointerup', stop);
        persist();
    }

    function startResize(event: PointerEvent): void {
        event.preventDefault();
        resizing.value = true;
        origin = axis === 'x' ? event.clientX : event.clientY;
        startSize = size.value;
        document.body.style.cursor = axis === 'x' ? 'col-resize' : 'row-resize';
        document.body.style.userSelect = 'none';
        window.addEventListener('pointermove', onMove);
        window.addEventListener('pointerup', stop);
    }

    /** Keyboard resizing for accessibility (arrow keys on the handle). */
    function nudge(delta: number): void {
        size.value = clamp(size.value + delta, options.min, options.max);
        persist();
    }

    function reset(): void {
        size.value = options.initial;
        persist();
    }

    onBeforeUnmount(() => {
        if (resizing.value) {
            stop();
        }
    });

    return { size, resizing, startResize, nudge, reset };
}
