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
 * v286 to v287: each moved title pair stores whether it waits for a decision in `open`, with an
 * index of the open pairs, so the count of moved titles that the top bar shows on every page reads
 * the open pairs alone, where it read the files of the titles of every pair ever recorded, which
 * took about 150 ms on a large library and seconds once those pages had left memory.
 *
 * The step adds the column with 0 for every pair, sets it to 1 for each pair that is open now,
 * which reads the files of each pair's two titles once, the read the count made on every page
 * before, and adds the index. It deletes nothing and changes no other column. One transaction
 * covers it, so a failure changes nothing, and a second run finds the column and sets the same
 * pairs again.
 */
final class V287MovedTitlePairsOpen implements MigrationStep
{
    /**
     * The pairs that are open, copied from
     * {@see \App\Library\Identity\MediaTitleMovePairRepository} when the step shipped, so a later
     * change there is made by a step of its own and never changes this one.
     */
    private const string OPEN_PAIRS = "SELECT p.id FROM media_title_move_pairs p
          JOIN media_titles o ON o.id = p.media_title_id
          JOIN media_titles n ON n.id = p.new_media_title_id
         WHERE p.kept_apart_at IS NULL
           AND NOT EXISTS (SELECT 1 FROM media_items mi JOIN media_files mf ON mf.media_item_id = mi.id
                            WHERE mi.media_title_id = o.id AND mf.deleted_at IS NULL)
           AND ((SELECT mf.deleted_reason FROM media_items mi JOIN media_files mf ON mf.media_item_id = mi.id
                  WHERE mi.media_title_id = o.id AND mf.deleted_at IS NOT NULL AND mf.deleted_reason IS NOT 'renamed'
                  ORDER BY mf.deleted_at DESC, mf.id DESC LIMIT 1) IN ('missing', 'moved')
                OR ((SELECT mf.deleted_reason FROM media_items mi JOIN media_files mf ON mf.media_item_id = mi.id
                      WHERE mi.media_title_id = o.id AND mf.deleted_at IS NOT NULL AND mf.deleted_reason IS NOT 'renamed'
                      ORDER BY mf.deleted_at DESC, mf.id DESC LIMIT 1) IN ('library_path_deleted', 'library_deleted')
                    AND (p.matched_while_away = 1 OR n.created_at >= (SELECT mf.deleted_at FROM media_items mi JOIN media_files mf ON mf.media_item_id = mi.id
                          WHERE mi.media_title_id = o.id AND mf.deleted_at IS NOT NULL AND mf.deleted_reason IS NOT 'renamed'
                          ORDER BY mf.deleted_at DESC, mf.id DESC LIMIT 1))))
           AND EXISTS (SELECT 1 FROM media_items mi JOIN media_files mf ON mf.media_item_id = mi.id
                        WHERE mi.media_title_id = n.id AND mf.deleted_at IS NULL)";

    /** The index, copied from {@see \App\Core\Database\Schema\CurrentSchema::MOVE_PAIR_OPEN_INDEX} when the step shipped. */
    private const string INDEX = 'CREATE INDEX IF NOT EXISTS idx_media_title_move_pairs_open ON media_title_move_pairs(found_at, id) WHERE open = 1';

    public function targetVersion(): int
    {
        return 287;
    }

    public function describe(): string
    {
        return 'Noting which moved titles wait for a decision';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory($category);
        }
        if (!$ddl->addColumnIfMissing('media_title_move_pairs', 'open', 'INTEGER NOT NULL DEFAULT 0')) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not add open to the moved title pairs: ' . $error)->withCategory($category);
        }
        foreach (['UPDATE media_title_move_pairs SET open = CASE WHEN id IN (' . self::OPEN_PAIRS . ') THEN 1 ELSE 0 END', self::INDEX] as $sql) {
            /* sql-identifier: this step's own literal statements */
            if ($db->exec($sql) === false) {
                $error = $db->lastErrorMsg();
                $db->exec('ROLLBACK');

                return Result::databaseFailure('Could not note the moved titles that wait for a decision: ' . $error)->withCategory($category);
            }
        }
        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory($category);
        }

        return Result::success('Moved title pairs hold whether they are open.', LogLevel::Debug)->withCategory($category);
    }
}
