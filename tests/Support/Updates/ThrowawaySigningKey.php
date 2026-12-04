<?php

declare(strict_types=1);

namespace Tests\Support\Updates;

use App\Updates\UpdateSignature;
use App\Updates\UpdateSigningKey;
use PHPUnit\Framework\Assert;

/**
 * A signing key that exists for one test, and what it signs.
 *
 * It writes the bytes `ssh-keygen -Y sign` writes, which SignedFeedToolTest compares with the
 * real program's where one is installed.
 */
final readonly class ThrowawaySigningKey
{
    private \OpenSSLAsymmetricKey $private;

    public UpdateSigningKey $public;

    public function __construct(public string $comment = 'throwaway')
    {
        $private = openssl_pkey_new(['ed25519' => ['priv_key' => random_bytes(32)]]);
        Assert::assertInstanceOf(\OpenSSLAsymmetricKey::class, $private, (string) openssl_error_string());
        $details = openssl_pkey_get_details($private);
        $ed25519 = is_array($details) ? $details['ed25519'] ?? null : null;
        $raw = is_array($ed25519) ? $ed25519['pub_key'] ?? null : null;
        Assert::assertIsString($raw);
        $this->private = $private;
        $public = UpdateSigningKey::parse($this->lineOf($raw));
        Assert::assertInstanceOf(UpdateSigningKey::class, $public);
        $this->public = $public;
    }

    /** The key as a public key file holds it. */
    public function line(): string
    {
        return $this->lineOf(substr($this->public->blob, -32));
    }

    /** The base64 of a signature over a message, as the feed carries it. */
    public function sign(string $message, string $namespace = UpdateSignature::FEED, string $hash = 'sha512'): string
    {
        $signed = 'SSHSIG' . self::field($namespace) . self::field('') . self::field($hash) . self::field(hash($hash, $message, true));
        openssl_sign($signed, $signature, $this->private, 0);
        Assert::assertIsString($signature);

        return base64_encode('SSHSIG' . pack('N', 1) . self::field($this->public->blob) . self::field($namespace)
            . self::field('') . self::field($hash) . self::field(self::field('ssh-ed25519') . self::field($signature)));
    }

    /** A signature in the armor a `.sig` file has. */
    public function armored(string $message, string $namespace = UpdateSignature::RELEASE): string
    {
        return "-----BEGIN SSH SIGNATURE-----\n" . chunk_split($this->sign($message, $namespace), 70, "\n") . "-----END SSH SIGNATURE-----\n";
    }

    /**
     * The feed document for a release list, signed by each key at a time.
     *
     * @param array<array-key, mixed>|string $list The release list, or its JSON text.
     * @param list<self> $signers
     */
    public static function feed(array|string $list, string $issued, array $signers): string
    {
        $decoded = is_string($list) ? json_decode($list, true) : $list;
        $payload = is_array($decoded) ? json_encode(['issued' => $issued, ...$decoded], JSON_THROW_ON_ERROR) : (string) json_encode($list);

        return json_encode([
            'payload'    => base64_encode($payload),
            'signatures' => array_map(static fn(self $signer): string => $signer->sign($payload), $signers),
        ], JSON_THROW_ON_ERROR);
    }

    private function lineOf(string $raw): string
    {
        return 'ssh-ed25519 ' . base64_encode(self::field('ssh-ed25519') . self::field($raw)) . ' ' . $this->comment;
    }

    private static function field(string $value): string
    {
        return pack('N', strlen($value)) . $value;
    }
}
