<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Support;

/** Certificates of a test's own CA, as files in the test's `$dir`. */
trait MakesCertificates
{
    private function writePair(string $name, string $cert, string $key): void
    {
        file_put_contents($this->dir . "/{$name}.crt", $cert);
        file_put_contents($this->dir . "/{$name}.key", $key);
    }

    /** @return array{string, string} PEM certificate and key */
    private function certificate(string $commonName, ?string $caCert, ?string $caKey, bool $isCa = false, ?string $san = null): array
    {
        $config = $this->dir . '/openssl-' . bin2hex(random_bytes(4)) . '.cnf';
        file_put_contents($config, implode("\n", [
            '[req]', 'distinguished_name = dn', '[dn]',
            '[ext]', $isCa ? 'basicConstraints = critical,CA:TRUE' : 'basicConstraints = CA:FALSE',
            $isCa ? 'keyUsage = critical,keyCertSign,cRLSign' : 'subjectAltName = ' . ($san ?? 'DNS:' . $commonName),
            '',
        ]));
        $options = ['config' => $config, 'x509_extensions' => 'ext', 'digest_alg' => 'sha256'];
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        self::assertNotFalse($key);
        $csr = openssl_csr_new(['commonName' => $commonName], $key, $options);
        self::assertNotFalse($csr);
        $cert = openssl_csr_sign($csr, $caCert, $caKey ?? $key, 1, $options, random_int(1, PHP_INT_MAX));
        self::assertNotFalse($cert);
        openssl_x509_export($cert, $certPem);
        openssl_pkey_export($key, $keyPem, null, ['config' => $config]);

        return [$certPem, $keyPem];
    }
}
