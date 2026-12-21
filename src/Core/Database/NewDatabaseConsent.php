<?php

declare(strict_types=1);

namespace App\Core\Database;

use App\Config\AppDataRoot;

/**
 * The file in the runtime directory that says a person chose to start with a new database.
 *
 * {@see DatabaseStartupCheck} stops a start of a used install whose database is missing or empty,
 * and this consent lets the next start build a new one. That start removes it
 * once the database is built, so a database lost later stops a start again.
 */
final readonly class NewDatabaseConsent
{
    /** The file name inside the runtime directory. */
    public const string FILE_NAME = AppDataRoot::NEW_DATABASE_CONSENT;

    public function __construct(private string $path) {}

    /** The consent in the runtime directory `$runtimeDir`. */
    public static function in(string $runtimeDir): self
    {
        return new self(rtrim($runtimeDir, '/\\') . '/' . self::FILE_NAME);
    }

    /** Records the choice, and reports whether the file was written. */
    public function grant(): bool
    {
        $directory = dirname($this->path);
        if (!is_dir($directory)) {
            @mkdir($directory, 0775, true);
        }

        return @file_put_contents($this->path, (string) time(), LOCK_EX) !== false;
    }

    public function granted(): bool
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
