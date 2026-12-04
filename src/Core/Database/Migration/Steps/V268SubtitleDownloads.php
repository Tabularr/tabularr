<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v267 to v268: creates `media_subtitle_downloads`, what a subtitle manager such as Bazarr
 * recorded about each subtitle it downloaded, keyed by the subtitle's content hash as the
 * subtitle checks are.
 *
 * The table starts empty. A subtitle the New Subtitles page lists from before the update gets
 * its row the first time the page shows it, once a Bazarr connection exists, and nothing else of
 * the database changes. See docs/SUBTITLE_MANAGER_CONNECTIONS.md "What Tabularr keeps of a download".
 */
final class V268SubtitleDownloads implements MigrationStep
{
    /** The table as this step made it. */
    private const string TABLE = <<<'SQL'
CREATE TABLE IF NOT EXISTS media_subtitle_downloads (
    subtitle_hash       TEXT    PRIMARY KEY,
    connection_id       INTEGER NOT NULL,
    outcome             TEXT    NOT NULL CHECK (outcome IN ('found', 'other_ids', 'not_listed')),
    provider            TEXT    NOT NULL DEFAULT '',
    score               REAL,
    matches_json        TEXT    NOT NULL DEFAULT '[]',
    missed_matches_json TEXT    NOT NULL DEFAULT '[]',
    action              TEXT,
    asked               INTEGER NOT NULL DEFAULT 1,
    read_at             TEXT    NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_media_subtitle_downloads_connection ON media_subtitle_downloads(connection_id);
SQL;

    public function targetVersion(): int
    {
        return 268;
    }

    public function describe(): string
    {
        return 'Holding the provider and the score of each subtitle a subtitle manager downloaded';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if (!$db->exec(self::TABLE)) {
            return Result::databaseFailure('Could not create the subtitle download table: ' . $db->lastErrorMsg())->withCategory($category);
        }

        return Result::success('The subtitle download table is ensured.', LogLevel::Debug)->withCategory($category);
    }
}
