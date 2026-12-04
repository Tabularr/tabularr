<?php

declare(strict_types=1);

namespace Tests\Support\Deployment;

use OpenSSLAsymmetricKey;
use OpenSSLCertificate;
use OpenSSLCertificateSigningRequest;
use PHPUnit\Framework\Assert;

/**
 * A made-up certificate authority with the certificates around it, and the signed data a Windows
 * signature carries, so a test can sign a Setup the way Artifact Signing does and the ways it must
 * not be signed.
 *
 * The authority stands in for Microsoft ID Verified Code Signing PCA 2021: it issues an
 * intermediate, which issues the publisher's certificate, as Artifact Signing's own intermediates
 * do. Beside it are an impostor authority with the very same name and a certificate that signed
 * itself. A made-up timestamping authority stands in for Microsoft Public RSA Timestamping CA 2020
 * and issues the timestamper that signs each timestamp. Every key is a P-256 key made when the object is built, because they are made in a few
 * milliseconds and none of them may outlive the test.
 */
final class MadeUpCodeSigning
{
    /** The name of the made-up authority, which the impostor shares. */
    public const string AUTHORITY = 'Made-up Code Signing PCA';

    /** The made-up authority's certificate, which a test pins as the release pins Microsoft's. */
    public readonly string $authority;

    /** The name of the made-up timestamping authority. */
    public const string TIMESTAMP_AUTHORITY = 'Made-up Timestamping CA';

    /** The made-up timestamping authority's certificate, which a test pins as the release pins Microsoft's. */
    public readonly string $timestampAuthority;

    /**
     * The identity object identifier the publisher's certificate carries as an extended key usage,
     * as Artifact Signing writes one for each identity validation, which a test pins as the release
     * pins the publisher's.
     */
    public const string IDENTITY = '1.3.6.1.4.1.311.97.111.222.333.444';

    /** The identity of another customer of the same authority. */
    public const string OTHER_IDENTITY = '1.3.6.1.4.1.311.97.555.666.777.888';

    /** The object identifiers the signed data names, in DER. */
    private const string SIGNED_DATA = "\x06\x09\x2A\x86\x48\x86\xF7\x0D\x01\x07\x02";
    private const string INDIRECT_DATA = "\x06\x0A\x2B\x06\x01\x04\x01\x82\x37\x02\x01\x04";
    private const string PE_IMAGE_DATA = "\x06\x0A\x2B\x06\x01\x04\x01\x82\x37\x02\x01\x0F";
    private const string CONTENT_TYPE = "\x06\x09\x2A\x86\x48\x86\xF7\x0D\x01\x09\x03";
    private const string MESSAGE_DIGEST = "\x06\x09\x2A\x86\x48\x86\xF7\x0D\x01\x09\x04";
    private const string TIMESTAMP = "\x06\x0A\x2B\x06\x01\x04\x01\x82\x37\x03\x03\x01";
    private const string TIMESTAMP_INFO = "\x06\x0B\x2A\x86\x48\x86\xF7\x0D\x01\x09\x10\x01\x04";
    private const string SHA256 = "\x06\x09\x60\x86\x48\x01\x65\x03\x04\x02\x01";
    private const string ECDSA_SHA256 = "\x06\x08\x2A\x86\x48\xCE\x3D\x04\x03\x02";

    /** @var array<string, array{certificate: OpenSSLCertificate, key: OpenSSLAsymmetricKey}> */
    private array $parties = [];

    /** @var array<string, array<string, mixed>> */
    private array $options;

