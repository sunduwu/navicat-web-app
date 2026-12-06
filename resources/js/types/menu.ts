import type { Component } from 'vue';

export interface MenuActionItem {
    type: 'item';
    id: string;
    label: string;
    icon?: Component;
    shortcut?: string;
    checked?: boolean;
    /** When set, the item is rendered disabled with this explanation (e.g. "Available in Phase 2"). */
    unavailable?: string;
    disabled?: boolean;
    danger?: boolean;
    action?: () => void;
}

export interface MenuSeparator {
    type: 'separator';
}

export interface MenuHeading {
    type: 'heading';
    label: string;
}

export type MenuEntry = MenuActionItem | MenuSeparator | MenuHeading;

export interface MenuDefinition {
    id: string;
    label: string;
    items: MenuEntry[];
}

export function isActionable(entry: MenuEntry): entry is MenuActionItem {
    return entry.type === 'item' && !entry.disabled && !entry.unavailable && entry.action !== undefined;
}
