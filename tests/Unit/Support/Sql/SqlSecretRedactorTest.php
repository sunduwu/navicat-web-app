<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Sql;

use App\Support\Sql\SqlSecretRedactor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SqlSecretRedactorTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function secrets(): array
    {
        $mask = SqlSecretRedactor::MASK;

        return [
            'mysql create user' => ["CREATE USER 'app'@'%' IDENTIFIED BY 's3cr3t!'", "CREATE USER 'app'@'%' IDENTIFIED BY {$mask}"],
            'mysql plugin' => ["ALTER USER app IDENTIFIED WITH mysql_native_password BY 'x''y'", "ALTER USER app IDENTIFIED WITH mysql_native_password BY {$mask}"],
            'mysql grant' => ['GRANT ALL ON db.* TO u IDENTIFIED BY "pw";', "GRANT ALL ON db.* TO u IDENTIFIED BY {$mask};"],
            'mysql password function' => ["SET PASSWORD FOR 'u'@'h' = PASSWORD('pw')", "SET PASSWORD FOR 'u'@'h' = PASSWORD({$mask})"],
            'mysql set password' => ["SET PASSWORD = 'pw'", "SET PASSWORD = {$mask}"],
            'mysql escaped quote' => ["CREATE USER u IDENTIFIED BY 'a\\'b' ; SELECT 'keep'", "CREATE USER u IDENTIFIED BY {$mask} ; SELECT 'keep'"],
            'postgres role' => ["CREATE ROLE app LOGIN PASSWORD 'pw'", "CREATE ROLE app LOGIN PASSWORD {$mask}"],
            'postgres encrypted' => ["ALTER USER app WITH ENCRYPTED PASSWORD 'pw' VALID UNTIL 'infinity'", "ALTER USER app WITH ENCRYPTED PASSWORD {$mask} VALID UNTIL 'infinity'"],
            'postgres escape string' => ["ALTER ROLE app PASSWORD E'p\\'w'", "ALTER ROLE app PASSWORD {$mask}"],
            'several' => ["CREATE USER a IDENTIFIED BY 'one';\nCREATE USER b IDENTIFIED BY 'two';", "CREATE USER a IDENTIFIED BY {$mask};\nCREATE USER b IDENTIFIED BY {$mask};"],
        ];
    }

    #[DataProvider('secrets')]
    public function test_password_literals_are_masked(string $sql, string $expected): void
    {
        $this->assertSame($expected, SqlSecretRedactor::redact($sql));
    }

    public function test_other_sql_is_unchanged(): void
    {
        $sql = "SELECT password, 'IDENTIFIED' FROM users WHERE password_hash = 'abc' AND note LIKE '%by%'";

        $this->assertSame($sql, SqlSecretRedactor::redact($sql));
    }
}
