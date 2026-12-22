import { profileCan } from '@/composables/useConnectionPermissions';
import type { ConnectionProfile, DatabaseEngine } from '@/types';
import type { StatusData } from '@/types/monitor';

export const MONITOR_HINT = 'Requires the “Monitor servers” permission';
export const KILL_HINT = 'Requires the “Stop queries and sessions” permission';

/** Why a connection's server cannot be monitored, or undefined. */
export function monitorHint(profile: Pick<ConnectionProfile, 'type' | 'permissions'>, engines: DatabaseEngine[], permissions: readonly string[]): string | undefined {
    if (!profileCan(profile, permissions, 'server.monitor')) {
        return MONITOR_HINT;
    }

    const engine = engines.find((candidate) => candidate.type === profile.type);

    return engine?.monitor?.available === false ? (engine.monitor.reason ?? `${engine.label} cannot be monitored.`) : undefined;
}

type CounterRead = Pick<StatusData, 'counter' | 'readAt'>;

/** Growth of the counter per second; null when it cannot be told (first read, server restarted). */
export function rate(previous: CounterRead | null, current: CounterRead): number | null {
    if (previous === null || previous.counter === null || current.counter === null) {
        return null;
    }

    const seconds = (current.readAt - previous.readAt) / 1000;
    const growth = current.counter - previous.counter;

    return seconds > 0 && growth >= 0 ? growth / seconds : null;
}

const pad = (value: number): string => String(value).padStart(2, '0');

/** "00:42", "1:02:03", "2 d 03:00"; "–" when unknown. */
export function duration(seconds: number | null): string {
    if (seconds === null) {
        return '–';
    }

    const days = Math.floor(seconds / 86_400);
    const hours = Math.floor((seconds % 86_400) / 3_600);
    const minutes = Math.floor((seconds % 3_600) / 60);

    if (days > 0) {
        return `${days} d ${pad(hours)}:${pad(minutes)}`;
    }

    return hours > 0 ? `${hours}:${pad(minutes)}:${pad(seconds % 60)}` : `${pad(minutes)}:${pad(seconds % 60)}`;
}
