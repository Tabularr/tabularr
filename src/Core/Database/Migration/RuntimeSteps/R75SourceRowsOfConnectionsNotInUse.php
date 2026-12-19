<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeMigrationStep;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Owes a merge, once, of every title that a media manager or media server connection which is off,
 * deleted, or missing holds a title, season, or episode row of.
 *
 * Before this version the merge read the rows of a Sonarr, Radarr, Lidarr, Plex, Jellyfin, or Emby
 * connection whether it was on or not, so such a title stored values of a connection that the merge
 * now passes over. The debt goes into the owed work ledger of the main database as a plain merge, the one that
 * keeps a title, a year, and the IDs no source names any more, and the next scan, Clear Connection
 * Data, or Prune History and Logs repays it with no request to any connection. A title already owed
 * keeps what it owes. Step 73 owed the titles of metadata provider connections that are off.
 */
final class R75SourceRowsOfConnectionsNotInUse implements RuntimeMigrationStep
{
    /** The tables this step reads, each a title row or a season or episode row joined to its title. */
    private const array SOURCES = [
        'SELECT s.media_title_id, s.connection_id FROM "main"."mediamanager_titles" s',
        'SELECT v.media_title_id, s.connection_id FROM "main"."mediamanager_volumes" s JOIN "main"."media_volumes" v ON v.id = s.media_volume_id',
        'SELECT e.media_title_id, s.connection_id FROM "main"."mediamanager_entries" s JOIN "main"."media_entries" e ON e.id = s.media_entry_id',
        'SELECT s.media_title_id, s.connection_id FROM "main"."mediaserver_titles" s',
        'SELECT v.media_title_id, s.connection_id FROM "main"."mediaserver_volumes" s JOIN "main"."media_volumes" v ON v.id = s.media_volume_id',
        'SELECT e.media_title_id, s.connection_id FROM "main"."mediaserver_entries" s JOIN "main"."media_entries" e ON e.id = s.media_entry_id',
    ];

    public function targetVersion(): int
    {
        return 75;
    }

    public function describe(): string
    {
        return 'Merging again the titles that a media manager or media server connection that is off holds';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        $mainReady = (int) $main->querySingle("SELECT COUNT(*) FROM \"main\".sqlite_master WHERE type = 'table'
            AND name IN ('connections', 'media_titles', 'media_volumes', 'media_entries', 'scan_owed_work_items', 'scan_owed_sequences',
                'mediamanager_titles', 'mediamanager_volumes', 'mediamanager_entries', 'mediaserver_titles', 'mediaserver_volumes', 'mediaserver_entries')") === 12;
        if (!$mainReady) {
            return Result::success('The main database holds no media manager or media server rows to merge again.', LogLevel::Debug)->withCategory($category);
        }
        // The runtime steps run once the main database is current, so the debt goes into its ledger
        // with the next number of the ledger's sequence.
        $bumped = $main->exec("UPDATE \"main\".\"scan_owed_sequences\" SET value = value + 1 WHERE name = 'scan_owed_work_items'");
        $owed = $bumped && $main->exec(
            'INSERT INTO "main"."scan_owed_work_items" (reason, source, subject_id, subject_path, detail, written_at, written_seq)
             SELECT DISTINCT \'title-merge\', \'\', r.media_title_id, \'\', \'0\', CURRENT_TIMESTAMP,
                    (SELECT value FROM "main"."scan_owed_sequences" WHERE name = \'scan_owed_work_items\')
               FROM (' . implode(' UNION ', self::SOURCES) . ') r
              WHERE r.connection_id NOT IN (SELECT id FROM "main"."connections" WHERE enabled = 1 AND deleted_at IS NULL)
                AND EXISTS (SELECT 1 FROM "main"."media_titles" mt WHERE mt.id = r.media_title_id)
             ON CONFLICT(reason, source, subject_id, subject_path) DO NOTHING',
        );
        if (!$owed) {
            return Result::databaseFailure('Could not owe the merges of the titles a media manager or media server connection that is off holds: ' . $main->lastErrorMsg())->withCategory($category);
        }
        $count = $main->changes();
        if ($count > 0) {
            $logger->info(sprintf('%d titles held by a media manager or media server connection that is off are merged again by the next scan.', $count), $category);
        }

        return Result::success('The titles a media manager or media server connection that is off holds are owed a merge.', LogLevel::Debug)->withCategory($category);
    }
}
