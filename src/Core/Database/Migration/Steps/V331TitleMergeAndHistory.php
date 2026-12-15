<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;

/**
 * v330 to v331: Tabularr merges a title whose folder moved by itself, a person can split a merge
 * apart, and every change to a title is written to its Title History. See docs/MEDIA_IDENTITY.md
 * "A title whose folder moved merges by itself" and "Title History".
 *
 * The step adds `media_titles.merged_into_id`, creates `media_title_events` with its indexes and
 * its triggers, and creates `media_title_split_choices`, into which it copies each pair of
 * `media_title_move_pairs` a person kept apart with Keep Both, because Tabularr never merges them.
 * It then drops `media_title_move_pairs` and its count of writes, because Metadata Matches no
 * longer offers pairs. A pair that waited for a decision is not merged here, because the step
 * cannot check that a folder opens: the first library scan after the update looks at every title
 * that emptied in the last 7 days, which takes in such a pair, and an older one stays two titles,
 * as the new rule leaves it. A queued Keep as One Title run is canceled, because the task is gone.
 *
 * One transaction covers it, so a failure changes nothing, and a second run finds every table and
 * column and copies nothing again.
 */
final class V331TitleMergeAndHistory implements MigrationStep
{
    /** The task key Keep as One Title ran under, copied from the task registry when the step shipped. */
    private const string KEEP_AS_ONE_TITLE_KEY = '7c4ee5d0';

    public function targetVersion(): int
    {
        return 331;
    }

    public function describe(): string
    {
        return 'Keeping a history of each title and merging titles whose folders moved';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin the Title History transaction: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $done = $this->applyInTransaction($db, $ddl);
        if ($done->isFailure()) {
            $db->exec('ROLLBACK');

            return $done;
        }
        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit the Title History: ' . $error)->withCategory($category);
        }
        [$keptApart, $dropped] = $done->getValue();
        if ($keptApart + $dropped > 0) {
            $logger->info(sprintf(
                'Metadata Matches no longer offers moved titles: %s a person kept apart stay apart, and %s waiting for a decision are left to the next library scan, which merges a title that emptied in the last 7 days when its files moved.',
                CountFormatter::withNoun($keptApart, 'pair', 'pairs'),
                CountFormatter::withNoun($dropped, 'pair', 'pairs'),
            ), $category);
        }

        return Result::success('Titles keep a history and merge when their folders move.', LogLevel::Debug)->withCategory($category);
    }

    /** @return Result<array{0: int, 1: int}> The pairs kept apart, and the other pairs dropped. */
    private function applyInTransaction(SqliteConnection $db, SchemaDdlOperations $ddl): Result
    {
        $category = LogCategory::forClass(self::class);
        if (!$ddl->addColumnIfMissing('media_titles', 'merged_into_id', CurrentSchema::TITLE_MERGED_INTO)) {
            return Result::databaseFailure('Could not add merged_into_id to the titles: ' . $db->lastErrorMsg())->withCategory($category);
        }
        foreach (CurrentSchema::titleHistoryStatements() as $sql) {
            /* sql-identifier: titleHistoryStatements() returns only literal DDL */
            if ($db->exec($sql) === false) {
                return Result::databaseFailure('Could not create the Title History: ' . $db->lastErrorMsg())->withCategory($category);
            }
        }

        $keptApart = 0;
        $dropped = 0;
        if ($ddl->columnExists('media_title_move_pairs', 'kept_apart_at')) {
            $keptApart = (int) $db->querySingle('SELECT COUNT(*) FROM media_title_move_pairs WHERE kept_apart_at IS NOT NULL');
            $dropped = (int) $db->querySingle('SELECT COUNT(*) FROM media_title_move_pairs WHERE kept_apart_at IS NULL');
            foreach ([
                'INSERT OR IGNORE INTO media_title_split_choices (media_title_id, other_media_title_id, kept_apart_at)
                 SELECT media_title_id, new_media_title_id, kept_apart_at FROM media_title_move_pairs WHERE kept_apart_at IS NOT NULL',
                'DROP TABLE media_title_move_pairs',
            ] as $sql) {
                /* sql-identifier: this step's own literal statements */
                if ($db->exec($sql) === false) {
                    return Result::databaseFailure('Could not keep the titles a person kept apart: ' . $db->lastErrorMsg())->withCategory($category);
                }
            }
        }
        if ($ddl->columnExists('app_table_changes', 'name') && $db->exec("DELETE FROM app_table_changes WHERE name = 'media_title_move_pairs'") === false) {
            return Result::databaseFailure('Could not drop the count of the moved title pairs: ' . $db->lastErrorMsg())->withCategory($category);
        }
        if ($ddl->columnExists('jobs', 'task_key')) {
            $statement = $db->prepare("UPDATE jobs SET status = 'canceled' WHERE task_key = :key AND status = 'queued'");
            if ($statement === false) {
                return Result::databaseFailure('Could not cancel Keep as One Title: ' . $db->lastErrorMsg())->withCategory($category);
            }
            $statement->bindValue(':key', self::KEEP_AS_ONE_TITLE_KEY, SQLITE3_TEXT);
            if ($statement->execute() === false) {
                return Result::databaseFailure('Could not cancel Keep as One Title: ' . $db->lastErrorMsg())->withCategory($category);
            }
        }

        return Result::successWithArray([$keptApart, $dropped]);
    }
}
