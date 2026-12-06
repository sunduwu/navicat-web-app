import { onBeforeUnmount, onMounted } from 'vue';

export interface Shortcut {
    /** Combination like "Ctrl+B", "Alt+Shift+W", "Alt+ArrowRight", "/". Ctrl matches ⌘ on macOS. */
    keys: string;
    handler: (event: KeyboardEvent) => void;
    /** Fire even when focus is in an input/textarea/contenteditable. */
    allowInInputs?: boolean;
}

interface ParsedCombo {
    key: string;
    ctrl: boolean;
    alt: boolean;
    shift: boolean;
}

export function parseCombo(combo: string): ParsedCombo {
    const parts = combo.split('+').map((part) => part.trim().toLowerCase());
    const key = parts.pop() ?? '';

    return {
        key,
        ctrl: parts.includes('ctrl') || parts.includes('mod'),
        alt: parts.includes('alt'),
        shift: parts.includes('shift'),
    };
}

export function matchesCombo(event: KeyboardEvent, combo: string): boolean {
    const parsed = parseCombo(combo);
    const ctrl = event.ctrlKey || event.metaKey;

    return (
        event.key.toLowerCase() === parsed.key &&
        ctrl === parsed.ctrl &&
        event.altKey === parsed.alt &&
        event.shiftKey === parsed.shift
    );
}

function isEditable(target: EventTarget | null): boolean {
    if (!(target instanceof HTMLElement)) {
        return false;
    }

    return target.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName);
}

/**
 * Registers global keyboard shortcuts for the lifetime of the calling component.
 */
export function useShortcuts(shortcuts: Shortcut[]): void {
    function onKeydown(event: KeyboardEvent): void {
        for (const shortcut of shortcuts) {
            if (!shortcut.allowInInputs && isEditable(event.target)) {
                continue;
            }

            if (matchesCombo(event, shortcut.keys)) {
                event.preventDefault();
                shortcut.handler(event);

                return;
            }
        }
    }

    onMounted(() => window.addEventListener('keydown', onKeydown));
    onBeforeUnmount(() => window.removeEventListener('keydown', onKeydown));
}
