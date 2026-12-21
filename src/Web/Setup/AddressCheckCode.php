<?php

declare(strict_types=1);

namespace App\Web\Setup;

use App\Config\AppDataRoot;
use App\Web\Security\RuntimeKeyFile;

/**
 * The code Setup's address check hands a media manager, which `/hooks/check` accepts for a
 * few minutes.
 *
 * The check asks Sonarr, Radarr, or Lidarr to send its test message to `/hooks/check` with the
 * code as its password, before any token or trigger exists. The code is the expiry, a nonce, and
 * an HMAC of both under a key in the runtime directory, so any worker checks it. The app reports
 * a test as passed whenever the address answered with a success, which a server that answers
 * every request does too, so the hook also leaves a receipt for each code it accepts, a file
 * named after the code in a folder beside the key, and only a test whose receipt
 * {@see wasReceived()} finds proves that the address leads to this install.
 */
class AddressCheckCode
{
    /** The file name of the signing key under the runtime directory. */
    public const string KEY_FILE = AppDataRoot::ADDRESS_CHECK_KEY;

    /** The folder beside the key that holds a receipt for each code the hook accepted. */
    public const string RECEIPT_DIR = AppDataRoot::ADDRESS_CHECK_RECEIPTS_FOLDER;

    /** How long a code is accepted, in seconds. */
    public const int LIFETIME_SECONDS = 300;

    /** A code as {@see issue()} writes it: the expiry, the nonce, and the signature. */
    private const string CODE_PATTERN = '/\A(\d{1,12})\.([a-f0-9]{32})\.([a-f0-9]{64})\z/';

    private readonly RuntimeKeyFile $keyFile;

    private readonly string $receiptDir;

    public function __construct(string $keyPath)
    {
        $this->keyFile = new RuntimeKeyFile($keyPath);
        $this->receiptDir = dirname($keyPath) . '/' . self::RECEIPT_DIR;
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
        if (preg_match(self::CODE_PATTERN, trim($code), $parts) !== 1) {
            return false;
        }
        if ((int) $parts[1] < ($now ?? time())) {
            return false;
        }
        $key = $this->keyFile->key(false);

        return $key !== null && hash_equals(self::sign($parts[1], $parts[2], $key), $parts[3]);
    }

    /**
     * What the hook does with a code it was sent: whether the code {@see validates()}, and when it
     * does, a receipt for it that {@see wasReceived()} finds, so the check that issued the code
     * knows the test reached this install. False when the receipt cannot be written, because a test
     * this install cannot prove it received proves nothing.
     */
    public function accept(#[\SensitiveParameter] string $code, ?int $now = null): bool
    {
        $now ??= time();
        if (!$this->validates($code, $now)) {
            return false;
        }
        if (!is_dir($this->receiptDir) && !@mkdir($this->receiptDir, 0700, true) && !is_dir($this->receiptDir)) {
            return false;
        }
        $this->pruneReceipts($now);

        return @file_put_contents($this->receiptPath($code), '') !== false;
    }

    /**
     * Whether the hook of this install accepted `$code`, which the check that issued it asks once
     * the app said its test passed. A receipt proves one check, so it is gone once read.
     */
    public function wasReceived(#[\SensitiveParameter] string $code): bool
    {
        if (preg_match(self::CODE_PATTERN, trim($code)) !== 1) {
            return false;
        }
        $path = $this->receiptPath($code);
        clearstatcache(true, $path);

        return is_file($path) && @unlink($path);
    }

    /** The receipt's file, named by the code's expiry and nonce, which a check of its pattern keeps to those characters. */
    private function receiptPath(#[\SensitiveParameter] string $code): string
    {
        [$expires, $nonce] = explode('.', trim($code), 3);

        return $this->receiptDir . '/' . $expires . '.' . $nonce;
    }

    /** Removes the receipts of codes that expired, which a check that never asked leaves behind. */
    private function pruneReceipts(int $now): void
    {
        foreach (glob($this->receiptDir . '/*.*') ?: [] as $receipt) {
            $expires = strstr(basename($receipt), '.', true);
            if ($expires !== false && ctype_digit($expires) && (int) $expires < $now) {
                @unlink($receipt);
            }
        }
    }

    /** The signature, under a label of its own so no other signature under the key matches. */
    private static function sign(string $expires, string $nonce, #[\SensitiveParameter] string $key): string
    {
        return hash_hmac('sha256', 'address-check|' . $expires . '|' . $nonce, $key);
    }
}
