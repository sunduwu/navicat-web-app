<script setup lang="ts">
import { CircleCheck, CircleX, LoaderCircle, PlugZap, ShieldAlert, X } from 'lucide-vue-next';
import { computed, nextTick, reactive, ref, watch } from 'vue';
import ConnectionSshSection from '@/components/dialogs/ConnectionSshSection.vue';
import { connectionsApi } from '@/services/connections';
import { ApiError } from '@/services/http';
import { useConnectionsStore } from '@/stores/connections';
import type { ConnectionProfile, ConnectionSettingsPayload, ConnectionTestResult, DatabaseEngine, SshSettingsPayload, SslModeValue } from '@/types';
import { blankSsh, type SshFormState } from '@/utils/sshForm';

const props = defineProps<{
    engines: DatabaseEngine[];
}>();

const store = useConnectionsStore();

const COLORS = ['#1f6feb', '#1a7f37', '#9a6700', '#cf222e', '#8250df', '#0a7ea4', '#6e7781'];

interface FormState {
    name: string;
    color: string | null;
    folder: string;
    type: string;
    host: string;
    port: string;
    username: string;
    password: string;
    clearPassword: boolean;
    database: string;
    /** Oracle: whether "database" is a service name or a SID. */
    oracleConnectBy: 'service' | 'sid';
    filePath: string;
    sslMode: SslModeValue;
    connectTimeout: string;
    queryTimeout: string;
}

const form = reactive<FormState>(blankForm());
const errors = ref<Record<string, string>>({});
const generalError = ref<string | null>(null);
const saving = ref(false);
const testing = ref(false);
const testResult = ref<ConnectionTestResult | null>(null);
const nameInput = ref<HTMLInputElement | null>(null);

const editing = computed<ConnectionProfile | null>(() => store.dialog.profile);
const engine = computed(() => props.engines.find((candidate) => candidate.type === form.type));
const fileBased = computed(() => engine.value?.fileBased ?? false);
const availableEngines = computed(() => props.engines.filter((candidate) => candidate.available));
const unavailableEngines = computed(() => props.engines.filter((candidate) => !candidate.available));

const MODE_LABELS: Record<SslModeValue, string> = {
    prefer: 'Prefer (use TLS when the server offers it)',
    disable: 'Disable',
    require: 'Require (encrypt, no certificate check)',
    verify_ca: 'Verify CA (check the certificate)',
    verify_full: 'Verify full (check the certificate and host name)',
};

const MODE_HELP: Record<SslModeValue, string> = {
    prefer: 'Encrypts when the server offers TLS, otherwise connects in plain text. It checks nothing.',
    disable: 'Never encrypts.',
    require: 'Always encrypts and fails if the server has no TLS. It does not check the certificate, so it cannot tell the real server from an impostor.',
    verify_ca: 'Encrypts and checks that the server certificate was signed by the CA certificate below. It does not check the host name.',
    verify_full: 'Encrypts, checks the server certificate against the CA, and checks that the certificate names the host name above.',
};

const sslModes = computed<{ value: SslModeValue; label: string }[]>(() => {
    if (fileBased.value) {
        return [{ value: 'disable', label: 'Not applicable' }];
    }

    const offered = engine.value?.sslModes ?? ['disable'];
    // The default first: prefer where it exists, require on engines without it (SQL Server).
    const first = offered.includes('prefer') ? 'prefer' : offered.includes('require') ? 'require' : offered[0];
    const ordered = [first, ...offered.filter((mode) => mode !== first)].filter((mode): mode is SslModeValue => mode !== undefined);

    return ordered.map((value) => ({ value, label: MODE_LABELS[value] }));
});

type TlsField = 'ca' | 'cert' | 'key';

interface TlsChange {
    action: 'keep' | 'replace' | 'remove';
    text: string;
    name: string;
}

const TLS_FIELDS: { field: TlsField; label: string; accept: string }[] = [
    { field: 'ca', label: 'CA certificate', accept: '.pem,.crt,.cer' },
    { field: 'cert', label: 'Client certificate', accept: '.pem,.crt,.cer' },
    { field: 'key', label: 'Client key', accept: '.pem,.key' },
];

