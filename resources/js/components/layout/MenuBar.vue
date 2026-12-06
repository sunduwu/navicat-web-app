<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { ChevronDown, Database, Moon, Sun } from 'lucide-vue-next';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import MenuList from '@/components/ui/MenuList.vue';
import { useAppCommands } from '@/composables/useAppCommands';
import { useTheme } from '@/composables/useTheme';
import type { MenuEntry } from '@/types/menu';

const page = usePage();
const { menus, commands, item } = useAppCommands();
const theme = useTheme();

const root = ref<HTMLElement | null>(null);
const openMenu = ref<string | null>(null);

const user = computed(() => page.props.auth.user);
const initials = computed(() =>
    (user.value?.name ?? '?')
        .split(/\s+/)
        .map((part) => part[0])
        .join('')
        .slice(0, 2)
        .toUpperCase(),
);

const userMenu = computed<MenuEntry[]>(() => [
    { type: 'heading', label: user.value?.email ?? '' },
    item(commands.openSettings),
    { type: 'separator' },
    item(commands.logout),
]);

function toggle(id: string): void {
    openMenu.value = openMenu.value === id ? null : id;
}

function hoverSwitch(id: string): void {
    if (openMenu.value !== null && openMenu.value !== id) {
        openMenu.value = id;
    }
}

function close(): void {
    openMenu.value = null;
}

function onPointerDown(event: PointerEvent): void {
    if (root.value && !root.value.contains(event.target as Node)) {
        close();
    }
}

function onKeydown(event: KeyboardEvent): void {
    if (event.key === 'Escape') {
        close();
    }
}

onMounted(() => {
    window.addEventListener('pointerdown', onPointerDown, true);
    window.addEventListener('keydown', onKeydown);
});

onBeforeUnmount(() => {
    window.removeEventListener('pointerdown', onPointerDown, true);
    window.removeEventListener('keydown', onKeydown);
});
</script>

<template>
    <header ref="root" class="flex h-8 shrink-0 items-center border-b border-line bg-chrome px-2 select-none">
        <div class="mr-3 flex items-center gap-1.5 font-semibold">
            <Database class="size-4 text-accent" />
            <span class="text-[13px]">{{ page.props.app.name }}</span>
        </div>

        <nav class="flex items-center" role="menubar" aria-label="Main menu">
            <div v-for="menu in menus" :key="menu.id" class="relative">
                <button
                    type="button"
                    role="menuitem"
                    aria-haspopup="menu"
                    :aria-expanded="openMenu === menu.id"
                    class="rounded px-2 py-0.5 text-[12.5px] hover:bg-hover"
                    :class="openMenu === menu.id ? 'bg-hover' : ''"
                    @click="toggle(menu.id)"
                    @mouseenter="hoverSwitch(menu.id)"
                >
                    {{ menu.label }}
                </button>
                <div
                    v-if="openMenu === menu.id"
                    class="absolute top-full left-0 z-40 mt-0.5 rounded-md border border-line-strong bg-surface shadow-xl shadow-black/15"
                >
                    <MenuList :items="menu.items" @close="close" />
                </div>
            </div>
        </nav>

        <div class="ml-auto flex items-center gap-1">
            <button
                type="button"
                class="grid size-6 place-items-center rounded hover:bg-hover"
                :title="`Switch to ${theme.resolved.value === 'dark' ? 'light' : 'dark'} theme (Ctrl+Shift+L)`"
                :aria-label="`Switch to ${theme.resolved.value === 'dark' ? 'light' : 'dark'} theme`"
                @click="theme.toggle()"
            >
                <Sun v-if="theme.resolved.value === 'dark'" class="size-3.5" />
                <Moon v-else class="size-3.5" />
            </button>

            <div class="relative">
                <button
                    type="button"
                    class="flex items-center gap-1.5 rounded py-0.5 pr-1 pl-0.5 hover:bg-hover"
                    :class="openMenu === 'user' ? 'bg-hover' : ''"
                    aria-haspopup="menu"
                    :aria-expanded="openMenu === 'user'"
                    data-testid="user-menu"
                    @click="toggle('user')"
                >
                    <span
                        class="grid size-5 place-items-center rounded-full bg-accent text-[10px] font-semibold text-accent-fg"
                    >
                        {{ initials }}
                    </span>
                    <span class="text-[12px]">{{ user?.name }}</span>
                    <ChevronDown class="size-3 opacity-60" />
                </button>
                <div
                    v-if="openMenu === 'user'"
                    class="absolute top-full right-0 z-40 mt-0.5 rounded-md border border-line-strong bg-surface shadow-xl shadow-black/15"
                >
                    <MenuList :items="userMenu" @close="close" />
                </div>
            </div>
        </div>
    </header>
</template>
