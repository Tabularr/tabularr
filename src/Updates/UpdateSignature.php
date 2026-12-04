<?php

declare(strict_types=1);

namespace App\Updates;

/**
 * One signature in OpenSSH's SSHSIG format, as `ssh-keygen -Y sign` writes it.
 *
 * A signature names what it was made for, its namespace, so one made for a checksum file never
 * passes for the feed. OpenSSL checks it, because no bundled Linux or Windows runtime has sodium.
 */
final readonly class UpdateSignature
{
    /** What the update feed is signed for. */
    public const string FEED = 'tabularr-update-feed';

    /** What the files beside the downloads are signed for. */
    public const string RELEASE = 'tabularr-release';

    private const string MAGIC = 'SSHSIG';

    private const int VERSION = 1;

    private const string TYPE = 'ssh-ed25519';

    private const int SIGNATURE_BYTES = 64;

    /** No signature is larger, so a longer one is not read. */
    private const int MAX_BYTES = 1024;

    private function __construct(
        private string $keyBlob,
        private string $namespace,
        private string $reserved,
        private string $hash,
        private string $signature,
    ) {}

    /** A signature from the base64 text inside its armor, or null when it is not one. */
    public static function parse(string $base64): ?self
    {
        $bytes = strlen($base64) <= 2 * self::MAX_BYTES ? base64_decode($base64, true) : false;
        $start = self::MAGIC . pack('N', self::VERSION);
        if ($bytes === false || strlen($bytes) > self::MAX_BYTES || !str_starts_with($bytes, $start)) {
            return null;
        }

        $fields = self::fields(substr($bytes, strlen($start)));
        $signature = count($fields) === 5 ? self::fields($fields[4]) : [];
        if (count($signature) !== 2 || $signature[0] !== self::TYPE || strlen($signature[1]) !== self::SIGNATURE_BYTES) {
            return null;
        }
        if (!in_array($fields[3], ['sha256', 'sha512'], true)) {
            return null;
        }

        return new self($fields[0], $fields[1], $fields[2], $fields[3], $signature[1]);
    }

    /** A signature from a file `ssh-keygen -Y sign` wrote, or null when the text holds none. */
    public static function fromArmor(string $armor): ?self
    {
        return preg_match('~^-----BEGIN SSH SIGNATURE-----\s+([A-Za-z0-9+/=\s]+)-----END SSH SIGNATURE-----\s*$~D', $armor, $match) === 1
            ? self::parse((string) preg_replace('/\s+/', '', $match[1]))
            : null;
    }

    public function isBy(UpdateSigningKey $key): bool
    {
        return hash_equals($key->blob, $this->keyBlob);
    }

    /** Whether the key signed this message for this namespace. Anything but a yes is a no. */
    public function verifies(string $message, string $namespace, UpdateSigningKey $key): bool
    {
        if (!$this->isBy($key) || $this->namespace !== $namespace || !function_exists('openssl_verify')) {
            return false;
        }

        $signed = self::MAGIC . self::field($this->namespace) . self::field($this->reserved)
            . self::field($this->hash) . self::field(hash($this->hash, $message, true));

        return openssl_verify($signed, $this->signature, $key->pem(), 0) === 1;
    }

    private static function field(string $value): string
    {
        return pack('N', strlen($value)) . $value;
    }

    /** @return list<string> The length-prefixed fields that make up the bytes, or none when they do not. */
    private static function fields(string $bytes): array
    {
        $fields = [];
        while ($bytes !== '') {
            $length = strlen($bytes) >= 4 ? unpack('N', $bytes) : false;
            $size = is_array($length) && is_int($length[1] ?? null) ? $length[1] : PHP_INT_MAX;
            if ($size > strlen($bytes) - 4) {
                return [];
            }
            $fields[] = substr($bytes, 4, $size);
            $bytes = substr($bytes, 4 + $size);
        }

        return $fields;
    }
}
