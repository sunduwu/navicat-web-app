import type { SchemaWarning } from '@/types/schema';

/** The objects the object editor handles (Phase 6B). */
export type ObjectKind = 'view' | 'materialized_view' | 'procedure' | 'function' | 'trigger';

export const OBJECT_KINDS: readonly ObjectKind[] = ['view', 'materialized_view', 'procedure', 'function', 'trigger'];

export function isObjectKind(value: unknown): value is ObjectKind {
    return typeof value === 'string' && (OBJECT_KINDS as readonly string[]).includes(value);
}

/** Where an object is; `name` null for a new object. */
export interface ObjectLocation {
    connectionId: number;
    database: string;
    schema: string | null;
    kind: ObjectKind;
    name: string | null;
    /** Triggers: their table. */
    table: string | null;
    /** Routines: identifies one overload (PostgreSQL oid); otherwise the name. */
    lookupName: string | null;
}

/** What the engine's object editor offers. */
export interface ObjectEditorInfo {
    kinds: ObjectKind[];
    /** Kinds that can be renamed. */
    rename: ObjectKind[];
    /** PostgreSQL: triggers can be enabled and disabled. */
    triggerToggle: boolean;
    maintenance: MaintenanceAction[];
    /** MySQL/MariaDB: the statement may carry DEFINER. */
    definerClause: boolean;
}

export type ParameterMode = 'IN' | 'OUT' | 'INOUT';

export interface RoutineParameter {
    position: number;
    name: string | null;
    mode: ParameterMode;
    type: string;
}

export interface ObjectRead {
    definition: string | null;
    version: string | null;
    info: ObjectEditorInfo;
    /** Null when the routine cannot be run from the form (or the object is no routine). */
    parameters: RoutineParameter[] | null;
}

/** The statements a save runs. */
export interface ObjectPlan {
    statements: string[];
    warnings: SchemaWarning[];
    atomic: boolean;
    /** create | copy | replace | drop_create | temp_swap (MySQL) */
    path: string;
    /** MySQL: run only if a statement after the drop fails, to put the original back. */
    restore: string[];
    /** PostgreSQL: run only if the save created a new overload instead of replacing. */
    dropOldOverload: string | null;
    destructive: boolean;
    planHash: string;
}

/** The plan of an object action or maintenance (dry run). */
export interface ObjectActionPlan {
    statements: string[];
    warnings: SchemaWarning[];
    atomic: boolean;
    destructive: boolean;
}

export interface ObjectReferenceJson {
    database: string;
    schema: string | null;
    kind: ObjectKind;
    name: string;
    table: string | null;
    lookupName: string | null;
}

export interface ObjectSaved {
    result: { status: 'succeeded'; applied: string[]; timeMs: number };
    object: ObjectReferenceJson;
    definition: string | null;
    version: string | null;
}

/** `error.details` of a failed save (422). */
export interface ObjectSaveFailure {
    status: 'failed' | 'partial';
    applied: string[];
    failedIndex: number | null;
    /** MySQL: null when nothing had to be restored, else whether the original came back. */
    restored: boolean | null;
    /** The original definition, when it could not be put back. */
    original: string | null;
}

export type ObjectAction = 'rename' | 'drop' | 'enable' | 'disable' | 'refresh';

export interface ObjectActionResult {
    applied: string[];
    timeMs: number;
    /** Null after a drop. */
    object: ObjectReferenceJson | null;
}

export type MaintenanceAction = 'analyze' | 'optimize' | 'vacuum';
