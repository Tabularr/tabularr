<?php

declare(strict_types=1);

namespace App\Web\Setup;

use App\Web\Security\RuntimeKeyFile;

/**
 * The code Setup's address check hands a media manager, which `/hooks/check` accepts for a
 * few minutes.
 *
 * The check asks Sonarr, Radarr, or Lidarr to send its test message to `/hooks/check` with the
 * code as its password, before any token or trigger exists. Only this install signs a code its
 * hook accepts, so a passing test proves the address leads to this install and not merely to a
 * server. The code is the expiry, a nonce, and an HMAC of both under a key in the runtime
 * directory, so it needs no stored state and any worker checks it.
 */
class AddressCheckCode
{
    /** The file name of the signing key under the runtime directory. */
    public const string KEY_FILE = 'address-check.key';

    /** How long a code is accepted, in seconds. */
    public const int LIFETIME_SECONDS = 300;

    private readonly RuntimeKeyFile $keyFile;

    public function __construct(string $keyPath)
    {
        $this->keyFile = new RuntimeKeyFile($keyPath);
    }

    /** A fresh code, or '' when no key can be had. */
    public function issue(?int $now = null): string
    {
        $key = $this->keyFile->key(true);
        if ($key === null) {
            return '';
        }
        $expires = (string) (($now ?? time()) + self::LIFETIME_SECONDS);
        $nonce = bin2hex(random_bytes(16));

        return $expires . '.' . $nonce . '.' . self::sign($expires, $nonce, $key);
    }

    /** Whether `$code` is one this install signed and has not expired. */
    public function validates(#[\SensitiveParameter] string $code, ?int $now = null): bool
    {
        if (preg_match('/\A(\d{1,12})\.([a-f0-9]{32})\.([a-f0-9]{64})\z/', trim($code), $parts) !== 1) {
            return false;
        }
        if ((int) $parts[1] < ($now ?? time())) {
            return false;
        }
        $key = $this->keyFile->key(false);

        return $key !== null && hash_equals(self::sign($parts[1], $parts[2], $key), $parts[3]);
    }

    /** The signature, under a label of its own so no other signature under the key matches. */
    private static function sign(string $expires, string $nonce, #[\SensitiveParameter] string $key): string
    {
        return hash_hmac('sha256', 'address-check|' . $expires . '|' . $nonce, $key);
    }
}
