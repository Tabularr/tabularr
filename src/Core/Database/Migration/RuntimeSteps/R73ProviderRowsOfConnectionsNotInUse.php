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
 * Owes a merge of every title that a metadata provider connection which is off, deleted, or missing
 * holds a row of, once.
 *
 * Before this version the merge read a provider's lowest connection whether it was on or not, so
 * such a title stored the text of a connection that the merge now passes over, as
 * {@see \App\MetadataProvider\Support\MetadataProviderWinningRow} rules. The debt goes into
 * the owed work ledger of the main database as a plain merge, the one that keeps a title, a year, and the IDs
 * no source names any more, and the next scan, Clear Connection Data, or Prune History and Logs
 * repays it with no request to the provider. A title already owed keeps what it owes.
 */
final class R73ProviderRowsOfConnectionsNotInUse implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 73;
    }

    public function describe(): string
    {
        return 'Merging again the titles that a metadata provider connection that is off holds';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        $mainReady = (int) $main->querySingle("SELECT COUNT(*) FROM \"main\".sqlite_master WHERE type = 'table'
            AND name IN ('connections', 'media_titles', 'metadataprovider_titles', 'scan_owed_work_items', 'scan_owed_sequences')") === 5;
        if (!$mainReady) {
            return Result::success('The main database holds no provider rows to merge again.', LogLevel::Debug)->withCategory($category);
        }
        // The runtime steps run once the main database is current, so the debt goes into its ledger
        // with the next number of the ledger's sequence.
        $bumped = $main->exec("UPDATE \"main\".\"scan_owed_sequences\" SET value = value + 1 WHERE name = 'scan_owed_work_items'");
        $owed = $bumped && $main->exec(
            "INSERT INTO \"main\".\"scan_owed_work_items\" (reason, source, subject_id, subject_path, detail, written_at, written_seq)
             SELECT DISTINCT 'title-merge', '', p.media_title_id, '', '0', CURRENT_TIMESTAMP,
                    (SELECT value FROM \"main\".\"scan_owed_sequences\" WHERE name = 'scan_owed_work_items')
               FROM \"main\".\"metadataprovider_titles\" p
              WHERE p.connection_id NOT IN (SELECT id FROM \"main\".\"connections\" WHERE enabled = 1 AND deleted_at IS NULL)
                AND EXISTS (SELECT 1 FROM \"main\".\"media_titles\" mt WHERE mt.id = p.media_title_id)
             ON CONFLICT(reason, source, subject_id, subject_path) DO NOTHING",
        );
        if (!$owed) {
            return Result::databaseFailure('Could not owe the merges of the titles a provider connection that is off holds: ' . $main->lastErrorMsg())->withCategory($category);
        }
        $count = $main->changes();
        if ($count > 0) {
            $logger->info(sprintf('%d titles held by a metadata provider connection that is off are merged again by the next scan.', $count), $category);
        }

        return Result::success('The titles a provider connection that is off holds are owed a merge.', LogLevel::Debug)->withCategory($category);
    }
}
