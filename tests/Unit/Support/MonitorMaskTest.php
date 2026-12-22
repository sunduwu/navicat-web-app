<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\Sql\MonitorMask;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MonitorMaskTest extends TestCase
{
    public function test_a_password_cut_off_by_the_server_is_masked(): void
    {
        $this->assertSame('ALTER ROLE bob PASSWORD ********', MonitorMask::query("ALTER ROLE bob PASSWORD 'hunt"));
    }

    /**
     * @return iterable<string, array{string, non-empty-string}>
     */
    public static function accountStatements(): iterable
    {
        yield 'MySQL' => ["CREATE USER a IDENTIFIED BY 's3cret'", 'CREATE USER a'];
        yield 'Oracle, unquoted' => ['CREATE USER a IDENTIFIED BY s3cret', 'CREATE USER a'];
        yield 'SQL Server login' => ["CREATE LOGIN a WITH PASSWORD = 's3cret', CHECK_POLICY = OFF", 'CREATE LOGIN a WITH PASSWORD'];
        yield 'SQL Server credential' => ["CREATE DATABASE SCOPED CREDENTIAL c WITH IDENTITY = 'i', SECRET = 's3cret'", 'CREATE DATABASE SCOPED CREDENTIAL'];
        yield 'after a comment' => ["/* app */ -- x\n SET PASSWORD FOR a = PASSWORD('s3cret')", '/* app */'];
        yield 'lower case' => ["alter user a identified by 's3cret'", 'alter user a'];
        yield 'replication' => ["CHANGE MASTER TO MASTER_USER='r', MASTER_PASSWORD='s3cret'", 'CHANGE MASTER TO'];
        yield 'replication, cut' => ["CHANGE REPLICATION SOURCE TO SOURCE_PASSWORD='s3cret", 'CHANGE REPLICATION'];
        yield 'START SLAVE' => ["START SLAVE USER='r' PASSWORD='s3cret'", "START SLAVE USER='r'"];
        yield 'signature' => ["ADD SIGNATURE TO p BY CERTIFICATE c WITH PASSWORD='s3cret'", 'ADD SIGNATURE'];
        yield 'Oracle wallet' => ['ADMINISTER KEY MANAGEMENT SET KEY IDENTIFIED BY s3cret WITH BACKUP', 'ADMINISTER KEY'];
        yield 'cloud backup' => ["BACKUP INTO 's3://b/p?AWS_ACCESS_KEY_ID=i&AWS_SECRET_ACCESS_KEY=s3cret'", 'BACKUP INTO'];
        yield 'changefeed' => ["CREATE CHANGEFEED FOR t INTO 'kafka://h:9092?sasl_password=s3cret'", 'CREATE CHANGEFEED'];
        yield 'T-SQL batch without semicolons' => ["USE shop\nOPEN SYMMETRIC KEY k DECRYPTION BY PASSWORD = 's3cret'", 'USE shop'];
        yield 'PL/SQL' => ["BEGIN EXECUTE IMMEDIATE 'CREATE DATABASE LINK l CONNECT TO u IDENTIFIED BY s3cret'; END;", 'BEGIN EXECUTE'];
        yield 'semicolon in a name, cut' => ["CREATE USER 'a;b'@'%' IDENTIFIED BY 's3cret", "CREATE USER 'a;b'"];
        yield 'hash comment, cut' => ["# note\nSET PASSWORD FOR x = 's3cret", '# note'];
        yield 'versioned comment, cut' => ["/*! SET PASSWORD = 's3cret", '/*! SET'];
        yield 'function, cut' => ["SELECT PASSWORD('s3cret", 'SELECT PASSWORD'];
        yield 'sp_addlogin' => ["EXEC sp_addlogin 'bob', 's3cret'", 'EXEC sp_addlogin'];
        yield 'linked server' => ["EXEC sp_addlinkedsrvlogin 'l', 'false', NULL, 'u', 's3cret'", 'EXEC sp_addlinkedsrvlogin'];
        yield 'DBMS_CLOUD' => ["BEGIN DBMS_CLOUD.CREATE_CREDENTIAL('c', 'u', 's3cret'); END;", 'BEGIN DBMS_CLOUD'];
        yield 'conninfo' => ["SELECT dblink_connect('host=h password=s3cret')", 'SELECT dblink_connect'];
        yield 'connection URL' => ["CREATE SUBSCRIPTION s CONNECTION 'postgresql://u:s3cret@h/db' PUBLICATION p", 'CREATE SUBSCRIPTION'];
        yield 'connection URL, cut' => ["SELECT 1 /* */, 'mysql://u:s3cret", 'SELECT 1'];
        yield 'ODBC string' => ["SELECT * FROM OPENROWSET('x', 'SERVER=h;UID=sa;PWD=s3cret', 'q')", 'SELECT * FROM'];
        yield 'JSON' => ["INSERT INTO t VALUES ('{\"password\": \"s3cret\"}')", 'INSERT INTO t'];
        yield 'quoted column' => ["UPDATE t SET `password` = 's3cret' WHERE id = 1", 'UPDATE t'];
        yield 'later in a batch' => ["SELECT 1; ALTER ROLE a PASSWORD 's3cret", 'SELECT 1; ALTER ROLE a'];
    }

    /**
     * @param  non-empty-string  $start
     */
    #[DataProvider('accountStatements')]
    public function test_account_statements_of_every_engine_are_masked(string $sql, string $start): void
    {
        $masked = MonitorMask::query($sql);

        $this->assertStringNotContainsString('s3cret', $masked);
        $this->assertStringStartsWith($start, $masked);
        $this->assertStringContainsString('********', $masked);
    }

    public function test_ordinary_queries_are_unchanged(): void
    {
        foreach (['SELECT password FROM users WHERE id = 1', 'UPDATE t SET secret = 1', "INSERT INTO t (password) VALUES ('x')", 'CREATE TABLE t (id int)', '', 'SELECT id FROM users WHERE password=? AND id = ?', 'SELECT id FROM users WHERE password=$1 AND x = $2', "SELECT 'https://example.com:8080/a@b'", 'SELECT u.password_changed_at FROM u'] as $sql) {
            $this->assertSame($sql, MonitorMask::query($sql));
        }
    }

    public function test_a_password_in_a_url_is_masked_in_any_variable(): void
    {
        $this->assertSame('postgresql://u:********', MonitorMask::variable('app.primary', 'postgresql://u:s3cret@h/db'));
    }

    public function test_secret_variables_are_masked(): void
    {
        foreach (['primary_conninfo', 'ssl_passphrase_command', 'archive_command', 'wsrep_sst_auth', 'some.api_key', 'x_token', 'server.password', 'app.connection_string', 'app.database_url', 'app.jwt_key', 'app.signing_key', 'wsrep_provider_options'] as $name) {
            $this->assertSame('********', MonitorMask::variable($name, 'value'), $name);
            $this->assertSame('', MonitorMask::variable($name, ''), $name);
            $this->assertNull(MonitorMask::variable($name, null), $name);
        }

        foreach (['max_connections', 'password_encryption', 'key_buffer_size', 'innodb_ft_min_token_size', 'keyring_operations', 'sql_require_primary_key'] as $name) {
            $this->assertSame('value', MonitorMask::variable($name, 'value'), $name);
        }
    }
}
