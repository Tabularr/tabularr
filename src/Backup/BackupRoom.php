<?php

declare(strict_types=1);

namespace App\Backup;

use App\Core\Database\SqliteConnection;
use App\Core\Files\MountTable;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;

/**
 * Says before a backup starts whether the database's disk has room for its working copy.
 *
 * Every backup is first written whole in {@see BackupWorkingFolder} beside the database. The copy
 * holds every page of the database but its free ones, so a disk with less free space than that
 * cannot take it. Without this check the copy fills the disk the running database writes to, and
 * then fails with SQLite's own words. A free space the system does not answer runs no check.
 */
final readonly class BackupRoom
{
    /** @param (\Closure(string): (float|false))|null $freeSpace The free bytes at a folder, a stand-in under test. */
    public function __construct(
        private ?\Closure $freeSpace = null,
        private MountTable $mounts = new MountTable(),
    ) {}

    /**
     * Why a backup of `$db` may not start in `$workingFolder`, or null when the disk has room.
     *
     * @return Result<never>|null
     */
    public function refusal(SqliteConnection $db, string $workingFolder): ?Result
    {
        $shortfall = $this->shortfall($db, $workingFolder);
        if ($shortfall === null) {
            return null;
        }

        return Result::fileSystemFailure(
            'The backup was not made, because ' . $shortfall . '. The copy is made in ' . LogText::path($workingFolder)
            . ' before it moves to the backup folder. Free up space on that disk and back up again.',
            LogLevel::Warning,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * What the disk lacks for a copy of `$db` in `$workingFolder`, as a clause that follows
     * "because", or null when it has room or does not say.
     */
    public function shortfall(SqliteConnection $db, string $workingFolder): ?string
    {
        $needed = self::copyBytes($db);
        $lack = $needed === null ? null : $this->lack($needed, $workingFolder);
        if ($lack === null) {
            return null;
        }

        return sprintf(
            'the disk that holds the database is too full for its copy: it needs %s free on %s, which has %s free',
            $lack['needed'],
            $lack['disk'],
            $lack['free'],
        );
    }

    /**
     * What the disk of `$folder` lacks for `$neededBytes`, or null when it has room or does not
     * say. The three values are written for a person: the bytes needed, the disk as a person
     * names it, and the bytes it has free.
     *
     * @return array{needed: string, disk: string, free: string}|null
     */
    public function lack(int $neededBytes, string $folder): ?array
    {
        $free = $this->freeBytes($folder);
        if ($free === null || $free >= $neededBytes) {
            return null;
        }
        $bytes = new ByteFormatter();

        return [
            'needed' => $bytes->format($neededBytes),
            'disk'   => $this->disk($folder),
            'free'   => $bytes->format($free),
        ];
    }

    /** The free bytes on the disk of `$folder`, or null when the system does not say. */
    public function freeBytes(string $folder): ?int
    {
        $existing = self::existingFolder($folder);
        if ($existing === null) {
            return null;
        }
        $free = $this->freeSpace !== null ? ($this->freeSpace)($existing) : @disk_free_space($existing);

        return $free === false ? null : (int) $free;
    }

    /** The disk of `$folder` as a person names it: a drive, a share, or a mount point. */
    public function disk(string $folder): string
    {
        $existing = self::existingFolder($folder);

        return $this->diskOf($existing ?? $folder);
    }

    /** The bytes `VACUUM INTO` writes for the main database of `$db`: its pages less its free ones. */
    private static function copyBytes(SqliteConnection $db): ?int
    {
        $pages = $db->querySingle('PRAGMA page_count');
        $free = $db->querySingle('PRAGMA freelist_count');
        $size = $db->querySingle('PRAGMA page_size');
        if (!is_numeric($pages) || !is_numeric($free) || !is_numeric($size)) {
            return null;
        }

        return max(0, Cast::toInt($pages) - Cast::toInt($free)) * Cast::toInt($size);
    }

    /** `$folder`, or its nearest parent that exists, since the working folder is made by the backup. */
    private static function existingFolder(string $folder): ?string
    {
        $path = PathNormalizer::normalize($folder);
        while (!is_dir($path)) {
            $parent = dirname($path);
            if ($parent === $path || $parent === '' || $parent === '.') {
                return null;
            }
            $path = $parent;
        }

        return $path;
    }

    /** The disk a folder is on, as a person names it: a drive, a share, or a mount point. */
    private function diskOf(string $folder): string
    {
        if (preg_match('#^([A-Za-z]:)(/|$)#', $folder, $drive) === 1) {
            return 'the drive ' . strtoupper($drive[1]);
        }
        if (preg_match('#^(//[^/]+/[^/]+)#', $folder, $share) === 1) {
            return 'the share ' . $share[1];
        }
        $mount = $this->mounts->mountPointFor($folder);

        return $mount === null ? 'the disk of ' . $folder : 'the disk mounted at ' . $mount;
    }
}
