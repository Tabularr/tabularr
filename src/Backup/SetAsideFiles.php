<?php

declare(strict_types=1);

namespace App\Backup;

use App\Config\Config;
use App\Core\Database\SqliteFileSwap;
use App\Core\Files\FolderListing;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * The files Tabularr set aside under a `.set-aside-` name, which it never deletes by itself, and
 * the one way a person deletes one.
 *
 * `SqliteFileSwap::setAside()` moves a database aside under its name followed by `.set-aside-`, the
 * UTC date and time, and a number when that name is taken, with its `-wal` and `-shm` files beside it,
 * and `NewerDataRestore`, `DatabaseRecovery`, and `DatabaseStartupCheck` set files aside the same way,
 * `config.json` in the data folder among them. Such a file can be the only copy of what a newer
 * version recorded, as docs/DATABASE_RESTORE.md says, so only a person deletes one, from
 * Settings > Backups.
 *
 * A delete names a folder and a file name, and the name must be a set-aside name in that folder,
 * which no live database, lock file, staging copy, or path out of the folder is, so a delete can
 * reach only a set-aside file and its own sidecars.
 */
final readonly class SetAsideFiles
{
    /** A set-aside name: the file it was, the infix, the date and time, and a number when that name was taken. */
    private const string NAME = '/^(?<base>[A-Za-z0-9._-]+?)' . '\.set-aside-' . '(?<date>\d{8}-\d{6})(?:-\d{1,4})?$/D';

    /** The files SQLite keeps beside a database, which belong to the set-aside file they follow. */
    private const array SIDECARS = ['-wal', '-shm', '-journal'];

    public function __construct(
        private Config $config,
    ) {}

    /**
     * Every set-aside file in the databases folder, then in the data folder, newest first in each,
     * and by name within the same time. A data folder that is the databases folder itself, as a
     * db_dir set to the data folder makes it, is listed once, as the databases folder.
     *
     * @return list<SetAsideFile>
     */
    public function all(): array
    {
        $files = [];
        $listed = [];
        foreach (SetAsideFolder::cases() as $folder) {
            $path = $this->folder($folder);
            $real = realpath($path);
            $identity = $real === false ? $path : $real;
            if (in_array($identity, $listed, true)) {
                continue;
            }
            $listed[] = $identity;
            $found = [];
            foreach (@FolderListing::scan($path) ?: [] as $name) {
                $file = $this->file($folder, $name);
                if ($file !== null) {
                    $found[] = $file;
                }
            }
            usort($found, static fn(SetAsideFile $a, SetAsideFile $b): int => [$b->setAsideAt, $a->name] <=> [$a->setAsideAt, $b->name]);
            array_push($files, ...$found);
        }

        return $files;
    }

    /**
     * Deletes one set-aside file and its own sidecars.
     *
     * @return Result<null>
     */
    public function delete(SetAsideFolder $folder, string $name): Result
    {
        $file = $this->file($folder, $name);
        if ($file === null) {
            return Result::invalidArgumentFailure(
                LogText::name($name) . ' is not a file that Tabularr set aside, so it was not deleted.',
            )->withCategory(LogCategory::forClass(self::class));
        }

        $path = $this->folder($folder) . DIRECTORY_SEPARATOR . $name;
        foreach ([...self::SIDECARS, ''] as $sidecar) {
            if (!file_exists($path . $sidecar)) {
                continue;
            }
            error_clear_last();
            if (!@unlink($path . $sidecar)) {
                $reason = preg_replace('/^unlink\([^)]*\): /', '', error_get_last()['message'] ?? '') ?? '';

                return Result::fileSystemFailure(
                    'Tabularr could not delete ' . LogText::path($path . $sidecar)
                    . ($reason !== '' ? ', because the system said: ' . $reason : '') . '.',
                    LogLevel::Warning,
                )->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::success('Deleted ' . LogText::name($name) . ', ' . $file->description() . ' that Tabularr set aside.', LogLevel::Notice)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** The set-aside file of this name in the folder, or null when the name is none or no such file is there. */
    private function file(SetAsideFolder $folder, string $name): ?SetAsideFile
    {
        if (preg_match(self::NAME, $name, $match) !== 1 || !str_contains($name, SqliteFileSwap::SET_ASIDE_INFIX)) {
            return null;
        }
        $path = $this->folder($folder) . DIRECTORY_SEPARATOR . $name;
        if (!is_file($path) || is_link($path)) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Ymd-His', $match['date'], new \DateTimeZone('UTC'));
        if ($date === false) {
            return null;
        }
        $bytes = 0;
        foreach (['', ...self::SIDECARS] as $sidecar) {
            $size = is_file($path . $sidecar) ? @filesize($path . $sidecar) : false;
            $bytes += $size === false ? 0 : $size;
        }

        return new SetAsideFile($folder, $name, $match['base'], $date->format('Y-m-d H:i:s'), $bytes);
    }

    private function folder(SetAsideFolder $folder): string
    {
        return rtrim($folder === SetAsideFolder::Databases ? $this->config->getDbDir() : dirname($this->config->getConfigJsonPath()), '/\\');
    }
}
