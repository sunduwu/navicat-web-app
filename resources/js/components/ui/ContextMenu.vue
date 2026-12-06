<script setup lang="ts">
import { nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import MenuList from '@/components/ui/MenuList.vue';
import { useContextMenu } from '@/composables/useContextMenu';

const { state, hide } = useContextMenu();
const panel = ref<HTMLElement | null>(null);
const position = ref({ left: 0, top: 0 });

watch(
    () => [state.open, state.x, state.y] as const,
    async ([open]) => {
        if (!open) {
            return;
        }

        position.value = { left: state.x, top: state.y };
        await nextTick();

        // Keep the menu inside the viewport.
        const rect = panel.value?.getBoundingClientRect();

        if (rect) {
            position.value = {
                left: Math.min(state.x, window.innerWidth - rect.width - 4),
                top: Math.min(state.y, window.innerHeight - rect.height - 4),
            };
        }

        panel.value?.querySelector<HTMLElement>('[role="menuitem"]:not([aria-disabled="true"])')?.focus();
    },
);

function onPointerDown(event: PointerEvent): void {
    if (state.open && panel.value && !panel.value.contains(event.target as Node)) {
        hide();
    }
}

function onKeydown(event: KeyboardEvent): void {
    if (!state.open) {
        return;
    }

    if (event.key === 'Escape') {
        hide();

        return;
    }

    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        event.preventDefault();
        const items = [...(panel.value?.querySelectorAll<HTMLElement>('[role="menuitem"]:not([aria-disabled="true"])') ?? [])];
        const current = items.indexOf(document.activeElement as HTMLElement);
        const next = event.key === 'ArrowDown' ? (current + 1) % items.length : (current - 1 + items.length) % items.length;
        items[next]?.focus();
    }
}

onMounted(() => {
    window.addEventListener('pointerdown', onPointerDown, true);
    window.addEventListener('keydown', onKeydown);
    window.addEventListener('blur', hide);
    window.addEventListener('resize', hide);
});

onBeforeUnmount(() => {
    window.removeEventListener('pointerdown', onPointerDown, true);
    window.removeEventListener('keydown', onKeydown);
    window.removeEventListener('blur', hide);
    window.removeEventListener('resize', hide);
});
</script>

<template>
    <Teleport to="body">
        <div
            v-if="state.open"
            ref="panel"
            class="fixed z-50 rounded-md border border-line-strong bg-surface shadow-xl shadow-black/15"
            :style="{ left: `${position.left}px`, top: `${position.top}px` }"
            @contextmenu.prevent
        >
            <MenuList :items="state.items" @close="hide" />
        </div>
    </Teleport>
</template>