const MAX_TLS_BYTES = 65536;
const tls = reactive<Record<TlsField, TlsChange>>(blankTls());
const tlsErrors = ref<Partial<Record<TlsField, string>>>({});
const tlsFiles = computed(() => !fileBased.value && (engine.value?.sslFiles ?? false));
const showTlsFiles = computed(() => tlsFiles.value && form.sslMode !== 'disable');
const sslHelp = computed(() => (fileBased.value ? '' : MODE_HELP[form.sslMode]));

const ssh = reactive<SshFormState>(blankSsh());
const sshOffered = computed(() => !fileBased.value && (engine.value?.ssh ?? false));
/** The SSH server showed a key that is not trusted yet: the user compares and trusts it. */
const unverifiedKey = computed(() => (testResult.value?.errorCode === 'ssh_host_key_unverified' ? (testResult.value.hostKey ?? null) : null));

function sshPayload(): SshSettingsPayload {
    if (!ssh.enabled) {
        return { enabled: false };
    }

    const settings: SshSettingsPayload = {
        enabled: true,
        host: ssh.host.trim(),
        port: toInt(ssh.port),
        username: ssh.username.trim(),
        auth: ssh.auth,
    };
    const secrets = ssh.auth === 'password' ? ({ password: ssh.password } as const) : ({ private_key: ssh.privateKey, passphrase: ssh.passphrase } as const);

    for (const [field, change] of Object.entries(secrets)) {
        if (change.action !== 'keep') {
            settings[field as 'password' | 'private_key' | 'passphrase'] = change.action === 'replace' ? change.text : null;
        }
    }

    if (ssh.trustedFingerprint !== null) {
        settings.trusted_fingerprint = ssh.trustedFingerprint;
    }

    return settings;
}

async function trustHostKey(): Promise<void> {
    if (unverifiedKey.value) {
        ssh.trustedFingerprint = unverifiedKey.value.fingerprint;
        await test();
    }
}

async function forgetHostKey(): Promise<void> {
    const id = editing.value?.id;

    if (id === undefined) {
        return;
    }

    try {
        await store.forgetHostKey(id);
        ssh.trustedFingerprint = null;
    } catch (error) {
        applyError(error);
    }
}

watch(
    () => [ssh.host, ssh.port],
    () => {
        ssh.trustedFingerprint = null;
    },
);

function blankTls(): Record<TlsField, TlsChange> {
    return {
        ca: { action: 'keep', text: '', name: '' },
        cert: { action: 'keep', text: '', name: '' },
        key: { action: 'keep', text: '', name: '' },
    };
}

/** What is stored for a field, as the dialog may show it (never the content). */
function storedTls(field: TlsField): string | null {
    const ssl = editing.value?.ssl;

    if (!ssl) {
        return null;
    }

    if (field === 'key') {
        return ssl.hasKey ? 'A key is stored.' : null;
    }

    const info = ssl[field];

    return info ? `${info.subject} · expires ${info.expiresAt.slice(0, 10)}` : null;
}

async function chooseTls(field: TlsField, event: Event): Promise<void> {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0];

    if (!file) {
        return;
    }

    if (file.size > MAX_TLS_BYTES) {
        tlsErrors.value = { ...tlsErrors.value, [field]: 'The file is larger than 64 KB.' };
        return;
    }

    tls[field] = { action: 'replace', text: await file.text(), name: file.name };
    tlsErrors.value = { ...tlsErrors.value, [field]: undefined };
}

function removeTls(field: TlsField): void {
    tls[field] = { action: 'remove', text: '', name: '' };
}

function keepTls(field: TlsField): void {
    tls[field] = { action: 'keep', text: '', name: '' };
}

function blankForm(): FormState {
    return {
        name: '',
        color: null,
        folder: '',
        type: '',
        host: 'localhost',
        port: '',
        username: '',
        password: '',
        clearPassword: false,
        database: '',
        oracleConnectBy: 'service',
        filePath: '',
        sslMode: 'prefer',
        connectTimeout: '10',
        queryTimeout: '30',
    };
}

