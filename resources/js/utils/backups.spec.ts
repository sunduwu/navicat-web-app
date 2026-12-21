import { describe, expect, it } from 'vitest';
import { defaultRestoreName, toolVersion } from '@/utils/backups';

describe('backup utilities', () => {
    it('shows the server version a client tool belongs to', () => {
        expect(toolVersion('C:\\xampp8\\mysql\\bin\\mysqldump.exe  Ver 10.19 Distrib 10.4.32-MariaDB, for Win64 (AMD64)')).toBe('10.4.32');
        expect(toolVersion('mysql  Ver 8.0.36 for Linux on x86_64 (MySQL Community Server - GPL)')).toBe('8.0.36');
        expect(toolVersion('pg_dump (PostgreSQL) 18.1')).toBe('18.1');
        expect(toolVersion(null)).toBeNull();
    });

    it('names a restored database after its source and the local time', () => {
        expect(defaultRestoreName('shop', new Date(2026, 0, 5, 7, 3))).toBe('shop_restored_20260105_0703');
    });
});
