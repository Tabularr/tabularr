<?php

declare(strict_types=1);

namespace App\Backup\Recovery;

use App\Config\AppDataRoot;

/**
 * The name of a backup an update made before its first schema step, and what the name says.
 *
 * {@see \App\Backup\PreUpdateBackup} names each one `pre_update_`, the version of Tabularr that
 * updated, `_from_v` and the schema it updated from, and the time in UTC, as in
 * `pre_update_v0.2.0.16300-beta_from_v288_20261204_101500.db.gz`. The restore offer reads the
 * name back, because the database that would hold the backup's row is the one it replaces.
 */
final readonly class PreUpdateBackupName
{
    public const string PREFIX = AppDataRoot::PRE_UPDATE_BACKUP_PREFIX;

    /**
     * What follows the name of the copy of config.json the update keeps beside its backup, in
     * place of `.db`, as in `pre_update_v0.2.0.16300-beta_from_v288_20261204_101500.config.json`.
     */
    public const string SETTINGS_SUFFIX = AppDataRoot::PRE_UPDATE_SETTINGS_SUFFIX;

    /** The version, the schema it updated from, and the date and time, with `.db` or `.db.gz`. */
    private const string PATTERN = '/^pre_update_(v\d[^_]*)_from_v(\d+)_(\d{8})_(\d{6})\.db(?:\.gz)?$/';

    private function __construct(
        public string $fileName,
        /** The version of Tabularr that made it, as {@see \App\Core\AppVersion::display()} wrote it. */
        public string $updatedBy,
        /** The schema of the database it holds. */
        public int    $fromSchema,
        /** When it was made, as a Unix timestamp. */
        public int    $madeAt,
    ) {}

    /** The name without its suffix, for a backup made now by `$updatedBy` from schema `$fromSchema`. */
    public static function stem(string $updatedBy, int $fromSchema, int $now): string
    {
        return self::PREFIX . $updatedBy . '_from_v' . $fromSchema . '_' . gmdate('Ymd_His', $now);
    }

    /**
     * The copy of config.json the update kept beside the backup at `$backupPath`, in the same
     * folder and under the same name, or null when `$backupPath` is not a backup an update made.
     */
    public static function settingsBeside(string $backupPath): ?string
    {
        $fileName = basename(str_replace('\\', '/', $backupPath));
        if (self::parse($fileName) === null) {
            return null;
        }

        return substr($backupPath, 0, -strlen($fileName)) . (string) preg_replace('/\.db(?:\.gz)?$/', '', $fileName) . self::SETTINGS_SUFFIX;
    }

    /** What the file name says, or null when it is not the name of a backup an update made. */
    public static function parse(string $fileName): ?self
    {
        if (preg_match(self::PATTERN, $fileName, $parts) !== 1) {
            return null;
        }
        $madeAt = \DateTimeImmutable::createFromFormat('!Ymd His', $parts[3] . ' ' . $parts[4], new \DateTimeZone('UTC'));
        if ($madeAt === false) {
            return null;
        }

        return new self($fileName, $parts[1], (int) $parts[2], $madeAt->getTimestamp());
    }
}