function fill(profile: ConnectionProfile | null): void {
    Object.assign(form, blankForm());
    Object.assign(tls, blankTls());
    Object.assign(ssh, blankSsh(profile?.ssh ?? null));
    tlsErrors.value = {};
    errors.value = {};
    generalError.value = null;
    testResult.value = null;

    if (profile === null) {
        form.type = availableEngines.value[0]?.type ?? '';
        return;
    }

    Object.assign(form, {
        name: profile.name,
        color: profile.color,
        folder: profile.folder ?? '',
        type: profile.type,
        host: profile.host ?? '',
        port: profile.port === null ? '' : String(profile.port),
        username: profile.username ?? '',
        database: profile.database ?? '',
        oracleConnectBy: profile.oracleConnectBy ?? 'service',
        filePath: profile.filePath ?? '',
        sslMode: profile.sslMode,
        connectTimeout: String(profile.connectTimeout),
        queryTimeout: String(profile.queryTimeout),
    });
}

watch(
    () => store.dialog.open,
    async (open) => {
        if (open) {
            fill(store.dialog.profile);
            await nextTick();
            nameInput.value?.focus();
        } else {
            // Do not keep a typed password or a chosen key in memory after closing.
            form.password = '';
            Object.assign(tls, blankTls());
            Object.assign(ssh, blankSsh());
        }
    },
    { immediate: true },
);

watch(
    () => form.type,
    () => {
        if (!sslModes.value.some((mode) => mode.value === form.sslMode)) {
            form.sslMode = sslModes.value[0]?.value ?? 'disable';
        }

        testResult.value = null;
    },
);

const isOracle = computed(() => form.type === 'oracle');
const databaseLabel = computed(() => (isOracle.value ? (form.oracleConnectBy === 'sid' ? 'SID' : 'Service name') : 'Default database'));

const toInt = (value: string): number | null => (value.trim() === '' ? null : Number.parseInt(value, 10));

function payload(forTest: boolean): ConnectionSettingsPayload {
    const settings: ConnectionSettingsPayload = fileBased.value
        ? { type: form.type, file_path: form.filePath.trim(), ssl_mode: 'disable' }
        : {
              type: form.type,
              host: form.host.trim(),
              port: toInt(form.port),
              username: form.username.trim(),
              // Sent untrimmed; empty means "keep the saved password" when editing.
              password: form.password === '' ? null : form.password,
              database: form.database.trim() === '' ? null : form.database.trim(),
              ssl_mode: form.sslMode,
          };

    if (isOracle.value) {
        settings.oracle_connect_by = form.oracleConnectBy;
    }

    if (tlsFiles.value) {
        for (const { field } of TLS_FIELDS) {
            const change = tls[field];

            if (change.action !== 'keep') {
                settings[`ssl_${field}`] = change.action === 'replace' ? change.text : null;
            }
        }
    }

    if (sshOffered.value) {
        settings.ssh = sshPayload();
    }

    settings.connect_timeout = toInt(form.connectTimeout);
    settings.query_timeout = toInt(form.queryTimeout);

    if (forTest) {
        settings.connection_id = editing.value?.id ?? null;
        return settings;
    }

    return {
        ...settings,
        name: form.name.trim(),
        color: form.color,
        folder: form.folder.trim() === '' ? null : form.folder.trim(),
        clear_password: !fileBased.value && form.clearPassword && form.password === '',
    };
}

function applyError(error: unknown): void {
    if (error instanceof ApiError && error.code === 'validation_failed') {
        errors.value = Object.fromEntries(Object.entries(error.fieldErrors).map(([field, list]) => [field, list[0] ?? '']));
        generalError.value = null;
    } else {
        generalError.value = error instanceof ApiError ? error.message : 'Unexpected error.';
    }
}

/**
 * Phase 9A (also enforced by the server): a saved password is only sent where it was typed
 * for. Changing the engine, server, port or user name needs it typed again.
 */
const PASSWORD_AGAIN = 'Type the password again: the server or user name changed.';

function passwordNeededAgain(): boolean {
    const profile = editing.value;
    if (!profile || fileBased.value || !profile.hasPassword || form.password !== '' || form.clearPassword) {
        return false;
    }

    return (
        form.type !== profile.type ||
        form.host.trim() !== (profile.host ?? '') ||
        form.port.trim() !== (profile.port === null ? '' : String(profile.port)) ||
        form.username.trim() !== (profile.username ?? '')
    );
}

