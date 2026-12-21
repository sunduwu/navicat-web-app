<?php

declare(strict_types=1);

namespace Tests\Unit\Drivers\Oracle;

use App\Drivers\Oracle\OracleErrorClassifier;
use App\Exceptions\Database\AuthenticationFailedException;
use App\Exceptions\Database\ConnectionFailedException;
use App\Exceptions\Database\ConnectionTimeoutException;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OracleErrorClassifierTest extends TestCase
{
    private const SECRET_TEXT = 'Pa55-secret (DESCRIPTION=(HOST=10.0.0.5))';

    private static function oci(string $message): PDOException
    {
        // pdo_oci: "SQLSTATE[HY000]: General error: <code> OCISessionBegin: ORA-xxxxx: text (ext\pdo_oci\oci_driver.c:...)"
        return new PDOException('SQLSTATE[HY000]: pdo_oci_handle_factory: '.$message.' '.self::SECRET_TEXT);
    }

    public function test_reads_the_ora_code(): void
    {
        $this->assertSame(1017, OracleErrorClassifier::oraCode('ORA-01017: invalid username/password; logon denied'));
        $this->assertSame(12514, OracleErrorClassifier::oraCode('x ORA-12514: TNS:listener does not currently know of service'));
        $this->assertNull(OracleErrorClassifier::oraCode('no code here'));
    }

    /**
     * @return iterable<string, array{string, class-string, string}>
     */
    public static function codes(): iterable
    {
        yield 'bad login' => ['ORA-01017: invalid username/password', AuthenticationFailedException::class, 'user name or password'];
        yield 'unknown service' => ['ORA-12514: TNS:listener does not currently know of service', ConnectionFailedException::class, 'service or SID'];
        yield 'unknown sid' => ['ORA-12505: TNS:listener does not currently know of SID', ConnectionFailedException::class, 'service or SID'];
        yield 'no listener' => ['ORA-12541: TNS:no listener', ConnectionFailedException::class, 'not reachable'];
        yield 'timeout' => ['ORA-12170: TNS:Connect timeout occurred', ConnectionTimeoutException::class, 'did not respond'];
        yield 'unreachable' => ['ORA-12543: TNS:destination host unreachable', ConnectionFailedException::class, 'not reachable'];
        yield 'locked' => ['ORA-28000: The account is locked.', AuthenticationFailedException::class, 'locked'];
        yield 'expired' => ['ORA-28001: the password has expired', AuthenticationFailedException::class, 'expired'];
        yield 'other' => ['ORA-00600: internal error code', ConnectionFailedException::class, 'ORA-00600'];
    }

    /**
     * @param  class-string  $class
     */
    #[DataProvider('codes')]
    public function test_connect_errors_are_ours(string $message, string $class, string $contains): void
    {
        $exception = OracleErrorClassifier::connectException(self::oci($message));

        $this->assertInstanceOf($class, $exception);
        $this->assertStringContainsString($contains, $exception->getMessage());
        $this->assertStringNotContainsString('Pa55-secret', $exception->getMessage());
        $this->assertStringNotContainsString('DESCRIPTION', $exception->getMessage());
    }
}
