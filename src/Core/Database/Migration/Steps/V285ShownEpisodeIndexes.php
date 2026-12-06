<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;

/**
 * v284 to v285: the two indexes of `mediaserver_entries` that Metadata Matches reads hold the
 * columns its pages sort and count by, so Wrong Episodes and Episode Matching answer quickly when
 * the database is not in memory.
 *
 * Wrong Episodes picks its 25 files from every file a media server shows wrong, and Episode
 * Matching counts every episode its 25 series have on each media server. With the narrower indexes
 * both read a row of the table for each of those files, and the rows lie spread over the whole
 * table, so on a large library a page fetches thousands of pages of the database from the disk and
 * takes seconds when the database is not in memory. The wider indexes hold what those reads ask
 * for, so the same pages fetch a few pages for each row they show.
 *
 * The step replaces each index under its own name, so the queries that name an index keep it. It
 * changes no row. One transaction covers it, so a failure changes nothing, and a second run finds
 * both indexes in their new shape and changes nothing either.
 */
final class V285ShownEpisodeIndexes implements MigrationStep
{
    /**
     * Each index this step makes, by name, copied from
     * {@see \App\Core\Database\Schema\CurrentSchema::SHOWN_EPISODE_INDEX} and
     * {@see \App\Core\Database\Schema\CurrentSchema::MEDIASERVER_ENTRY_INDEX} when the step shipped,
     * so a later change to those is made by a step of its own and never changes this one.
     *
     * @var array<string, string>
     */
    private const array INDEXES = [
        'idx_mediaserver_entries_shown_episode' => 'CREATE INDEX IF NOT EXISTS idx_mediaserver_entries_shown_episode
        ON mediaserver_entries(shown_episode, shown_episode_hidden_at, shown_episode_since, connection_id, media_entry_id) WHERE shown_episode IS NOT NULL',
        'idx_mediaserver_entries_media_entry' => 'CREATE INDEX IF NOT EXISTS idx_mediaserver_entries_media_entry
        ON mediaserver_entries(media_entry_id, connection_id, shown_episode, shown_episode_hidden_at)',
    ];

    public function targetVersion(): int
    {
        return 285;
    }

    public function describe(): string
    {
        return 'Reading the files a media server shows wrong from two wider indexes';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $found = $db->query("SELECT name, sql FROM sqlite_master WHERE type = 'index' AND name IN ('idx_mediaserver_entries_shown_episode', 'idx_mediaserver_entries_media_entry')");
        $rows = $found === false ? false : $found->fetchAll(SQLITE3_NUM);
        if ($rows === false) {
            $message = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not read the media server episode indexes: ' . $message)->withCategory($category);
        }
        $made = [];
        foreach ($rows as $row) {
            $made[RowCast::string($row[0] ?? null)] = RowCast::string($row[1] ?? null);
        }
        foreach (self::INDEXES as $name => $sql) {
            if (isset($made[$name]) && self::shape($made[$name]) === self::shape($sql)) {
                continue;
            }
            /* sql-identifier: the index names and their DDL are literal constants of this class */
            if ($db->exec('DROP INDEX IF EXISTS ' . $name) === false || $db->exec($sql) === false) {
                $message = $db->lastErrorMsg();
                $db->exec('ROLLBACK');

                return Result::databaseFailure('Could not make ' . LogText::name($name) . ' again: ' . $message)->withCategory($category);
            }
        }
        if ($db->exec('COMMIT') === false) {
            $message = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit the media server episode indexes: ' . $message)->withCategory($category);
        }

        return Result::success('Media server episode indexes made wider.', LogLevel::Debug)->withCategory($category);
    }

    /**
     * The columns and the condition of an index's DDL, so the stored text, which SQLite keeps
     * without `IF NOT EXISTS`, compares with this class's own.
     */
    private static function shape(string $sql): string
    {
        $from = strpos($sql, '(');

        return $from === false ? $sql : (string) preg_replace('/\s+/', ' ', substr($sql, $from));
    }
}
