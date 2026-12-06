import { computed, readonly, ref } from 'vue';

export type ThemePreference = 'light' | 'dark' | 'system';

export const THEME_STORAGE_KEY = 'dbstudio.theme';

const preference = ref<ThemePreference>('system');
const systemPrefersDark = ref(false);
let initialized = false;

function readStoredPreference(): ThemePreference {
    try {
        const stored = localStorage.getItem(THEME_STORAGE_KEY);

        return stored === 'light' || stored === 'dark' || stored === 'system' ? stored : 'system';
    } catch {
        return 'system';
    }
}

function apply(animate: boolean): void {
    const root = document.documentElement;
    const dark = preference.value === 'dark' || (preference.value === 'system' && systemPrefersDark.value);

    if (animate) {
        root.classList.add('theme-transition');
        window.setTimeout(() => root.classList.remove('theme-transition'), 200);
    }

    root.classList.toggle('dark', dark);
    root.style.colorScheme = dark ? 'dark' : 'light';
}

/**
 * Must run once before mounting. The blade template applies the class pre-paint;
 * this keeps it in sync with OS changes afterwards.
 */
export function initializeTheme(): void {
    if (initialized || typeof window === 'undefined') {
        return;
    }

    initialized = true;
    preference.value = readStoredPreference();

    const media = window.matchMedia('(prefers-color-scheme: dark)');
    systemPrefersDark.value = media.matches;
    media.addEventListener('change', (event) => {
        systemPrefersDark.value = event.matches;
        apply(true);
    });

    apply(false);
}

export function useTheme() {
    const resolved = computed<'light' | 'dark'>(() =>
        preference.value === 'dark' || (preference.value === 'system' && systemPrefersDark.value) ? 'dark' : 'light',
    );

    function setPreference(value: ThemePreference): void {
        preference.value = value;

        try {
            localStorage.setItem(THEME_STORAGE_KEY, value);
        } catch {
            // Storage unavailable (private mode); the choice still applies for this page.
        }

        apply(true);
    }

    function toggle(): void {
        setPreference(resolved.value === 'dark' ? 'light' : 'dark');
    }

    return {
        preference: readonly(preference),
        resolved,
        setPreference,
        toggle,
    };
}
