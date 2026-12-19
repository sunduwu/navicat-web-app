<script setup lang="ts">
import { KeyRound, ShieldAlert, ShieldCheck } from "lucide-vue-next";
import { computed } from "vue";
import type { SshHostKey, SshSettings } from "@/types";
import {
    blankSecret,
    MAX_SSH_KEY_BYTES,
    type SshFormState,
} from "@/utils/sshForm";

const props = defineProps<{
    /** Mutated in place: the dialog owns it and builds the request from it. */
    state: SshFormState;
    /** What the saved profile has (null for a new connection). */
    stored: SshSettings | null;
    errors: Record<string, string>;
    inputClass: string;
}>();

const emit = defineEmits<{ forget: [] }>();

const state = props.state;

/** The pinned key as saved, unless host or port were changed since (then it is dropped). */
const pinned = computed<SshHostKey | null>(() => {
    const stored = props.stored;

    if (
        !stored?.hostKey ||
        stored.host !== state.host.trim() ||
        String(stored.port) !== state.port.trim()
    ) {
        return null;
    }

    return stored.hostKey;
});

const storedSecret = (
    field: "password" | "privateKey" | "passphrase",
): boolean => {
    const stored = props.stored;

    if (!stored) {
        return false;
    }

    return field === "password"
        ? stored.hasPassword
        : field === "privateKey"
          ? stored.hasKey
          : stored.hasPassphrase;
};

async function chooseKey(event: Event): Promise<void> {
    const file = (event.target as HTMLInputElement).files?.[0];

    if (!file) {
        return;
    }

    if (file.size > MAX_SSH_KEY_BYTES) {
        state.keyError = "The key file is larger than 16 KB.";
        return;
    }

    state.privateKey = {
        action: "replace",
        text: await file.text(),
        name: file.name,
    };
    state.keyError = null;
}

function typed(field: "password" | "passphrase", event: Event): void {
    const text = (event.target as HTMLInputElement).value;
    state[field] =
        text === "" ? blankSecret() : { action: "replace", text, name: "" };
}

const error = (field: string): string | undefined =>
    props.errors[`ssh.${field}`];
</script>

