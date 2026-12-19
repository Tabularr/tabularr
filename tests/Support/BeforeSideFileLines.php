<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Database\Migration\Steps\V358SideFileLines;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Utils\RowCast;
use PHPUnit\Framework\Assert;

/**
 * Puts `media_items` of a freshly built database back as it was before {@see V358SideFileLines}:
 * the kinds `title`, `entry`, `dedicated`, and `extra`, no column of a side file's video, and none
 * of the triggers of a side file's line, so a test of that step or an older one writes the rows the
 * version before held, which the current table's checks refuse.
 */
final class BeforeSideFileLines
{
    /** `media_items` as the version before {@see V358SideFileLines} held it. */
    private const string ITEMS_BEFORE = "CREATE TABLE media_items_before (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_title_id INTEGER NOT NULL,
                part_number INTEGER NOT NULL DEFAULT 1 CHECK (part_number > 0),
                kind TEXT NOT NULL DEFAULT 'title' CHECK (kind IN ('title', 'entry', 'dedicated', 'extra')),
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                extra_key TEXT CHECK ((kind = 'extra') = (extra_key IS NOT NULL)),
                media_title_extra_id INTEGER REFERENCES media_title_extras(id),
                FOREIGN KEY(media_title_id) REFERENCES media_titles(id),
                UNIQUE (id, media_title_id)
            )";

    public static function main(SqliteConnection $db): void
    {
        self::exec($db, 'PRAGMA foreign_keys = OFF');
        $result = $db->query("SELECT name, sql FROM sqlite_master WHERE type = 'trigger' AND (sql LIKE '%media_items%' OR name = 'media_new_subtitles_follow_file')");
        Assert::assertNotFalse($result, $db->lastErrorMsg());
        $triggers = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $triggers[RowCast::string($row[0] ?? null)] = RowCast::string($row[1] ?? null);
        }
        $result->finalize();
        $kept = [];
        foreach ($triggers as $name => $sql) {
            /* sql-identifier: the names sqlite_master gives for the triggers that name the table */
            self::exec($db, 'DROP TRIGGER "' . $name . '"');
            if (!str_contains($name, 'side_file') && $name !== 'media_new_subtitles_follow_file') {
                $kept[] = $sql;
            }
        }
        self::exec($db, self::ITEMS_BEFORE);
        self::exec($db, 'DROP TABLE media_items');
        self::exec($db, 'ALTER TABLE media_items_before RENAME TO media_items');
        self::exec($db, 'CREATE INDEX idx_media_items_lookup ON media_items(media_title_id, part_number)');
        self::exec($db, CurrentSchema::CURRENT_MEDIA_ITEMS_EXTRA_KEY_INDEX);
        self::exec($db, CurrentSchema::MEDIA_ITEMS_TITLE_EXTRA_INDEX);
        self::exec($db, CurrentSchema::newSubtitlesFollowFileTrigger());
        foreach ($kept as $sql) {
            self::exec($db, $sql);
        }
        self::exec($db, 'PRAGMA foreign_keys = ON');
    }

    private static function exec(SqliteConnection $db, string $sql): void
    {
        Assert::assertTrue($db->exec($sql), $sql . ' ' . $db->lastErrorMsg());
    }
}
