<?php

declare(strict_types=1);

namespace Tests\Support\Library;

use App\Core\Database\SqliteConnection;
use App\Core\Files\FileTypeService;
use App\Core\Utils\RowCast;
use PHPUnit\Framework\Assert;

/**
 * Asserts that `media_item_live_files` counts, for every line, the live video and audio files the
 * line holds, as {@see \App\Library\Identity\MediaIdentityRepository::lineOf()} reads them. A test of
 * a writer that makes a file live or not live on a line calls it after the writer ran, so a writer
 * that leaves the count behind fails its test.
 */
final class LiveFileCounts
{
    /**
     * Asserts the count where the database holds it, and does nothing for a database a test built
     * without it, so a base class of many tests calls it in its tear down.
     */
    public static function assertKeptWhereCounted(?SqliteConnection $db, string $after = 'the test'): void
    {
        if ($db === null || $db->querySingle("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'media_item_live_files'") === null) {
            return;
        }
        self::assertKept($db, $after);
    }

    public static function assertKept(SqliteConnection $db, string $after = 'the test'): void
    {
        $live = [];
        $rows = $db->query('SELECT media_item_id, file_extension FROM media_files WHERE deleted_at IS NULL AND media_item_id IS NOT NULL');
        Assert::assertNotFalse($rows, $db->lastErrorMsg());
        while (is_array($row = $rows->fetchArray(SQLITE3_ASSOC))) {
            $extension = strtolower(RowCast::string($row['file_extension']));
            if ($extension === '' || FileTypeService::isPrimaryMediaExtension($extension)) {
                $item = RowCast::int($row['media_item_id']);
                $live[$item] = ($live[$item] ?? 0) + 1;
            }
        }
        $counts = [];
        $rows = $db->query('SELECT media_item_id, live_files FROM media_item_live_files');
        Assert::assertNotFalse($rows, $db->lastErrorMsg());
        while (is_array($row = $rows->fetchArray(SQLITE3_ASSOC))) {
            $counts[RowCast::int($row['media_item_id'])] = RowCast::int($row['live_files']);
        }
        ksort($live);
        ksort($counts);
        Assert::assertSame($live, $counts, "The count of the live files of each line after $after is the live files each line holds.");
    }
}
