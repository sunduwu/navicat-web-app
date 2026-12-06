<script setup lang="ts">
import { Check } from 'lucide-vue-next';
import { isActionable, type MenuActionItem, type MenuEntry } from '@/types/menu';

defineProps<{
    items: MenuEntry[];
}>();

const emit = defineEmits<{
    close: [];
}>();

function run(item: MenuActionItem): void {
    if (!isActionable(item)) {
        return;
    }

    emit('close');
    item.action?.();
}
</script>

<template>
    <ul role="menu" class="min-w-56 py-1 text-[12.5px]">
        <template v-for="(entry, index) in items" :key="entry.type === 'item' ? entry.id : `${entry.type}-${index}`">
            <li v-if="entry.type === 'separator'" role="separator" class="my-1 border-t border-line" />
            <li
                v-else-if="entry.type === 'heading'"
                role="presentation"
                class="px-3 pt-1.5 pb-0.5 text-[11px] font-semibold tracking-wide text-fg-subtle uppercase"
            >
                {{ entry.label }}
            </li>
            <li v-else role="none">
                <button
                    type="button"
                    role="menuitem"
                    :aria-disabled="!isActionable(entry)"
                    :title="entry.unavailable"
                    :data-menu-id="entry.id"
                    class="flex w-full items-center gap-2 px-3 py-1 text-left outline-none"
                    :class="[
                        isActionable(entry)
                            ? 'cursor-default hover:bg-accent hover:text-accent-fg focus-visible:bg-accent focus-visible:text-accent-fg'
                            : 'cursor-not-allowed text-fg-subtle',
                        entry.danger && isActionable(entry) ? 'text-danger' : '',
                    ]"
                    @click="run(entry)"
                >
                    <span class="flex w-4 shrink-0 justify-center">
                        <Check v-if="entry.checked" class="size-3.5" />
                        <component :is="entry.icon" v-else-if="entry.icon" class="size-3.5" />
                    </span>
                    <span class="flex-1 truncate">{{ entry.label }}</span>
                    <span
                        v-if="entry.unavailable"
                        class="rounded border border-line px-1 text-[10px] leading-4 text-fg-subtle"
                    >
                        {{ entry.unavailable.replace('Available in ', '') }}
                    </span>
                    <kbd v-else-if="entry.shortcut" class="font-sans text-[11px] opacity-70">{{ entry.shortcut }}</kbd>
                </button>
            </li>
        </template>
    </ul>
</template>
