import { Activity, Database, FileCode2, FileDown, FilePlus2, FileUp, HardDrive, Info, Keyboard, ScrollText, Settings, ShieldCheck, SquarePlus, SquareTerminal, Table2, TableProperties, Users } from 'lucide-vue-next';
import { type Component, defineAsyncComponent } from 'vue';
import type { TabKind } from '@/types/workspace';

interface TabKindDefinition {
    icon: Component;
    /** Lazily loaded so heavy tab kinds (Monaco editor, data grid) don't bloat the initial bundle. */
    component: Component;
}

/**
 * Maps each tab kind to its view. Adding a new kind = add it to TAB_KINDS and here.
 */
export const tabRegistry: Record<TabKind, TabKindDefinition> = {
    welcome: { icon: Info, component: defineAsyncComponent(() => import('./tabs/WelcomeTab.vue')) },
    engines: { icon: Database, component: defineAsyncComponent(() => import('./tabs/EnginesTab.vue')) },
    shortcuts: { icon: Keyboard, component: defineAsyncComponent(() => import('./tabs/ShortcutsTab.vue')) },
    settings: { icon: Settings, component: defineAsyncComponent(() => import('./tabs/SettingsTab.vue')) },
    structure: { icon: TableProperties, component: defineAsyncComponent(() => import('./tabs/StructureTab.vue')) },
    definition: { icon: FileCode2, component: defineAsyncComponent(() => import('./tabs/ObjectTab.vue')) },
    query: { icon: SquareTerminal, component: defineAsyncComponent(() => import('./tabs/QueryTab.vue')) },
    data: { icon: Table2, component: defineAsyncComponent(() => import('./tabs/TableDataTab.vue')) },
    'new-table': { icon: SquarePlus, component: defineAsyncComponent(() => import('./tabs/NewTableTab.vue')) },
    'new-object': { icon: FilePlus2, component: defineAsyncComponent(() => import('./tabs/NewObjectTab.vue')) },
    exports: { icon: FileDown, component: defineAsyncComponent(() => import('./tabs/ExportsTab.vue')) },
    imports: { icon: FileUp, component: defineAsyncComponent(() => import('./tabs/ImportsTab.vue')) },
    users: { icon: Users, component: defineAsyncComponent(() => import('./tabs/UsersTab.vue')) },
    roles: { icon: ShieldCheck, component: defineAsyncComponent(() => import('./tabs/RolesTab.vue')) },
    audit: { icon: ScrollText, component: defineAsyncComponent(() => import('./tabs/AuditLogTab.vue')) },
    backups: { icon: HardDrive, component: defineAsyncComponent(() => import('./tabs/BackupsTab.vue')) },
    monitor: { icon: Activity, component: defineAsyncComponent(() => import('./tabs/MonitorTab.vue')) },
};

export function tabIcon(kind: TabKind): Component {
    return tabRegistry[kind].icon;
}
