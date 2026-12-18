<?php

declare(strict_types=1);

/*
 * Test certificates for the TLS integration tests (Phase 8A). Never use them for a real
 * server.
 *
 *   php scripts/tls/make-test-certificates.php <folder outside the repository> [host]
 *
 * Writes ca.pem/ca.key (test CA), server.pem/server.key (signed by it, for [host],
 * default "localhost"), client.pem/client.key (CN=dbstudio, signed by it) and
 * wrong-ca.pem (a CA that signed nothing). Prints the server settings to add; never
 * prints a key.
 */

if ($argc < 2) {
    fwrite(STDERR, "Usage: php scripts/tls/make-test-certificates.php <folder> [host]\n");
    exit(2);
}

$folder = rtrim($argv[1], '\\/');
$host = $argv[2] ?? 'localhost';

if (preg_match('/^[A-Za-z0-9.:-]+$/', $host) !== 1) {
    fwrite(STDERR, "The host may contain letters, digits, '.', ':' and '-' only.\n");
    exit(2);
}

$repository = realpath(dirname(__DIR__, 2));

$created = ! is_dir($folder);

if ($created && ! mkdir($folder, 0700, true)) {
    fwrite(STDERR, "Cannot create {$folder}.\n");
    exit(1);
}

$real = realpath($folder);

if ($real === false || ($repository !== false && str_starts_with(strtolower($real.DIRECTORY_SEPARATOR), strtolower($repository.DIRECTORY_SEPARATOR)))) {
    if ($created) {
        @rmdir($folder);
    }

    fwrite(STDERR, "Choose a folder outside the repository.\n");
    exit(2);
}

$san = filter_var($host, FILTER_VALIDATE_IP) !== false ? 'IP:'.$host : 'DNS:'.$host;
$config = $real.DIRECTORY_SEPARATOR.'openssl.cnf';
file_put_contents($config, "[req]\ndistinguished_name = dn\n[dn]\n[v3_ca]\nbasicConstraints = critical, CA:TRUE\nkeyUsage = keyCertSign, cRLSign\n[v3_server]\nbasicConstraints = CA:FALSE\nsubjectAltName = {$san}\nextendedKeyUsage = serverAuth\n[v3_client]\nbasicConstraints = CA:FALSE\nextendedKeyUsage = clientAuth\n");

$make = static function (string $commonName, ?array $issuer, string $extensions) use ($config): array {
    $options = ['config' => $config, 'digest_alg' => 'sha256', 'x509_extensions' => $extensions, 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
    $key = openssl_pkey_new($options) ?: throw new RuntimeException('Cannot make a key.');
    $csr = openssl_csr_new(['commonName' => $commonName], $key, $options);

    if (! $csr instanceof OpenSSLCertificateSigningRequest) {
        throw new RuntimeException('Cannot make a request.');
    }

    $certificate = openssl_csr_sign($csr, $issuer['cert'] ?? null, $issuer['key'] ?? $key, 825, $options, random_int(1, PHP_INT_MAX))
        ?: throw new RuntimeException('Cannot sign.');
    openssl_x509_export($certificate, $certificatePem);
    openssl_pkey_export($key, $keyPem, null, ['config' => $config]);

    return ['cert' => $certificatePem, 'key' => $key, 'keyPem' => $keyPem];
};

$ca = $make('DB Studio Test CA', null, 'v3_ca');
$server = $make($host, $ca, 'v3_server');
$client = $make('dbstudio', $ca, 'v3_client');
$wrong = $make('Unrelated Test CA', null, 'v3_ca');

$files = [
    'ca.pem' => $ca['cert'], 'ca.key' => $ca['keyPem'],
    'server.pem' => $server['cert'], 'server.key' => $server['keyPem'],
    'client.pem' => $client['cert'], 'client.key' => $client['keyPem'],
    'wrong-ca.pem' => $wrong['cert'],
];

foreach ($files as $name => $content) {
    file_put_contents($real.DIRECTORY_SEPARATOR.$name, $content);
    @chmod($real.DIRECTORY_SEPARATOR.$name, str_ends_with($name, '.key') ? 0600 : 0644);
}

unlink($config);
$slash = static fn (string $name): string => str_replace('\\', '/', $real.'/'.$name);

echo "Test certificates written to {$real} (server name: {$host}).\n\n";
echo "PostgreSQL (postgresql.conf):\n  ssl = on\n  ssl_cert_file = '{$slash('server.pem')}'\n  ssl_key_file = '{$slash('server.key')}'\n  ssl_ca_file = '{$slash('ca.pem')}'\n\n";
echo "MariaDB / MySQL ([mysqld] in my.ini):\n  ssl-ca = {$slash('ca.pem')}\n  ssl-cert = {$slash('server.pem')}\n  ssl-key = {$slash('server.key')}\n\n";
echo "Then set DB_IT_TLS_DIR={$slash('')} in .env.testing.\n";
