import { describe, expect, it } from 'vitest';
import { useObjectEditor } from '@/composables/useObjectEditor';

describe('useObjectEditor', () => {
    it('is dirty after an edit and clean after a reset', () => {
        const editor = useObjectEditor('CREATE VIEW v AS SELECT 1', 'v1');

        expect(editor.dirty.value).toBe(false);
        editor.text.value = 'CREATE VIEW v AS SELECT 2';
        expect(editor.dirty.value).toBe(true);

        editor.reset('CREATE VIEW v AS SELECT 2', 'v2');
        expect(editor.dirty.value).toBe(false);
        expect(editor.version.value).toBe('v2');
    });

    it('ignores trailing whitespace when deciding whether the text changed', () => {
        const editor = useObjectEditor('CREATE VIEW v AS SELECT 1', null);

        editor.text.value = 'CREATE VIEW v AS SELECT 1\n\n';
        expect(editor.dirty.value).toBe(false);
    });
});
