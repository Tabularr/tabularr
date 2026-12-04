<?php

declare(strict_types=1);

namespace Tests\Support\Config;

use App\Config\Config;
use App\Config\SettingsRegistry;
use Override;

/**
 * A {@see Config} answering the directory getters and the file-backed booleans a test names.
 *
 * The real one loads config.json and opens the settings table in its constructor, which a
 * test about which directories belong to the app has no use for, so that constructor is
 * skipped. An unnamed directory answers the empty string and an unnamed boolean answers its
 * registry default, which is what the real one does for an unset key.
 */
final class FixedDirectoriesConfig extends Config
{
    /**
     * @param array<string, string> $directories any of log, db, dbBackup, trash, temp,
     *        transcode, each an absolute path
     * @param array<string, bool> $fileBooleans config.json-backed setting key to its value
     */
    public function __construct(
        private readonly string $dataRoot,
        private readonly array  $directories = [],
        private readonly array  $fileBooleans = [],
    ) {}

    #[Override]
    public function getDataDir(): string
    {
        return $this->dataRoot;
    }

    #[Override]
    public function getLogDir(): string
    {
        return $this->directoryOr('log', 'logs');
    }

    #[Override]
    public function getDbDir(): string
    {
        return $this->directoryOr('db', 'databases');
    }

    #[Override]
    public function getDbBackupDir(): string
    {
        return $this->directoryOr('dbBackup', 'backups');
    }

    /** Trash has no data-root fallback in the real Config either. */
    #[Override]
    public function getTrashDir(): string
    {
        return $this->directories['trash'] ?? '';
    }

    #[Override]
    public function getTempDir(): string
    {
        return $this->directoryOr('temp', 'temp');
    }

    #[Override]
    public function getTranscodeDir(): string
    {
        return $this->directoryOr('transcode', 'transcode');
    }

    #[Override]
    public function fileSettingBool(string $key): bool
    {
        return $this->fileBooleans[$key] ?? SettingsRegistry::defaultBool($key);
    }

    private function directoryOr(string $name, string $subdirectory): string
    {
        return $this->directories[$name] ?? $this->dataRoot . '/' . $subdirectory;
    }
}
