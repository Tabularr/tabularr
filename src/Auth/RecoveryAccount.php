<?php

declare(strict_types=1);

namespace App\Auth;

use App\Config\AppDataRoot;
use App\Core\Utils\Json;

/**
 * The sign-in account chosen on the database recovery page, kept until a new database holds it.
 *
 * The account lives in the database, so Start New Database with sign-in turned on would leave
 * none, and every visit would be refused. The page saves the username and the password's hash
 * here, readable only by the app, and {@see RecoveryAccountInstaller} moves them into the new
 * database. A plaintext password never reaches this file.
 */
final readonly class RecoveryAccount
{
    /** The file name inside the runtime directory. */
    public const string FILE_NAME = AppDataRoot::DATABASE_RECOVERY_ACCOUNT;

    public function __construct(private string $path) {}

    /** The account file in the runtime directory `$runtimeDir`. */
    public static function in(string $runtimeDir): self
    {
        return new self(rtrim($runtimeDir, '/\\') . '/' . self::FILE_NAME);
    }

    /** Saves the account, and reports whether the file was written. */
    public function store(string $username, #[\SensitiveParameter] string $passwordHash): bool
    {
        $directory = dirname($this->path);
        if (!is_dir($directory)) {
            @mkdir($directory, 0775, true);
        }
        $json = Json::encodeValue(['username' => $username, 'password_hash' => $passwordHash]);
        if ($json === null || @file_put_contents($this->path, $json, LOCK_EX) === false) {
            return false;
        }
        @chmod($this->path, 0600);

        return true;
    }

    /**
     * The saved account, or null when there is none or the file cannot be read.
     *
     * @return array{username: string, passwordHash: string}|null
     */
    public function read(): ?array
    {
        $raw = is_file($this->path) ? @file_get_contents($this->path) : false;
        $data = is_string($raw) ? Json::decodeObjectOrEmpty($raw) : [];
        $username = $data['username'] ?? null;
        $hash = $data['password_hash'] ?? null;
        if (!is_string($username) || !is_string($hash) || $username === '' || $hash === '') {
            return null;
        }

        return ['username' => $username, 'passwordHash' => $hash];
    }

    public function exists(): bool
    {
        return is_file($this->path);
    }

    public function clear(): void
    {
        if (is_file($this->path)) {
            @unlink($this->path);
        }
    }
}
