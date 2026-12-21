<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\AppDataRoot;
use App\Config\SettingsRegistry;

/**
 * The two secrets that guard the database recovery page's choices, kept as files in the runtime directory.
 *
 * The form token stands in for the session's CSRF token, which cannot exist while the database
 * is unavailable. It is written into the page, so another site cannot read it and post a
 * choice. The recovery code stands in for sign-in. It is never written into the page, only
 * into a file on the server, so a choice proves the person can read the server's files.
 * Both are created on first use and removed after a choice succeeds. A run of wrong codes
 * replaces the code, so guessing starts over. A typed code is compared and counted under one
 * lock, so wrong codes sent at the same moment are all counted against the cap.
 */
final readonly class DatabaseRecoveryCodes
{
    public const string FORM_FILE_NAME = AppDataRoot::DATABASE_RECOVERY_FORM;
    public const string CODE_FILE_NAME = AppDataRoot::DATABASE_RECOVERY_CODE;
    public const string ATTEMPTS_FILE_NAME = AppDataRoot::DATABASE_RECOVERY_ATTEMPTS;

    /** Letters and digits that cannot be misread for each other. */
    private const string CODE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    private const int CODE_LENGTH = 10;

    /** How many times, 20 ms apart, an empty token or code file is read again before it counts as abandoned. */
    private const int EMPTY_FILE_REREADS = 10;

    public function __construct(private string $runtimeDir) {}

    /** The form token, created on first use. */
    public function formToken(): string
    {
        return $this->readOrCreate(self::FORM_FILE_NAME, static fn(): string => bin2hex(random_bytes(24)));
    }

    /** The recovery code, created on first use. */
    public function code(): string
    {
        return $this->readOrCreate(self::CODE_FILE_NAME, static function (): string {
            $code = '';
            for ($i = 0; $i < self::CODE_LENGTH; $i++) {
                $code .= self::CODE_ALPHABET[random_int(0, strlen(self::CODE_ALPHABET) - 1)];
            }

            return $code;
        });
    }

    /** Where the recovery code is kept, for the page to name. */
    public function codePath(): string
    {
        return $this->path(self::CODE_FILE_NAME);
    }

    public function acceptsFormToken(string $submitted): bool
    {
        $expected = $this->read(self::FORM_FILE_NAME);

        return $expected !== '' && hash_equals($expected, trim($submitted));
    }

    /** Compares a typed code without regard to case, spaces or dashes. */
    public function acceptsCode(string $submitted): bool
    {
        $expected = $this->read(self::CODE_FILE_NAME);
        $typed = strtoupper((string) preg_replace('/[\s-]+/', '', $submitted));

        return $expected !== '' && hash_equals($expected, $typed);
    }

    /**
     * Compares a typed code and counts it when it is wrong, replacing the code once
     * {@see SettingsRegistry::DATABASE_RECOVERY_CODE_ATTEMPTS} wrong codes have arrived.
     */
    public function verifyCode(string $submitted): RecoveryCodeVerdict
    {
        if (!is_dir($this->runtimeDir)) {
            @mkdir($this->runtimeDir, 0775, true);
        }
        $handle = @fopen($this->path(self::ATTEMPTS_FILE_NAME), 'c+');
        if ($handle === false) {
            if ($this->acceptsCode($submitted)) {
                return RecoveryCodeVerdict::Accepted;
            }
            // A count that cannot be kept cannot cap anything, so the code is replaced now.
            $this->remove(self::CODE_FILE_NAME);

            return RecoveryCodeVerdict::Replaced;
        }

        try {
            flock($handle, LOCK_EX);
            if ($this->acceptsCode($submitted)) {
                return RecoveryCodeVerdict::Accepted;
            }
            $attempts = (int) trim((string) stream_get_contents($handle)) + 1;
            $replaced = $attempts >= SettingsRegistry::DATABASE_RECOVERY_CODE_ATTEMPTS;
            if ($replaced) {
                $this->remove(self::CODE_FILE_NAME);
                $attempts = 0;
            }
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, (string) $attempts);
            fflush($handle);

            return $replaced ? RecoveryCodeVerdict::Replaced : RecoveryCodeVerdict::Wrong;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
            @chmod($this->path(self::ATTEMPTS_FILE_NAME), 0600);
        }
    }

    /** Removes every file, so the next unavailable start issues new ones. */
    public function clear(): void
    {
        foreach ([self::FORM_FILE_NAME, self::CODE_FILE_NAME, self::ATTEMPTS_FILE_NAME] as $name) {
            $this->remove($name);
        }
    }

    /** @param \Closure(): string $create */
    private function readOrCreate(string $name, \Closure $create): string
    {
        $existing = $this->read($name);
        if ($existing !== '') {
            return $existing;
        }

        $value = $create();
        if (!is_dir($this->runtimeDir)) {
            @mkdir($this->runtimeDir, 0775, true);
        }
        // Exclusive creation, so two workers rendering the page at once agree on one value. An
        // empty file left by a process that died between creating and writing it would
        // otherwise refuse every choice until someone deleted it.
        $this->removeAbandonedEmptyFile($name);
        $handle = @fopen($this->path($name), 'x');
        if ($handle === false) {
            $raced = $this->read($name);

            return $raced !== '' ? $raced : $value;
        }
        fwrite($handle, $value);
        fclose($handle);
        @chmod($this->path($name), 0600);

        return $value;
    }

    /** Removes an empty file nobody writes into, which a live writer fills within microseconds. */
    private function removeAbandonedEmptyFile(string $name): void
    {
        $path = $this->path($name);
        for ($i = 0; $i < self::EMPTY_FILE_REREADS; $i++) {
            clearstatcache(true, $path);
            if (!is_file($path) || (int) @filesize($path) > 0) {
                return;
            }
            usleep(20_000);
        }
        @unlink($path);
    }

    private function read(string $name): string
    {
        $path = $this->path($name);
        $value = is_file($path) ? @file_get_contents($path) : false;

        return is_string($value) ? trim($value) : '';
    }

    private function remove(string $name): void
    {
        $path = $this->path($name);
        if (is_file($path)) {
            @unlink($path);
        }
    }

    private function path(string $name): string
    {
        return rtrim($this->runtimeDir, '/\\') . '/' . $name;
    }
}
