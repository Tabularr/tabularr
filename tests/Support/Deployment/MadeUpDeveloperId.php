<?php

declare(strict_types=1);

namespace Tests\Support\Deployment;

use OpenSSLAsymmetricKey;
use OpenSSLCertificate;
use OpenSSLCertificateSigningRequest;
use PHPUnit\Framework\Assert;
use Tests\Support\Temp\TemporaryDirectory;

/**
 * Made-up certificates in the shape of Apple's Developer ID, for the tests of the release check
 * that reads a Mac signature's CMS blob.
 *
 * A Developer ID signature carries the signer's certificate, whose common name starts with
 * "Developer ID Application:" and whose organizational unit is the team's Team ID, issued by the
 * "Developer ID Certification Authority". `cms()` gives the DER of a CMS signed data blob that
 * carries such a certificate and its authority's, as codesign writes into the signature's CMS slot.
 */
final class MadeUpDeveloperId
{
    /** @var array<string, string> Each blob made so far, by what made it, because making keys is slow. */
    private static array $made = [];

    /**
     * The DER of a CMS blob signed by a certificate for `$team` named `$commonName`, issued by an
     * authority named `$authority`.
     */
    public static function cms(string $team, string $commonName = 'Developer ID Application: A Publisher', string $authority = 'Developer ID Certification Authority'): string
    {
        $key = $team . "\0" . $commonName . "\0" . $authority;
        if (isset(self::$made[$key])) {
            return self::$made[$key];
        }

        // openssl_cms_sign() reads and writes files only, so the blob is made in a directory
        // of its own that the shared helper removes whole.
        $dir = TemporaryDirectory::create('made-up-developer-id');
        $config = $dir . '/developer-id.cnf';
        file_put_contents($config, implode("\n", [
            '[req]', 'distinguished_name = name', '[name]',
            '[authority]', 'basicConstraints = critical,CA:TRUE', 'keyUsage = critical,keyCertSign',
            '[signer]', 'basicConstraints = critical,CA:FALSE', 'extendedKeyUsage = codeSigning', '',
        ]));
        $base = ['config' => $config, 'private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1', 'digest_alg' => 'sha256'];
        [$authorityCertificate, $authorityKey] = self::party(['commonName' => $authority, 'organizationalUnitName' => 'G2'], null, $base + ['x509_extensions' => 'authority']);
        [$signerCertificate, $signerKey] = self::party(
            ['commonName' => $commonName . ' (' . $team . ')', 'organizationalUnitName' => $team],
            [$authorityCertificate, $authorityKey],
            $base + ['x509_extensions' => 'signer'],
        );

        $content = $dir . '/code-directory.bin';
        $signed = $dir . '/signed.der';
        $chain = $dir . '/chain.pem';
        file_put_contents($content, 'a code directory');
        file_put_contents($chain, self::pem($authorityCertificate));
        Assert::assertTrue(
            openssl_cms_sign($content, $signed, $signerCertificate, $signerKey, null, OPENSSL_CMS_DETACHED | OPENSSL_CMS_BINARY, OPENSSL_ENCODING_DER, $chain),
            (string) openssl_error_string(),
        );
        $blob = (string) file_get_contents($signed);
        Assert::assertSame([], TemporaryDirectory::remove($dir));

        return self::$made[$key] = $blob;
    }

    /**
     * A certificate for `$subject` and its key, signed by `$issuer`'s key, or by its own when
     * `$issuer` is null.
     *
     * @param array<string, string> $subject
     * @param array{OpenSSLCertificate, OpenSSLAsymmetricKey}|null $issuer
     * @param array<string, mixed> $options
     *
     * @return array{OpenSSLCertificate, OpenSSLAsymmetricKey}
     */
    private static function party(array $subject, ?array $issuer, array $options): array
    {
        $key = openssl_pkey_new($options);
        Assert::assertInstanceOf(OpenSSLAsymmetricKey::class, $key, (string) openssl_error_string());
        // openssl_csr_new() takes the key by reference, so it gets a copy of its own.
        $requestKey = $key;
        $request = openssl_csr_new($subject, $requestKey, $options);
        Assert::assertInstanceOf(OpenSSLCertificateSigningRequest::class, $request, (string) openssl_error_string());
        $certificate = openssl_csr_sign($request, $issuer[0] ?? null, $issuer[1] ?? $key, 30, $options, random_int(1, PHP_INT_MAX));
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
