import { describe, expect, it } from 'vitest';
import { matchesCombo } from '@/composables/useShortcuts';

const key = (init: KeyboardEventInit) => new KeyboardEvent('keydown', init);

describe('matchesCombo', () => {
    it('matches modifiers exactly', () => {
        expect(matchesCombo(key({ key: 'b', ctrlKey: true }), 'Ctrl+B')).toBe(true);
        expect(matchesCombo(key({ key: 'b', metaKey: true }), 'Ctrl+B')).toBe(true);
        expect(matchesCombo(key({ key: 'b', ctrlKey: true, shiftKey: true }), 'Ctrl+B')).toBe(false);
        expect(matchesCombo(key({ key: 'b' }), 'Ctrl+B')).toBe(false);
    });

    it('handles shifted and punctuation keys', () => {
        expect(matchesCombo(key({ key: 'W', altKey: true, shiftKey: true }), 'Alt+Shift+W')).toBe(true);
        expect(matchesCombo(key({ key: ']', altKey: true }), 'Alt+]')).toBe(true);
        expect(matchesCombo(key({ key: ',', ctrlKey: true }), 'Ctrl+,')).toBe(true);
        expect(matchesCombo(key({ key: '/' }), '/')).toBe(true);
        expect(matchesCombo(key({ key: 'F1' }), 'F1')).toBe(true);
    });
});
