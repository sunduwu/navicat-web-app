import { defineStore } from 'pinia';
import { ref } from 'vue';

export type MessageLevel = 'info' | 'success' | 'warning' | 'error';

export interface AppMessage {
    id: number;
    level: MessageLevel;
    text: string;
    at: Date;
}

const MAX_MESSAGES = 200;

/**
 * Feeds the "Messages" output panel: server flash messages, request failures and
 * workspace events. Later phases push query/execution messages here too.
 */
export const useMessagesStore = defineStore('messages', () => {
    const items = ref<AppMessage[]>([]);
    const unread = ref(0);
    let sequence = 0;

    function push(level: MessageLevel, text: string): void {
        items.value.push({ id: ++sequence, level, text, at: new Date() });

        if (items.value.length > MAX_MESSAGES) {
            items.value.splice(0, items.value.length - MAX_MESSAGES);
        }

        unread.value++;
    }

    function markRead(): void {
        unread.value = 0;
    }

    function clear(): void {
        items.value = [];
        unread.value = 0;
    }

    return { items, unread, push, markRead, clear };
});
