import type { SshAuth, SshSettings } from "@/types";

/** A stored secret of the dialog's SSH section: kept, replaced with what was typed or chosen, or removed. */
export interface SshSecretChange {
    action: "keep" | "replace" | "remove";
    text: string;
    name: string;
}

export interface SshFormState {
    enabled: boolean;
    host: string;
    port: string;
    username: string;
    auth: SshAuth;
    password: SshSecretChange;
    privateKey: SshSecretChange;
    passphrase: SshSecretChange;
    /** The fingerprint the user confirmed in this dialog (stored with the profile on save). */
    trustedFingerprint: string | null;
    keyError: string | null;
}

export const MAX_SSH_KEY_BYTES = 16384;

export function blankSecret(): SshSecretChange {
    return { action: "keep", text: "", name: "" };
}

export function blankSsh(stored: SshSettings | null = null): SshFormState {
    return {
        enabled: stored?.enabled ?? false,
        host: stored?.host ?? "",
        port: String(stored?.port ?? 22),
        username: stored?.username ?? "",
        auth: stored?.auth ?? "password",
        password: blankSecret(),
        privateKey: blankSecret(),
        passphrase: blankSecret(),
        trustedFingerprint: null,
        keyError: null,
    };
}