    /** @param string $dir An empty folder of the test's own, which holds the files openssl reads and writes. */
    public function __construct(private readonly string $dir)
    {
        $config = $dir . '/made-up-ca.cnf';
        file_put_contents($config, implode("\n", [
            '[req]', 'distinguished_name = name', '[name]',
            '[authority]', 'basicConstraints = critical,CA:TRUE', 'keyUsage = critical,keyCertSign',
            '[publisher]', 'basicConstraints = critical,CA:FALSE', 'extendedKeyUsage = codeSigning, 1.3.6.1.4.1.311.97.1.0, ' . self::IDENTITY,
            '[other-customer]', 'basicConstraints = critical,CA:FALSE', 'extendedKeyUsage = codeSigning, 1.3.6.1.4.1.311.97.1.0, ' . self::OTHER_IDENTITY,
            '[no-identity]', 'basicConstraints = critical,CA:FALSE', 'extendedKeyUsage = codeSigning',
            '[timestamper]', 'basicConstraints = critical,CA:FALSE', 'extendedKeyUsage = critical,timeStamping', '',
        ]));
        $base = ['config' => $config, 'private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1', 'digest_alg' => 'sha256'];
        $this->options = [
            'authority'      => $base + ['x509_extensions' => 'authority'],
            'publisher'      => $base + ['x509_extensions' => 'publisher'],
            'other-customer' => $base + ['x509_extensions' => 'other-customer'],
            'no-identity'    => $base + ['x509_extensions' => 'no-identity'],
            'timestamper'    => $base + ['x509_extensions' => 'timestamper'],
        ];

        $this->party('authority', self::AUTHORITY, null, 'authority');
        $this->party('intermediate', 'Made-up CS AOC CA', 'authority', 'authority');
        $this->party('publisher', 'Made-up Publisher', 'intermediate', 'publisher');
        $this->party('direct', 'Made-up Direct Publisher', 'authority', 'publisher');
        $this->party('impostor-authority', self::AUTHORITY, null, 'authority');
        $this->party('impostor', 'Made-up Publisher', 'impostor-authority', 'publisher');
        $this->party('self-signed', 'Made-up Publisher', null, 'publisher');
        $this->party('other-customer', 'Made-up Other Customer', 'intermediate', 'other-customer');
        $this->party('no-identity', 'Made-up Publisher', 'intermediate', 'no-identity');
        $this->party('timestamp-authority', self::TIMESTAMP_AUTHORITY, null, 'authority');
        $this->party('timestamper', 'Made-up Time Stamping Authority', 'timestamp-authority', 'timestamper');
        $this->party('self-timestamper', 'Made-up Time Stamping Authority', null, 'timestamper');
        $this->party('code-timestamper', 'Made-up Time Stamping Authority', 'timestamp-authority', 'no-identity');

        $this->authority = self::pem($this->parties['authority']['certificate']);
        $this->timestampAuthority = self::pem($this->parties['timestamp-authority']['certificate']);
    }

