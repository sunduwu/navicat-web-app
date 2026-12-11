import axios, { type AxiosError } from 'axios';

/**
 * Axios instance for the JSON API. Authentication is the session cookie; axios sends
 * Laravel's XSRF-TOKEN cookie back as the X-XSRF-TOKEN header (CSRF protection).
 */
export const http = axios.create({
    baseURL: '/api',
    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
    withCredentials: true,
    withXSRFToken: true,
    timeout: 120_000,
});

/** A failed API call, normalised from the server's {"error": {code, message}} shape. */
export class ApiError extends Error {
    constructor(
        message: string,
        public readonly code: string,
        public readonly status: number | null,
        /** Field validation messages (HTTP 422 from Laravel validation). */
        public readonly fieldErrors: Record<string, string[]> = {},
        /** Other fields of the server's error object (e.g. which change failed). */
        public readonly details: Record<string, unknown> = {},
    ) {
        super(message);
        this.name = 'ApiError';
    }
}

interface ErrorBody {
    error?: { code?: string; message?: string; [field: string]: unknown };
    message?: string;
    errors?: Record<string, string[]>;
}

export function toApiError(error: unknown): ApiError {
    if (error instanceof ApiError) {
        return error;
    }

    if (axios.isAxiosError(error)) {
        const response = (error as AxiosError<ErrorBody>).response;

        if (!response) {
            return new ApiError(
                error.code === 'ECONNABORTED' ? 'The request timed out.' : 'The server could not be reached.',
                'network_error',
                null,
            );
        }

        const body = response.data ?? {};

        if (body.errors) {
            return new ApiError(body.message ?? 'The given data was invalid.', 'validation_failed', response.status, body.errors);
        }

        const { code, message, ...details } = body.error ?? {};

        return new ApiError(
            message ?? body.message ?? `Request failed with HTTP ${response.status}.`,
            code ?? 'http_error',
            response.status,
            {},
            details,
        );
    }

    return new ApiError(error instanceof Error ? error.message : 'Unexpected error.', 'unexpected', null);
}

/** Runs an API call and rethrows failures as ApiError. */
export async function request<T>(call: () => Promise<{ data: T }>): Promise<T> {
    try {
        return (await call()).data;
    } catch (error) {
        throw toApiError(error);
    }
}
