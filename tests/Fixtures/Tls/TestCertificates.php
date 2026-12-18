<?php

declare(strict_types=1);

namespace Tests\Fixtures\Tls;

use OpenSSLAsymmetricKey;
use RuntimeException;

/**
 * Certificates made on the fly for tests: a CA, certificates it signs, keys. Works
 * without a system openssl.cnf (XAMPP has none on the default path).
 */
final class TestCertificates
{
    /**
     * @return array{cert: string, key: string, keyObject: OpenSSLAsymmetricKey}
     */
    public static function ca(string $name = 'DB Studio Test CA'): array
    {
        return self::make($name, null, 3650, true);
    }

    /**
     * @param  array{cert: string, key: string, keyObject: OpenSSLAsymmetricKey}  $ca
     * @return array{cert: string, key: string, keyObject: OpenSSLAsymmetricKey}
     */
    public static function signed(array $ca, string $commonName, int $days = 365): array
    {
        return self::make($commonName, $ca, $days, false);
    }

    public static function encryptedKey(string $passphrase = 'secret'): string
    {
        $key = self::key();
        openssl_pkey_export($key, $pem, $passphrase, ['config' => self::config()]) || throw new RuntimeException('Could not export a key.');

        return $pem;
    }

    /**
     * A minimal openssl.cnf; leaf certificates name $host in subjectAltName.
     */
    public static function config(string $host = 'localhost'): string
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'dbstudio_it_openssl_'.md5($host).'.cnf';
        $san = filter_var($host, FILTER_VALIDATE_IP) !== false ? 'IP:'.$host : 'DNS:'.$host;
        file_put_contents($path, "[req]\ndistinguished_name = dn\n[dn]\n[v3_ca]\nbasicConstraints = critical, CA:TRUE\nkeyUsage = keyCertSign, cRLSign\n[v3_leaf]\nbasicConstraints = CA:FALSE\nsubjectAltName = {$san}\n");

        return $path;
    }

    /**
     * @param  array{cert: string, key: string, keyObject: OpenSSLAsymmetricKey}|null  $issuer
     * @return array{cert: string, key: string, keyObject: OpenSSLAsymmetricKey}
     */
    private static function make(string $commonName, ?array $issuer, int $days, bool $isCa): array
    {
        $key = self::key();
        $options = ['config' => self::config(preg_match('/^[\w.:-]+$/', $commonName) === 1 ? $commonName : 'localhost'), 'digest_alg' => 'sha256', 'x509_extensions' => $isCa ? 'v3_ca' : 'v3_leaf'];
        $csr = openssl_csr_new(['commonName' => $commonName], $key, $options);

        if (! $csr instanceof \OpenSSLCertificateSigningRequest) {
            throw new RuntimeException('Could not make a CSR: '.openssl_error_string());
        }

        $cert = openssl_csr_sign($csr, $issuer === null ? null : $issuer['cert'], $issuer === null ? $key : $issuer['keyObject'], $days, $options, random_int(1, PHP_INT_MAX))
            ?: throw new RuntimeException('Could not sign: '.openssl_error_string());
        openssl_x509_export($cert, $certPem);
        openssl_pkey_export($key, $keyPem, null, ['config' => self::config()]);

        return ['cert' => $certPem, 'key' => $keyPem, 'keyObject' => $key];
    }

    private static function key(): OpenSSLAsymmetricKey
    {
        return openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'config' => self::config()])
            ?: throw new RuntimeException('Could not make a key: '.openssl_error_string());
    }
}
