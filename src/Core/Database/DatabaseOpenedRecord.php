<?php

declare(strict_types=1);

namespace App\Core\Database;

use App\Config\AppDataRoot;

/**
 * The file in the runtime directory that says this data root has opened a main database before.
 *
 * {@see DatabaseStartupCheck} stops a start whose database is missing when this record exists, so
 * a data root whose `config.json` was written before the first start still builds its first
 * database. The record names the database path it saw last.
 */
final readonly class DatabaseOpenedRecord
{
    /** The file name inside the runtime directory. */
    public const string FILE_NAME = AppDataRoot::DATABASE_OPENED;

    public function __construct(private string $path) {}

    /** The record in the runtime directory `$runtimeDir`. */
    public static function in(string $runtimeDir): self
    {
        return new self(rtrim($runtimeDir, '/\\') . '/' . self::FILE_NAME);
    }

    /** Notes that `$databasePath` opened, writing only when the record is missing or names another path. */
    public function record(string $databasePath): void
    {
        if ($this->databasePath() === $databasePath) {
            return;
        }
        $directory = dirname($this->path);
        if (!is_dir($directory)) {
            @mkdir($directory, 0775, true);
        }
        @file_put_contents($this->path, $databasePath, LOCK_EX);
    }

    public function exists(): bool
    {
        return is_file($this->path);
    }

    /** The database path the record names, or '' when there is no record. */
    public function databasePath(): string
    {
        $value = is_file($this->path) ? @file_get_contents($this->path) : false;

        return is_string($value) ? trim($value) : '';
    }
}
