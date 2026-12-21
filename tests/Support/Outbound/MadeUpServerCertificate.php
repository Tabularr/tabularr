<?php

declare(strict_types=1);

namespace Tests\Support\Outbound;

use OpenSSLAsymmetricKey;
use OpenSSLCertificate;
use PHPUnit\Framework\Assert;

/**
 * A certificate for 127.0.0.1 that a made-up authority signed, for a stand-in server of a test. A
 * client that checks certificates accepts the stand-in once it is given the authority's file.
 */
final readonly class MadeUpServerCertificate
{
    /** The authority that signed the certificate. */
    public string $authority;

    /** An authority of the same kind that signed nothing here, which a client must not accept the stand-in by. */
    public string $stranger;

    /** The certificate with its key, which the stand-in serves with. */
    public string $server;

    /** @param string $folder The folder the files are written in. */
    public function __construct(string $folder)
    {
        $config = $folder . '/openssl.cnf';
        file_put_contents($config, implode("\n", [
            '[req]', 'distinguished_name = name', '[name]',
            '[authority]', 'basicConstraints = critical,CA:TRUE', 'keyUsage = critical,keyCertSign',
            '[server]', 'basicConstraints = critical,CA:FALSE', 'subjectAltName = IP:127.0.0.1', 'extendedKeyUsage = serverAuth', '',
        ]));
        $options = ['config' => $config, 'private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1', 'digest_alg' => 'sha256'];
        [$authority, $authorityKey] = self::certificate('Made-up authority', null, $options + ['x509_extensions' => 'authority']);
        [$server, $serverKey]       = self::certificate('127.0.0.1', [$authority, $authorityKey], $options + ['x509_extensions' => 'server']);
        [$stranger]                 = self::certificate('Made-up authority', null, $options + ['x509_extensions' => 'authority']);
        $this->authority            = $folder . '/authority.pem';
        $this->stranger             = $folder . '/stranger.pem';
        $this->server               = $folder . '/server.pem';
        file_put_contents($this->authority, self::pem($authority));
        file_put_contents($this->stranger, self::pem($stranger));
        $key = '';
        Assert::assertTrue(openssl_pkey_export($serverKey, $key, null, $options), (string) openssl_error_string());
        Assert::assertIsString($key);
        file_put_contents($this->server, self::pem($server) . $key);
    }

    /**
     * @param array{OpenSSLCertificate, OpenSSLAsymmetricKey}|null $issuer
     * @param array<string, mixed> $options
     * @return array{OpenSSLCertificate, OpenSSLAsymmetricKey}
     */
    private static function certificate(string $name, ?array $issuer, array $options): array
    {
        $key = openssl_pkey_new($options);
        Assert::assertInstanceOf(OpenSSLAsymmetricKey::class, $key, (string) openssl_error_string());
        // openssl_csr_new() takes the key by reference, so it gets a copy of its own.
        $requestKey = $key;
        $request    = openssl_csr_new(['commonName' => $name], $requestKey, $options);
        Assert::assertNotFalse($request, (string) openssl_error_string());
        Assert::assertNotTrue($request);
        $certificate = openssl_csr_sign($request, $issuer[0] ?? null, $issuer[1] ?? $key, 2, $options, random_int(1, PHP_INT_MAX));
        Assert::assertInstanceOf(OpenSSLCertificate::class, $certificate, (string) openssl_error_string());

        return [$certificate, $key];
    }

    private static function pem(OpenSSLCertificate $certificate): string
    {
        $pem = '';
        Assert::assertTrue(openssl_x509_export($certificate, $pem), (string) openssl_error_string());
        Assert::assertIsString($pem);

        return $pem;
    }
}