function refusedForPassword(): boolean {
    if (!passwordNeededAgain()) {
        return false;
    }
    errors.value = { password: PASSWORD_AGAIN };

    return true;
}

async function test(): Promise<void> {
    testResult.value = null;
    errors.value = {};
    generalError.value = null;
    if (refusedForPassword()) {
        return;
    }
    testing.value = true;

    try {
        testResult.value = await connectionsApi.testSettings(payload(true));
    } catch (error) {
        applyError(error);
    } finally {
        testing.value = false;
    }
}

async function save(): Promise<void> {
    errors.value = {};
    generalError.value = null;
    if (refusedForPassword()) {
        return;
    }
    saving.value = true;

    try {
        await store.save(payload(false), editing.value?.id ?? null);
        store.closeDialog();
    } catch (error) {
        applyError(error);
    } finally {
        saving.value = false;
    }
}

const fieldError = (field: string): string | undefined => errors.value[field];
const inputClass =
    'h-7 w-full rounded border border-line bg-surface px-2 text-[12.5px] focus:border-accent focus:outline-none disabled:opacity-60';
</script>

<template>
    <div
        v-if="store.dialog.open"
        class="fixed inset-0 z-50 grid place-items-center bg-black/40 p-4"
        @keydown.escape="store.closeDialog()"
        @mousedown.self="store.closeDialog()"
    >
        <form
            role="dialog"
            aria-modal="true"
            aria-labelledby="connection-dialog-title"
            class="flex max-h-full w-full max-w-[560px] flex-col overflow-hidden rounded-md border border-line-strong bg-surface-2 shadow-2xl"
            novalidate
            @submit.prevent="save"
        >
            <header class="flex h-9 shrink-0 items-center gap-2 border-b border-line bg-chrome px-3">
                <PlugZap class="size-4 text-accent" />
                <h2 id="connection-dialog-title" class="text-[13px] font-semibold">
                    {{ editing ? `Edit Connection — ${editing.name}` : 'New Connection' }}
                </h2>
                <button
                    type="button"
                    class="ml-auto grid size-6 place-items-center rounded text-fg-muted hover:bg-hover hover:text-fg"
                    aria-label="Close"
                    @click="store.closeDialog()"
                >
                    <X class="size-4" />
                </button>
            </header>

            <div class="min-h-0 flex-1 space-y-4 overflow-auto p-4 text-[12.5px]">
                <section class="grid grid-cols-[120px_1fr] items-center gap-x-3 gap-y-2">
                    <label for="cd-type" class="text-fg-muted">Database type</label>
                    <div>
                        <select id="cd-type" v-model="form.type" :class="inputClass">
                            <option v-for="option in availableEngines" :key="option.type" :value="option.type">
                                {{ option.label }}{{ option.verified ? '' : ' — untested on a real server' }}
                            </option>
                            <optgroup v-if="unavailableEngines.length > 0" label="Not available">
                                <option v-for="option in unavailableEngines" :key="option.type" :value="option.type" disabled>
                                    {{ option.label }} —
                                    {{ option.driverRegistered ? `PHP extension ${option.requiredExtension} missing` : `Phase ${option.plannedPhase}` }}
                                </option>
                            </optgroup>
                        </select>
                        <p v-if="engine && !engine.verified" data-test="engine-untested" class="mt-1 text-[11.5px] text-warning">
                            This driver is untested on a real server: it was built without one to test against.
                        </p>
                        <p v-if="fieldError('type')" class="mt-1 text-[11.5px] text-danger">{{ fieldError('type') }}</p>
                    </div>

                    <label for="cd-name" class="text-fg-muted">Connection name</label>
                    <div>
                        <input id="cd-name" ref="nameInput" v-model="form.name" :class="inputClass" maxlength="100" autocomplete="off" required />
                        <p v-if="fieldError('name')" class="mt-1 text-[11.5px] text-danger">{{ fieldError('name') }}</p>
                    </div>

                    <span class="text-fg-muted">Colour</span>
                    <div class="flex items-center gap-1.5" role="radiogroup" aria-label="Colour">
                        <button
                            type="button"
                            class="grid size-5 place-items-center rounded-full border border-line text-[10px] text-fg-subtle"
                            :class="form.color === null ? 'ring-2 ring-accent' : ''"
                            role="radio"
                            :aria-checked="form.color === null"
                            aria-label="No colour"
                            @click="form.color = null"
                        >
                            ∅
                        </button>
                        <button
                            v-for="color in COLORS"
                            :key="color"
                            type="button"
                            class="size-5 rounded-full border border-black/10"
                            :class="form.color === color ? 'ring-2 ring-accent ring-offset-1 ring-offset-surface-2' : ''"
                            :style="{ backgroundColor: color }"
                            role="radio"
                            :aria-checked="form.color === color"
                            :aria-label="`Colour ${color}`"
                            @click="form.color = color"
                        />
                    </div>

                    <label for="cd-folder" class="text-fg-muted">Folder</label>
                    <div>
                        <input id="cd-folder" v-model="form.folder" :class="inputClass" maxlength="100" placeholder="Optional, e.g. Production" />
                        <p v-if="fieldError('folder')" class="mt-1 text-[11.5px] text-danger">{{ fieldError('folder') }}</p>
                    </div>
                </section>

                <section v-if="fileBased" class="grid grid-cols-[120px_1fr] items-center gap-x-3 gap-y-2 border-t border-line pt-4">
                    <label for="cd-file" class="text-fg-muted">Database file</label>
                    <div>
                        <input id="cd-file" v-model="form.filePath" :class="inputClass" placeholder="e.g. reports/sales.sqlite" autocomplete="off" />
                        <p v-if="fieldError('file_path')" class="mt-1 text-[11.5px] text-danger">{{ fieldError('file_path') }}</p>
                        <p v-else class="mt-1 text-[11.5px] text-fg-subtle">
                            Path relative to the server's SQLite directory. The file must already exist.
                        </p>
                    </div>
                </section>

                <section v-else class="grid grid-cols-[120px_1fr] items-center gap-x-3 gap-y-2 border-t border-line pt-4">
                    <label for="cd-host" class="text-fg-muted">Host</label>
                    <div class="flex gap-2">
                        <div class="flex-1">
                            <input id="cd-host" v-model="form.host" :class="inputClass" autocomplete="off" spellcheck="false" />
                            <p v-if="fieldError('host')" class="mt-1 text-[11.5px] text-danger">{{ fieldError('host') }}</p>
                        </div>
                        <div class="w-24">
                            <label for="cd-port" class="sr-only">Port</label>
                            <input
                                id="cd-port"
                                v-model="form.port"
                                :class="inputClass"
                                inputmode="numeric"
                                :placeholder="engine?.defaultPort ? String(engine.defaultPort) : 'Port'"
                            />
                            <p v-if="fieldError('port')" class="mt-1 text-[11.5px] text-danger">{{ fieldError('port') }}</p>
                        </div>
                    </div>

                    <label for="cd-user" class="text-fg-muted">Username</label>
                    <div>
                        <input id="cd-user" v-model="form.username" :class="inputClass" autocomplete="off" spellcheck="false" />
                        <p v-if="fieldError('username')" class="mt-1 text-[11.5px] text-danger">{{ fieldError('username') }}</p>
                    </div>

                    <label for="cd-password" class="text-fg-muted">Password</label>
                    <div>
                        <input
                            id="cd-password"
                            v-model="form.password"
                            type="password"
                            :class="inputClass"
                            autocomplete="new-password"
                            :placeholder="editing?.hasPassword ? '•••••• saved — leave blank to keep' : ''"
                            :disabled="form.clearPassword"
                        />
                        <p v-if="fieldError('password')" class="mt-1 text-[11.5px] text-danger">{{ fieldError('password') }}</p>
                        <label v-if="editing?.hasPassword" class="mt-1 flex items-center gap-1.5 text-[11.5px] text-fg-muted">
                            <input v-model="form.clearPassword" type="checkbox" />
                            Remove the saved password
                        </label>
                    </div>

                    <template v-if="isOracle">
                        <label for="cd-connect-by" class="text-fg-muted">Connect by</label>
                        <div>
                            <select id="cd-connect-by" v-model="form.oracleConnectBy" :class="inputClass">
                                <option value="service">Service name</option>
                                <option value="sid">SID</option>
                            </select>
                            <p v-if="fieldError('oracle_connect_by')" class="mt-1 text-[11.5px] text-danger">{{ fieldError('oracle_connect_by') }}</p>
                        </div>
                    </template>

                    <label for="cd-database" class="text-fg-muted">{{ databaseLabel }}</label>
                    <div>
                        <input
                            id="cd-database"
                            v-model="form.database"
                            :class="inputClass"
                            autocomplete="off"
                            spellcheck="false"
                            :placeholder="isOracle ? 'Required' : 'Optional'"
                        />
                        <p v-if="fieldError('database')" class="mt-1 text-[11.5px] text-danger">{{ fieldError('database') }}</p>
                    </div>

                    <label for="cd-ssl" class="text-fg-muted">SSL / TLS</label>
                    <div>
                        <select id="cd-ssl" v-model="form.sslMode" :class="inputClass">
                            <option v-for="mode in sslModes" :key="mode.value" :value="mode.value">{{ mode.label }}</option>
                        </select>
                        <p v-if="fieldError('ssl_mode')" class="mt-1 text-[11.5px] text-danger">{{ fieldError('ssl_mode') }}</p>
                        <p v-if="sslHelp" class="mt-1 text-[11.5px] text-fg-subtle" data-testid="ssl-help">{{ sslHelp }}</p>
                        <p v-if="!fileBased && !tlsFiles && form.sslMode !== 'disable'" class="mt-1 text-[11.5px] text-fg-subtle">
                            This engine checks certificates against the trust store of the web server; it takes no uploaded CA file.
                        </p>
                    </div>

                    <template v-if="showTlsFiles">
                        <template v-for="item in TLS_FIELDS" :key="item.field">
                            <label :for="`cd-ssl-${item.field}`" class="text-fg-muted">{{ item.label }}</label>
                            <div>
                                <p
                                    v-if="tls[item.field].action === 'keep' && storedTls(item.field)"
                                    class="mb-1 flex items-center gap-2 text-[11.5px]"
                                    :data-testid="`ssl-${item.field}-stored`"
                                >
                                    <span class="truncate">{{ storedTls(item.field) }}</span>
                                    <button
                                        type="button"
                                        class="text-danger hover:underline"
                                        :data-testid="`ssl-${item.field}-remove`"
                                        @click="removeTls(item.field)"
                                    >
                                        Remove
                                    </button>
                                </p>
                                <p v-else-if="tls[item.field].action === 'remove'" class="mb-1 flex items-center gap-2 text-[11.5px] text-fg-muted">
                                    Removed when you save.
                                    <button type="button" class="hover:underline" @click="keepTls(item.field)">Undo</button>
                                </p>
                                <p v-else-if="tls[item.field].action === 'replace'" class="mb-1 flex items-center gap-2 text-[11.5px]">
                                    <span class="truncate">{{ tls[item.field].name }}</span>
                                    <button type="button" class="text-fg-muted hover:underline" @click="keepTls(item.field)">Clear</button>
                                </p>
                                <input
                                    :id="`cd-ssl-${item.field}`"
                                    type="file"
                                    :accept="item.accept"
                                    class="block w-full text-[11.5px]"
                                    @change="chooseTls(item.field, $event)"
                                />
                                <p v-if="tlsErrors[item.field] || fieldError(`ssl_${item.field}`)" class="mt-1 text-[11.5px] text-danger">
                                    {{ tlsErrors[item.field] || fieldError(`ssl_${item.field}`) }}
                                </p>
                            </div>
                        </template>
                    </template>
                </section>

                <ConnectionSshSection
                    v-if="sshOffered"
                    :state="ssh"
                    :stored="editing?.ssh ?? null"
                    :errors="errors"
                    :input-class="inputClass"
                    @forget="forgetHostKey"
                />

                <section class="grid grid-cols-[120px_1fr] items-center gap-x-3 gap-y-2 border-t border-line pt-4">
                    <label for="cd-ct" class="text-fg-muted">Connect timeout</label>
                    <div class="flex items-center gap-2">
                        <input id="cd-ct" v-model="form.connectTimeout" :class="inputClass" class="!w-20" inputmode="numeric" />
                        <span class="text-fg-subtle">seconds</span>
                        <p v-if="fieldError('connect_timeout')" class="text-[11.5px] text-danger">{{ fieldError('connect_timeout') }}</p>
                    </div>
                    <label for="cd-qt" class="text-fg-muted">Query timeout</label>
                    <div class="flex items-center gap-2">
                        <input id="cd-qt" v-model="form.queryTimeout" :class="inputClass" class="!w-20" inputmode="numeric" />
                        <span class="text-fg-subtle">seconds</span>
                        <p v-if="fieldError('query_timeout')" class="text-[11.5px] text-danger">{{ fieldError('query_timeout') }}</p>
                    </div>
                </section>

                <div
                    v-if="testResult"
                    role="status"
                    class="flex items-start gap-2 rounded border px-3 py-2"
                    :class="testResult.success ? 'border-success/40 bg-success/10' : 'border-danger/40 bg-danger/10'"
                    data-testid="connection-test-result"
                >
                    <CircleCheck v-if="testResult.success" class="mt-0.5 size-4 shrink-0 text-success" />
                    <CircleX v-else class="mt-0.5 size-4 shrink-0 text-danger" />
                    <div>
                        <p class="font-medium">{{ testResult.success ? 'Connection successful' : 'Connection failed' }}</p>
                        <p class="text-fg-muted">
                            <template v-if="testResult.success">
                                {{ testResult.serverVersion }} · {{ testResult.latencyMs }} ms ·
                                {{ testResult.encrypted ? 'encrypted (TLS)' : 'not encrypted' }}
                            </template>
                            <template v-else>{{ testResult.message }}</template>
                        </p>
                    </div>
                </div>

                <div
                    v-if="unverifiedKey"
                    role="status"
                    class="flex items-start gap-2 rounded border border-warning/40 bg-warning/10 px-3 py-2"
                    data-testid="ssh-host-key-unverified"
                >
                    <ShieldAlert class="mt-0.5 size-4 shrink-0 text-warning" />
                    <div class="min-w-0">
                        <p class="font-medium">Verify the SSH server's host key</p>
                        <p class="text-fg-muted">
                            The server showed this {{ unverifiedKey.algorithm }} key. Compare its fingerprint with the one the server's administrator gives you
                            (<code>ssh-keygen -lf</code> on the server's public host key) before you trust it.
                        </p>
                        <p class="mt-1 break-all font-mono text-[11.5px]">{{ unverifiedKey.fingerprint }}</p>
                        <button
                            type="button"
                            class="mt-2 h-7 rounded border border-line bg-surface px-3 hover:bg-hover disabled:opacity-50"
                            :disabled="testing"
                            @click="trustHostKey"
                        >
                            Trust this key
                        </button>
                    </div>
                </div>

                <p v-if="generalError" role="alert" class="rounded border border-danger/40 bg-danger/10 px-3 py-2 text-danger">
                    {{ generalError }}
                </p>
            </div>

            <footer class="flex shrink-0 items-center gap-2 border-t border-line bg-chrome px-3 py-2">
                <button
                    type="button"
                    class="flex h-7 items-center gap-1.5 rounded border border-line bg-surface px-3 hover:bg-hover disabled:opacity-50"
                    :disabled="testing || saving || !form.type"
                    @click="test"
                >
                    <LoaderCircle v-if="testing" class="size-3.5 animate-spin" />
                    Test Connection
                </button>
                <button type="button" class="ml-auto h-7 rounded border border-line bg-surface px-3 hover:bg-hover" @click="store.closeDialog()">
                    Cancel
                </button>
                <button
                    type="submit"
                    class="flex h-7 items-center gap-1.5 rounded bg-accent px-4 font-medium text-accent-fg hover:opacity-90 disabled:opacity-50"
                    :disabled="saving || !form.type"
                >
                    <LoaderCircle v-if="saving" class="size-3.5 animate-spin" />
                    Save
                </button>
            </footer>
        </form>
    </div>
</template>
