import { computed, ref } from 'vue';

/** The CREATE statement being edited and the version it was loaded at. */
export function useObjectEditor(initial: string, initialVersion: string | null) {
    const text = ref(initial);
    const baseline = ref(initial);
    const version = ref<string | null>(initialVersion);

    // Trailing whitespace is not a change: the server strips it too.
    const dirty = computed(() => text.value.trimEnd() !== baseline.value.trimEnd());

    function reset(definition: string, newVersion: string | null): void {
        text.value = definition;
        baseline.value = definition;
        version.value = newVersion;
    }

    return { text, dirty, version, reset };
}