    /**
     * The DER of the signed data a signature by `$signer` carries over a program whose Authenticode
     * digest, in SHA-256, is `$digest`, with the certificates a signer sends along and the timestamp
     * signtool's /tr adds in the signer's unsigned attributes.
     *
     * `publisher` signs through the intermediate and sends it along, as Artifact Signing does;
     * `direct` holds a certificate the authority issued itself; `without-intermediate` signs as
     * `publisher` but leaves the intermediate out; `impostor` signs through the authority of the
     * same name; `self-signed` holds a certificate that signed itself; `tampered` is `publisher`
     * with the last byte of its signature changed; `other-content` signs one digest and carries
     * another; `untimestamped` carries no timestamp; `other-timestamp` carries a timestamp made for
     * other bytes than its signature; `late-timestamp` and `early-timestamp` carry a timestamp of a
     * time after the certificate expired or before it was valid; `other-customer` signs through
     * the same intermediate under another customer's identity; `no-identity` signs through it with
     * no identity at all; `retimed-timestamp` carries a timestamp whose time was changed after the
     * timestamper signed it; `unsigned-timestamp` carries a timestamp no timestamper signed;
     * `self-signed-timestamp` carries one a timestamper signed whose certificate signed itself;
     * `code-signing-timestamp` carries one signed with a certificate of the timestamping authority
     * that is not for timestamping; and `unreadable` is signed data cut off after its first bytes.
     * Every certificate is valid from the moment it is made for 30 days, and a timestamp's time is now.
     */
    public function signature(string $signer, string $digest): string
    {
        $sent = ['publisher' => ['intermediate'], 'impostor' => ['impostor-authority']];

        return match ($signer) {
            'tampered'             => $this->sign('publisher', $sent['publisher'], $digest, tamper: true),
            'other-content'        => $this->sign('publisher', $sent['publisher'], $digest, carried: hash('sha256', 'another program', true)),
            'untimestamped'        => $this->sign('publisher', $sent['publisher'], $digest, timestamp: false),
            'other-timestamp'      => $this->sign('publisher', $sent['publisher'], $digest, stamped: 'the signature of another program'),
            'late-timestamp'       => $this->sign('publisher', $sent['publisher'], $digest, time: time() + 40 * 86400),
            'early-timestamp'      => $this->sign('publisher', $sent['publisher'], $digest, time: time() - 2 * 86400),
            'retimed-timestamp'    => $this->sign('publisher', $sent['publisher'], $digest, timestamper: 'retimed'),
            'unsigned-timestamp'   => $this->sign('publisher', $sent['publisher'], $digest, timestamper: null),
            'self-signed-timestamp' => $this->sign('publisher', $sent['publisher'], $digest, timestamper: 'self-timestamper'),
            'code-signing-timestamp' => $this->sign('publisher', $sent['publisher'], $digest, timestamper: 'code-timestamper'),
            'other-customer', 'no-identity' => $this->sign($signer, $sent['publisher'], $digest),
            'without-intermediate' => $this->sign('publisher', [], $digest),
            'unreadable'           => "\x30\x82\x01\x00\x06\x09\x2A\x86\x48\x86\xF7\x0D\x01\x07\x02" . str_repeat('c', 40),
            default                => $this->sign($signer, $sent[$signer] ?? [], $digest),
        };
    }

    /**
     * The unsigned attribute that holds an RFC 3161 timestamp of `$signature` made at `$time`, or
     * now, as signtool's /tr adds it.
     */
    public static function timestampAttribute(string $signature, ?int $time = null): string
    {
        $info = self::der(0x30, self::der(0x02, "\x01") . self::der(0x06, "\x2A\x03\x04")
            . self::der(0x30, self::der(0x30, self::SHA256 . "\x05\x00") . self::der(0x04, hash('sha256', $signature, true)))
            . self::der(0x02, "\x2A") . self::der(0x18, gmdate('YmdHis', $time ?? time()) . 'Z'));
        $token = self::der(0x30, self::SIGNED_DATA . self::der(0xA0, self::der(0x30, self::der(0x02, "\x03")
            . self::der(0x31, self::der(0x30, self::SHA256 . "\x05\x00"))
            . self::der(0x30, self::TIMESTAMP_INFO . self::der(0xA0, self::der(0x04, $info)))
            . self::der(0x31, ''))));

        return self::der(0x30, self::TIMESTAMP . self::der(0x31, $token));
    }

