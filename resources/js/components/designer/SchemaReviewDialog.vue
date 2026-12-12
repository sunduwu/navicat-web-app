<script setup lang="ts">
import { LoaderCircle, TriangleAlert } from 'lucide-vue-next';
import { computed, nextTick, onMounted, ref } from 'vue';
import type { SchemaWarning } from '@/types/schema';

/**
 * What the dialog shows: a table designer plan (SchemaPlan), an object editor save plan
 * (ObjectPlan: with the statements that run only if needed) or an action's plan.
 */
export interface ReviewPlan {
    statements: string[];
    warnings: SchemaWarning[];
    atomic: boolean;
    destructive: boolean;
    rebuild?: boolean;
    empty?: boolean;
    /** Run only if a statement after the drop fails, to put the original back. */
    restore?: string[];
    /** Run only if the save created a new overload instead of replacing the old one. */
    dropOldOverload?: string | null;
}

/**
 * Shows the DDL a change will run, with its warnings. In "apply" mode the user confirms
 * it; a destructive warning must be acknowledged first.
 */
const props = defineProps<{ plan: ReviewPlan; mode: 'preview' | 'apply'; applying?: boolean; title?: string }>();

const emit = defineEmits<{ close: []; confirm: [] }>();

const acknowledged = ref(false);
const closeButton = ref<HTMLButtonElement | null>(null);
const canApply = computed(() => !props.applying && (!props.plan.destructive || acknowledged.value));
const terminated = (statements: string[]): string =>
    statements.map((statement) => (statement.trimEnd().endsWith(';') ? statement : `${statement};`)).join('\n\n');
const sql = computed(() => terminated(props.plan.statements));
const restore = computed(() => props.plan.restore ?? []);

onMounted(async () => {
    await nextTick();
    closeButton.value?.focus();
});

function confirm(): void {
    if (canApply.value) {
        emit('confirm');
    }
}
</script>

<template>
    <div class="fixed inset-0 z-50 grid place-items-center bg-black/40 p-4" @keydown.escape="emit('close')" @mousedown.self="emit('close')">
        <div
            role="dialog"
            aria-modal="true"
            aria-labelledby="schema-review-title"
            class="flex max-h-[85vh] w-full max-w-[820px] flex-col rounded-md border border-line-strong bg-surface-2 shadow-2xl"
            data-testid="review-dialog"
        >
            <div class="border-b border-line px-4 py-3">
                <h2 id="schema-review-title" class="text-[13px] font-semibold">
                    {{ title ?? (mode === 'apply' ? 'Apply these schema changes?' : 'SQL preview') }}
                </h2>
                <p v-if="plan.empty" class="mt-0.5 text-[12px] text-fg-muted">There is nothing to change.</p>
                <p v-else-if="plan.atomic" class="mt-0.5 text-[12px] text-fg-muted">
                    {{ plan.statements.length === 1 ? 'One statement.' : `${plan.statements.length} statements, in one transaction: if any fails, none is applied.` }}
                </p>
            </div>

            <div class="min-h-0 flex-1 overflow-auto">
                <div v-if="!plan.atomic && restore.length > 0" class="flex gap-2 border-b border-line bg-warning/10 px-4 py-2 text-[12px]" role="note">
                    <TriangleAlert class="mt-0.5 size-3.5 shrink-0 text-warning" />
                    <p>
                        These {{ plan.statements.length }} statements run one after another and cannot be rolled back. If one fails after the original is
                        dropped, the original is created again (shown below).
                    </p>
                </div>
                <div v-else-if="!plan.atomic" class="flex gap-2 border-b border-line bg-warning/10 px-4 py-2 text-[12px]" role="note">
                    <TriangleAlert class="mt-0.5 size-3.5 shrink-0 text-warning" />
                    <p>
                        These {{ plan.statements.length }} statements run one after another and cannot be rolled back: if one fails, the ones before it stay
                        applied.
                    </p>
                </div>
                <div v-if="plan.rebuild" class="flex gap-2 border-b border-line bg-warning/10 px-4 py-2 text-[12px]" role="note">
                    <TriangleAlert class="mt-0.5 size-3.5 shrink-0 text-warning" />
                    <p>The table will be recreated: its rows are copied into a new table, inside one transaction.</p>
                </div>
                <ul v-if="plan.warnings.length > 0" class="space-y-1 border-b border-line px-4 py-2 text-[12px]" data-testid="review-warnings">
                    <li v-for="(warning, index) in plan.warnings" :key="index" class="flex gap-2" :class="warning.destructive ? 'text-danger' : 'text-fg-muted'">
                        <TriangleAlert class="mt-0.5 size-3.5 shrink-0" />
                        <span>{{ warning.message }}</span>
                    </li>
                </ul>
                <pre class="bg-surface px-4 py-3 font-mono text-[12px] whitespace-pre-wrap" data-testid="review-statements">{{ sql }}</pre>
                <div v-if="plan.dropOldOverload" class="border-t border-line px-4 py-2" data-testid="review-overload">
                    <p class="text-[12px] text-fg-muted">Only if the save created a new overload instead of replacing the old one, the old one is dropped:</p>
                    <pre class="mt-1 font-mono text-[12px] whitespace-pre-wrap">{{ terminated([plan.dropOldOverload]) }}</pre>
                </div>
                <div v-if="restore.length > 0" class="border-t border-line px-4 py-2" data-testid="review-restore">
                    <p class="text-[12px] text-fg-muted">Only if a statement fails after the drop, the original is created again:</p>
                    <pre class="mt-1 font-mono text-[12px] whitespace-pre-wrap">{{ terminated(restore) }}</pre>
                </div>
            </div>

            <div class="flex items-center justify-end gap-2 border-t border-line px-4 py-3 text-[12.5px]">
                <label v-if="mode === 'apply' && plan.destructive" class="mr-auto flex items-center gap-1.5 text-danger">
                    <input v-model="acknowledged" type="checkbox" data-testid="review-ack" />
                    I understand that data will be lost.
                </label>
                <button ref="closeButton" type="button" class="h-7 rounded border border-line bg-surface px-3 hover:bg-hover" :disabled="applying" @click="emit('close')">
                    {{ mode === 'apply' ? 'Back to Editing' : 'Close' }}
                </button>
                <button
                    v-if="mode === 'apply' && !plan.empty"
                    type="button"
                    class="flex h-7 items-center gap-1.5 rounded px-3 font-medium text-white hover:opacity-90 disabled:opacity-50"
                    :class="plan.destructive ? 'bg-danger' : 'bg-accent text-accent-fg'"
                    :disabled="!canApply"
                    data-testid="confirm-apply"
                    @click="confirm"
                >
                    <LoaderCircle v-if="applying" class="size-3.5 animate-spin" /> Apply
                </button>
            </div>
        </div>
    </div>
</template>
