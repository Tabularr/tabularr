<?php

declare(strict_types=1);

namespace App\Core\Database;

use App\Config\AppDataRoot;
use App\Core\Utils\Json;
use App\Core\Utils\PathNormalizer;

/**
 * The file in the runtime directory that says SQLite reported damage in one of the app's databases.
 *
 * It names every file the damage may be in. runtime.db is attached to the connection of
 * tabularr.db, and SQLite's "malformed" answer on that connection does not say which of the two
 * files is damaged, so {@see DatabaseDamageWatch} names both. Optimize Databases checks each file
 * by itself and narrows the marker to the damaged one, and a backup whose copy fails its check
 * names tabularr.db alone. It stays until Optimize Databases passes, a restore replaces
 * tabularr.db and it named no other file, or a start sets a damaged runtime.db aside. It is a
 * file rather than a row, because the database it describes may not take a write.
 */
final readonly class DatabaseDamageMarker
{
    /** The file name inside the runtime directory. */
    public const string FILE_NAME = AppDataRoot::DATABASE_DAMAGE;

    public function __construct(private string $path) {}

    /** The marker in the runtime directory `$runtimeDir`. */
    public static function in(string $runtimeDir): self
    {
        return new self(rtrim($runtimeDir, '/\\') . '/' . self::FILE_NAME);
    }

    /**
     * Records damage in one of `$databasePaths`, keeping the first report of an episode.
     *
     * @param list<string> $databasePaths Every file the damage may be in.
     * @return bool Whether this call wrote the marker.
     */
    public function record(array $databasePaths, string $detail): bool
    {
        if (is_file($this->path)) {
            return false;
        }

        return $this->write($databasePaths, $detail, false);
    }

    /**
     * Records what a check of each file found: the damaged files alone, replacing any earlier
     * report, because the check read each file by itself.
     *
     * @param list<string> $databasePaths
     */
    public function narrow(array $databasePaths, string $detail): bool
    {
        return $this->write($databasePaths, $detail, true);
    }

    /**
     * Takes `$databasePath` out of the report, after a restore replaced that file, and removes the
     * marker when it named no other file. The damage may be in the files it still names.
     */
    public function forget(string $databasePath): void
    {
        $damage = $this->read();
        if ($damage === null) {
            $this->clear();

            return;
        }
        $key = PathNormalizer::onDiskKey($databasePath);
        $left = array_values(array_filter($damage['databases'], static fn(string $path): bool => PathNormalizer::onDiskKey($path) !== $key));
        if ($left === []) {
            $this->clear();

            return;
        }
        if ($left !== $damage['databases']) {
            $this->write($left, $damage['detail'], false);
        }
    }

    /**
     * The recorded damage, or null when there is no marker or it cannot be read.
     *
     * @return array{databases: list<string>, detail: string, noticed: int, checked: bool}|null
     *         `checked` says that a check of each file named these, rather than a failed query.
     */
    public function read(): ?array
    {
        if (!is_file($this->path)) {
            return null;
        }

        $source = @file_get_contents($this->path);
        $decoded = is_string($source) ? Json::decodeValue($source, $error) : null;
        if (!is_array($decoded)) {
            return null;
        }
        $databases = is_array($decoded['databases'] ?? null) ? array_values(array_filter($decoded['databases'], is_string(...))) : [];

        return [
            'databases' => $databases,
            'detail'    => is_string($decoded['detail'] ?? null) ? $decoded['detail'] : '',
            'noticed'   => is_int($decoded['noticed'] ?? null) ? $decoded['noticed'] : 0,
            'checked'   => ($decoded['checked'] ?? false) === true,
        ];
    }

    public function exists(): bool
    {
        return is_file($this->path);
    }

    /** Removes the marker, after a check passed or a restore replaced the database. */
    public function clear(): void
    {
        if (is_file($this->path)) {
            @unlink($this->path);
        }
    }

    /** @param list<string> $databasePaths */
    private function write(array $databasePaths, string $detail, bool $checked): bool
    {
        $encoded = Json::encodeValue([
            'databases' => array_values($databasePaths),
            'detail'    => $detail,
            'noticed'   => time(),
            'checked'   => $checked,
        ]);
        if ($encoded === null) {
            return false;
        }

        $directory = dirname($this->path);
        if (!is_dir($directory)) {
            @mkdir($directory, 0775, true);
        }

        return @file_put_contents($this->path, $encoded, LOCK_EX) !== false;
    }
}