    /**
     * The unsigned attribute that holds an RFC 3161 timestamp of `$signature` made at `$time`, or now,
     * signed by the party `$timestamper` as a timestamping authority signs it: its signed attributes
     * carry the digest of the timestamp's information, and its certificate goes along. `retimed` is
     * the timestamper's timestamp with its time moved a second after it was signed.
     */
    private function signedTimestampAttribute(string $signature, ?int $time, string $timestamper): string
    {
        $retimed = $timestamper === 'retimed';
        $party = $retimed ? 'timestamper' : $timestamper;
        $stampTime = $time ?? time();
        $info = static fn(int $at): string => self::der(0x30, self::der(0x02, "\x01") . self::der(0x06, "\x2A\x03\x04")
            . self::der(0x30, self::der(0x30, self::SHA256 . "\x05\x00") . self::der(0x04, hash('sha256', $signature, true)))
            . self::der(0x02, "\x2A") . self::der(0x18, gmdate('YmdHis', $at) . 'Z'));
        $attributes = self::der(0xA0, self::der(0x30, self::CONTENT_TYPE . self::der(0x31, self::TIMESTAMP_INFO))
            . self::der(0x30, self::MESSAGE_DIGEST . self::der(0x31, self::der(0x04, hash('sha256', $info($stampTime), true)))));
        $signed = '';
        Assert::assertTrue(openssl_sign("\x31" . substr($attributes, 1), $signed, $this->parties[$party]['key'], OPENSSL_ALGO_SHA256), (string) openssl_error_string());
        Assert::assertIsString($signed);
        $certificate = self::certificateDer($this->parties[$party]['certificate']);
        [$tbs] = self::inside($certificate);
        $fields = self::inside($tbs);
        $signerInfo = self::der(0x30, self::der(0x02, "\x01") . self::der(0x30, $fields[3] . $fields[1])
            . self::der(0x30, self::SHA256 . "\x05\x00") . $attributes . self::der(0x30, self::ECDSA_SHA256) . self::der(0x04, $signed));
        $token = self::der(0x30, self::SIGNED_DATA . self::der(0xA0, self::der(0x30, self::der(0x02, "\x03")
            . self::der(0x31, self::der(0x30, self::SHA256 . "\x05\x00"))
            . self::der(0x30, self::TIMESTAMP_INFO . self::der(0xA0, self::der(0x04, $info($retimed ? $stampTime + 1 : $stampTime))))
            . self::der(0xA0, $certificate) . self::der(0x31, $signerInfo))));

        return self::der(0x30, self::TIMESTAMP . self::der(0x31, $token));
    }

    /**
     * Signs the indirect data of a program as signtool does: the content is Authenticode's
     * SpcIndirectDataContent, which carries the program's digest, the signed attributes carry the
     * digest of that content, and the signer's key signs the attributes.
     *
     * @param list<string> $sent The parties whose certificates go along with the signer's.
     * @param string|null $carried The digest the content carries, when it is not `$digest`, which the attributes still sign.
     * @param string|null $stamped The bytes the timestamp was made for, when they are not the signature.
     * @param int|null $time The time the timestamp names, when it is not now.
     * @param string|null $timestamper The party that signs the timestamp, as {@see signedTimestampAttribute()} names it, or null for none.
     */
    private function sign(string $signer, array $sent, string $digest, bool $tamper = false, ?string $carried = null, bool $timestamp = true, ?string $stamped = null, ?int $time = null, ?string $timestamper = 'timestamper'): string
    {
        $indirect = static fn(string $programDigest): string => self::der(0x30, self::der(0x30, self::PE_IMAGE_DATA . self::der(0x30, self::der(0x03, "\x00")))
            . self::der(0x30, self::der(0x30, self::SHA256 . "\x05\x00") . self::der(0x04, $programDigest)));
        $content = $indirect($digest);
        // The message digest covers the content's value, without its own tag and length.
        $attributes = self::der(0xA0, self::der(0x30, self::CONTENT_TYPE . self::der(0x31, self::INDIRECT_DATA))
            . self::der(0x30, self::MESSAGE_DIGEST . self::der(0x31, self::der(0x04, hash('sha256', substr($content, 2), true)))));
        $signature = '';
        $ok = openssl_sign("\x31" . substr($attributes, 1), $signature, $this->parties[$signer]['key'], OPENSSL_ALGO_SHA256);
        Assert::assertTrue($ok, (string) openssl_error_string());
        Assert::assertIsString($signature);
        if ($tamper) {
            $signature = substr($signature, 0, -1) . chr(ord($signature[-1]) ^ 0x5A);
        }
        $certificate = self::certificateDer($this->parties[$signer]['certificate']);
        [$tbs] = self::inside($certificate);
        $fields = self::inside($tbs);
        $certificates = $certificate;
        foreach ($sent as $party) {
            $certificates .= self::certificateDer($this->parties[$party]['certificate']);
        }
        $signerInfo = self::der(0x30, self::der(0x02, "\x01") . self::der(0x30, $fields[3] . $fields[1])
            . self::der(0x30, self::SHA256 . "\x05\x00") . $attributes . self::der(0x30, self::ECDSA_SHA256)
            . self::der(0x04, $signature) . ($timestamp ? self::der(0xA1, $timestamper === null
                ? self::timestampAttribute($stamped ?? $signature, $time)
                : $this->signedTimestampAttribute($stamped ?? $signature, $time, $timestamper)) : ''));

        return self::der(0x30, self::SIGNED_DATA . self::der(0xA0, self::der(0x30, self::der(0x02, "\x01")
            . self::der(0x31, self::der(0x30, self::SHA256 . "\x05\x00"))
            . self::der(0x30, self::INDIRECT_DATA . self::der(0xA0, $carried === null ? $content : $indirect($carried)))
            . self::der(0xA0, $certificates) . self::der(0x31, $signerInfo))));
    }

