import { AxiosError, AxiosHeaders, type AxiosResponse } from 'axios';
import { describe, expect, it } from 'vitest';
import { ApiError, toApiError } from '@/services/http';

function axiosError(status: number, data: unknown): AxiosError {
    const response = { status, data, statusText: '', headers: {}, config: { headers: new AxiosHeaders() } } as AxiosResponse;

    return new AxiosError('Request failed', 'ERR_BAD_RESPONSE', undefined, undefined, response);
}

describe('toApiError', () => {
    it('reads the {error: {code, message}} shape', () => {
        const error = toApiError(axiosError(422, { error: { code: 'authentication_failed', message: 'Access denied.' } }));

        expect(error).toBeInstanceOf(ApiError);
        expect(error.code).toBe('authentication_failed');
        expect(error.message).toBe('Access denied.');
        expect(error.status).toBe(422);
    });

    it('keeps Laravel validation messages per field', () => {
        const error = toApiError(axiosError(422, { message: 'Invalid.', errors: { host: ['The host is invalid.'] } }));

        expect(error.code).toBe('validation_failed');
        expect(error.fieldErrors).toEqual({ host: ['The host is invalid.'] });
    });

    it('reports network failures without a response', () => {
        const error = toApiError(new AxiosError('Network Error', 'ERR_NETWORK'));

        expect(error.code).toBe('network_error');
        expect(error.status).toBeNull();
    });
});