<template>
    <section
        class="grid grid-cols-[120px_1fr] items-center gap-x-3 gap-y-2 border-t border-line pt-4"
        data-testid="ssh-section"
    >
        <label for="cd-ssh-enabled" class="text-fg-muted">SSH tunnel</label>
        <label class="flex items-center gap-1.5">
            <input
                id="cd-ssh-enabled"
                v-model="state.enabled"
                type="checkbox"
            />
            Connect through an SSH server
        </label>
        <p
            v-if="error('enabled')"
            class="col-start-2 text-[11.5px] text-danger"
        >
            {{ error("enabled") }}
        </p>

        <template v-if="state.enabled">
            <label for="cd-ssh-host" class="text-fg-muted">SSH host</label>
            <div class="flex gap-2">
                <input
                    id="cd-ssh-host"
                    v-model="state.host"
                    :class="inputClass"
                    autocomplete="off"
                    spellcheck="false"
                    placeholder="bastion.example.com"
                />
                <input
                    id="cd-ssh-port"
                    v-model="state.port"
                    :class="inputClass"
                    class="!w-20"
                    inputmode="numeric"
                    aria-label="SSH port"
                />
            </div>
            <p
                v-if="error('host') || error('port')"
                class="col-start-2 text-[11.5px] text-danger"
            >
                {{ error("host") || error("port") }}
            </p>

            <label for="cd-ssh-user" class="text-fg-muted">SSH user</label>
            <div>
                <input
                    id="cd-ssh-user"
                    v-model="state.username"
                    :class="inputClass"
                    autocomplete="off"
                    spellcheck="false"
                />
                <p
                    v-if="error('username')"
                    class="mt-1 text-[11.5px] text-danger"
                >
                    {{ error("username") }}
                </p>
            </div>

            <label for="cd-ssh-auth" class="text-fg-muted"
                >Authentication</label
            >
            <select id="cd-ssh-auth" v-model="state.auth" :class="inputClass">
                <option value="password">Password</option>
                <option value="key">Private key</option>
            </select>

            <template v-if="state.auth === 'password'">
                <label for="cd-ssh-password" class="text-fg-muted"
                    >SSH password</label
                >
                <div>
                    <input
                        id="cd-ssh-password"
                        type="password"
                        :class="inputClass"
                        autocomplete="new-password"
                        :value="state.password.text"
                        :placeholder="
                            storedSecret('password') &&
                            state.password.action === 'keep'
                                ? '•••••• saved — leave blank to keep'
                                : ''
                        "
                        @input="typed('password', $event)"
                    />
                    <p
                        v-if="error('password')"
                        class="mt-1 text-[11.5px] text-danger"
                    >
                        {{ error("password") }}
                    </p>
                </div>
            </template>

            <template v-else>
                <label for="cd-ssh-key" class="text-fg-muted"
                    >Private key</label
                >
                <div>
                    <p
                        v-if="
                            state.privateKey.action === 'keep' &&
                            storedSecret('privateKey')
                        "
                        class="mb-1 flex items-center gap-1.5 text-[11.5px]"
                        data-testid="ssh-key-stored"
                    >
                        <KeyRound class="size-3.5 text-fg-muted" /> A key is
                        stored.
                    </p>
                    <p
                        v-else-if="state.privateKey.action === 'replace'"
                        class="mb-1 flex items-center gap-2 text-[11.5px]"
                    >
                        <span class="truncate">{{
                            state.privateKey.name
                        }}</span>
                        <button
                            type="button"
                            class="text-fg-muted hover:underline"
                            @click="state.privateKey = blankSecret()"
                        >
                            Clear
                        </button>
                    </p>
                    <input
                        id="cd-ssh-key"
                        type="file"
                        class="block w-full text-[11.5px]"
                        @change="chooseKey"
                    />
                    <p
                        v-if="state.keyError || error('private_key')"
                        class="mt-1 text-[11.5px] text-danger"
                    >
                        {{ state.keyError || error("private_key") }}
                    </p>
                </div>

                <label for="cd-ssh-passphrase" class="text-fg-muted"
                    >Passphrase</label
                >
                <div>
                    <p
                        v-if="
                            state.passphrase.action === 'keep' &&
                            storedSecret('passphrase')
                        "
                        class="mb-1 flex items-center gap-2 text-[11.5px]"
                    >
                        A passphrase is stored.
                        <button
                            type="button"
                            class="text-danger hover:underline"
                            data-testid="ssh-passphrase-remove"
                            @click="
                                state.passphrase = {
                                    action: 'remove',
                                    text: '',
                                    name: '',
                                }
                            "
                        >
                            Remove
                        </button>
                    </p>
                    <p
                        v-else-if="state.passphrase.action === 'remove'"
                        class="mb-1 flex items-center gap-2 text-[11.5px] text-fg-muted"
                    >
                        Removed when you save.
                        <button
                            type="button"
                            class="hover:underline"
                            @click="state.passphrase = blankSecret()"
                        >
                            Undo
                        </button>
                    </p>
                    <input
                        id="cd-ssh-passphrase"
                        type="password"
                        :class="inputClass"
                        autocomplete="new-password"
                        :value="
                            state.passphrase.action === 'replace'
                                ? state.passphrase.text
                                : ''
                        "
                        placeholder="Only if the key has one"
                        @input="typed('passphrase', $event)"
                    />
                    <p
                        v-if="error('passphrase')"
                        class="mt-1 text-[11.5px] text-danger"
                    >
                        {{ error("passphrase") }}
                    </p>
                </div>
            </template>

            <span class="text-fg-muted">Host key</span>
            <div class="text-[11.5px]" data-testid="ssh-host-key-status">
                <p v-if="pinned" class="flex items-center gap-1.5">
                    <ShieldCheck class="size-3.5 shrink-0 text-success" />
                    <span class="truncate"
                        >Trusted: {{ pinned.algorithm }}
                        {{ pinned.fingerprint }}</span
                    >
                    <button
                        type="button"
                        class="ml-auto shrink-0 text-danger hover:underline"
                        @click="emit('forget')"
                    >
                        Forget key
                    </button>
                </p>
                <p
                    v-else-if="state.trustedFingerprint"
                    class="flex items-center gap-1.5"
                >
                    <ShieldCheck class="size-3.5 shrink-0 text-success" />
                    <span class="truncate"
                        >Confirmed: {{ state.trustedFingerprint }} (stored when
                        you save)</span
                    >
                </p>
                <p v-else class="flex items-center gap-1.5 text-fg-subtle">
                    <ShieldAlert class="size-3.5 shrink-0" />
                    Not verified yet: Test the connection to see the server's
                    key.
                </p>
                <p v-if="error('trusted_fingerprint')" class="mt-1 text-danger">
                    {{ error("trusted_fingerprint") }}
                </p>
            </div>
        </template>
    </section>
</template>