    /** A DER element of `$tag` around `$contents`. */
    private static function der(int $tag, string $contents): string
    {
        $length = strlen($contents);
        if ($length < 0x80) {
            return pack('CC', $tag, $length) . $contents;
        }
        $bytes = ltrim(pack('N', $length), "\0");

        return pack('CC', $tag, 0x80 | strlen($bytes)) . $bytes . $contents;
    }

    /**
     * The elements inside the DER element `$der`, each with its tag and length.
     *
     * @return list<string>
     */
    private static function inside(string $der): array
    {
        [$at, $end] = self::bounds($der, 0);
        $elements = [];
        while ($at < $end) {
            [, $next] = self::bounds($der, $at);
            $elements[] = substr($der, $at, $next - $at);
            $at = $next;
        }

        return $elements;
    }

    /**
     * Where the contents of the DER element at `$at` begin, and where it ends.
     *
     * @return array{int, int}
     */
    private static function bounds(string $der, int $at): array
    {
        $length = ord($der[$at + 1]);
        $start = $at + 2;
        if ($length > 0x80) {
            $bytes = $length - 0x80;
            $length = 0;
            for ($i = 0; $i < $bytes; $i++) {
                $length = ($length << 8) | ord($der[$start + $i]);
            }
            $start += $bytes;
        }

        return [$start, $start + $length];
    }

    private static function certificateDer(OpenSSLCertificate $certificate): string
    {
        return (string) base64_decode(preg_replace('/-----[A-Z ]+-----|\s/', '', self::pem($certificate)) ?? '', true);
    }

    private function party(string $name, string $commonName, ?string $issuer, string $kind): void
    {
        $key = openssl_pkey_new($this->options[$kind]);
        Assert::assertInstanceOf(OpenSSLAsymmetricKey::class, $key, (string) openssl_error_string());
        // openssl_csr_new() takes the key by reference, so it gets a copy of its own.
        $requestKey = $key;
        $request = openssl_csr_new(['commonName' => $commonName], $requestKey, $this->options[$kind]);
        Assert::assertInstanceOf(OpenSSLCertificateSigningRequest::class, $request, (string) openssl_error_string());
        $certificate = openssl_csr_sign(
            $request,
            $issuer === null ? null : $this->parties[$issuer]['certificate'],
            $issuer === null ? $key : $this->parties[$issuer]['key'],
            30,
            $this->options[$kind],
            count($this->parties) + 1,
        );
        Assert::assertInstanceOf(OpenSSLCertificate::class, $certificate, (string) openssl_error_string());
        $this->parties[$name] = ['certificate' => $certificate, 'key' => $key];
    }

    private static function pem(OpenSSLCertificate $certificate): string
    {
        $pem = '';
        Assert::assertTrue(openssl_x509_export($certificate, $pem), (string) openssl_error_string());
        Assert::assertIsString($pem);

        return $pem;
    }
}
