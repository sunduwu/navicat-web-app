<script setup lang="ts">
import { X } from 'lucide-vue-next';
import { computed, ref, useId } from 'vue';

/**
 * An ordered list of column names (index columns, foreign key columns). With `free`,
 * any name can be typed (the referenced table's columns); otherwise names come from
 * `options`.
 */
const props = withDefaults(defineProps<{ modelValue: string[]; options: string[]; free?: boolean; disabled?: boolean; label: string }>(), {
    free: false,
    disabled: false,
});

const emit = defineEmits<{ 'update:modelValue': [value: string[]] }>();

const listId = useId();
const draft = ref('');
const remaining = computed(() => props.options.filter((option) => !props.modelValue.includes(option)));

function add(name: string): void {
    const value = name.trim() === '' ? '' : name;

    if (value !== '' && !props.modelValue.includes(value)) {
        emit('update:modelValue', [...props.modelValue, value]);
    }

    draft.value = '';
}

function remove(index: number): void {
    emit(
        'update:modelValue',
        props.modelValue.filter((_, i) => i !== index),
    );
}
</script>

<template>
    <div class="flex flex-wrap items-center gap-1" :aria-label="label" role="group">
        <span
            v-for="(name, index) in modelValue"
            :key="name"
            class="inline-flex h-5 items-center gap-0.5 rounded border border-line bg-surface px-1.5 font-mono text-[11.5px]"
        >
            {{ name }}
            <button
                v-if="!disabled"
                type="button"
                class="rounded text-fg-subtle hover:text-fg"
                :aria-label="`Remove ${name} from ${label}`"
                @click="remove(index)"
            >
                <X class="size-3" />
            </button>
        </span>
        <template v-if="!disabled">
            <template v-if="free">
                <input
                    v-model="draft"
                    type="text"
                    class="h-5 w-24 rounded border border-line bg-surface px-1 text-[11.5px]"
                    :list="listId"
                    :aria-label="`Add to ${label}`"
                    placeholder="add…"
                    @keydown.enter.prevent="add(draft)"
                    @change="add(draft)"
                />
                <datalist :id="listId">
                    <option v-for="option in remaining" :key="option" :value="option" />
                </datalist>
            </template>
            <select
                v-else-if="remaining.length > 0"
                class="h-5 rounded border border-line bg-surface px-1 text-[11.5px]"
                :aria-label="`Add to ${label}`"
                value=""
                @change="
                    add(($event.target as HTMLSelectElement).value);
                    ($event.target as HTMLSelectElement).value = '';
                "
            >
                <option value="" disabled>add…</option>
                <option v-for="option in remaining" :key="option" :value="option">{{ option }}</option>
            </select>
        </template>
    </div>
</template>
