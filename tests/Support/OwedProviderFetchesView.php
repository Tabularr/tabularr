<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Database\SqliteConnection;
use App\Library\Owed\OwedWorkLedger;
use PHPUnit\Framework\Assert;

/**
 * Gives a test the owed metadata provider fetches as rows of their own, `owed_provider_fetches`,
 * with the columns they had before V349OwedWork moved them into the owed work ledger, so a test
 * that writes or reads one fetch keeps reading as the domain speaks.
 *
 * The view is temporary to the connection, and its triggers write each insert, update, and delete
 * through to the ledger rows of {@see OwedWorkLedger::PROVIDER_FETCH}, where the code under test
 * reads them. A connection is the fetch's source, the media title its subject, the failures its
 * attempts, the next try its due time, and a fetch that asks for the cast has the detail `credits`.
 */
final class OwedProviderFetchesView
{
    public static function create(SqliteConnection $db): void
    {
        $reason = "'" . OwedWorkLedger::PROVIDER_FETCH . "'";
        $match = "reason = {$reason} AND source = CAST(OLD.connection_id AS TEXT) AND subject_id = OLD.media_title_id";
        $statements = [
            "CREATE TEMP VIEW owed_provider_fetches AS
             SELECT CAST(source AS INTEGER) AS connection_id, subject_id AS media_title_id, written_at AS owed_at,
                    attempts AS failures, due_at AS next_try_at, CASE WHEN detail = 'credits' THEN 1 ELSE 0 END AS credits
               FROM main.scan_owed_work_items WHERE reason = {$reason}",
            "CREATE TEMP TRIGGER owed_provider_fetches_insert INSTEAD OF INSERT ON owed_provider_fetches BEGIN
                 INSERT OR IGNORE INTO main.scan_owed_work_items (reason, source, subject_id, subject_path, detail, attempts, due_at, written_at, written_seq)
                 VALUES ({$reason}, CAST(NEW.connection_id AS TEXT), NEW.media_title_id, '', CASE WHEN NEW.credits = 1 THEN 'credits' END,
                         COALESCE(NEW.failures, 0), NEW.next_try_at, NEW.owed_at, 0);
             END",
            "CREATE TEMP TRIGGER owed_provider_fetches_update INSTEAD OF UPDATE ON owed_provider_fetches BEGIN
                 UPDATE main.scan_owed_work_items SET attempts = NEW.failures, due_at = NEW.next_try_at, written_at = NEW.owed_at,
                        detail = CASE WHEN NEW.credits = 1 THEN 'credits' END
                  WHERE {$match};
             END",
            "CREATE TEMP TRIGGER owed_provider_fetches_delete INSTEAD OF DELETE ON owed_provider_fetches BEGIN
                 DELETE FROM main.scan_owed_work_items WHERE {$match};
             END",
        ];
        foreach ($statements as $sql) {
            Assert::assertTrue($db->exec($sql), $db->lastErrorMsg());
        }
    }
}
