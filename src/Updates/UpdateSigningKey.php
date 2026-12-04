<?php

declare(strict_types=1);

namespace App\Updates;

/**
 * One Ed25519 public key in OpenSSH's format, which signs the update feed and the downloads.
 */
final readonly class UpdateSigningKey
{
    private const string TYPE = 'ssh-ed25519';

    /** The DER bytes every Ed25519 public key starts with, from RFC 8410. */
    private const string DER_PREFIX = "\x30\x2a\x30\x05\x06\x03\x2b\x65\x70\x03\x21\x00";

    private const int RAW_BYTES = 32;

    /**
     * @param string $blob    The key as OpenSSH writes it, decoded.
     * @param string $comment The text after the key on its line, which names its owner.
     */
    private function __construct(
        public string $blob,
        public string $comment,
    ) {}

    /** The key on one line of an OpenSSH public key file, or null when the line holds none. */
    public static function parse(string $line): ?self
    {
        $parts = preg_split('/\s+/', trim($line), 3) ?: [];
        $blob = ($parts[0] ?? '') === self::TYPE ? base64_decode($parts[1] ?? '', true) : false;
        $header = self::header();
        if ($blob === false || strlen($blob) !== strlen($header) + self::RAW_BYTES || !str_starts_with($blob, $header)) {
            return null;
        }

        return new self($blob, $parts[2] ?? '');
    }

    /** The fingerprint `ssh-keygen -l` prints. */
    public function fingerprint(): string
    {
        return 'SHA256:' . rtrim(base64_encode(hash('sha256', $this->blob, true)), '=');
    }

    /** The key as OpenSSL reads it. */
    public function pem(): string
    {
        return "-----BEGIN PUBLIC KEY-----\n"
            . base64_encode(self::DER_PREFIX . substr($this->blob, -self::RAW_BYTES))
            . "\n-----END PUBLIC KEY-----\n";
    }

    private static function header(): string
    {
        return pack('N', strlen(self::TYPE)) . self::TYPE . pack('N', self::RAW_BYTES);
    }
}
