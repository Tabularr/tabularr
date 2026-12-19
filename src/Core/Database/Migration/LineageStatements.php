<?php

declare(strict_types=1);

namespace App\Core\Database\Migration;

use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;

/**
 * The writes {@see FileLineageSplit} makes, each a statement the runner prepares once for the run.
 */
final class LineageStatements
{
    public function __construct(private readonly SqliteStatementRunner $runner) {}

    /**
     * A new item with the title, part, and kind of `$itemId`, for another physical file of it.
     *
     * @return Result<int>
     */
    public function copyItem(int $itemId, string $createdAt, string $now): Result
    {
        $done = $this->runner->executeReturning(
            'INSERT INTO media_items (media_title_id, part_number, kind, created_at, updated_at, extra_key)
             SELECT media_title_id, part_number, kind, :created, :now, extra_key FROM media_items WHERE id = :item RETURNING id',
            [':item' => [$itemId, SQLITE3_INTEGER], ':created' => [$createdAt, SQLITE3_TEXT], ':now' => [$now, SQLITE3_TEXT]],
            'LineageStatements copyItem',
            LogCategory::forClass(self::class),
        );
        if ($done->isFailure()) {
            return $done;
        }
        $rows = $done->getValue();
        if (count($rows) !== 1) {
            return Result::databaseFailure('Item ' . $itemId . ' was not there to copy for another file.')->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithInt(RowCast::int($rows[0]['id'] ?? null));
    }

    /**
     * A new line of the kind `companion` with the title, part, and extra of `$itemId`, for a side file
     * that was on it.
     *
     * @return Result<int>
     */
    public function copyItemForSideFile(int $itemId, string $createdAt, string $now): Result
    {
        $done = $this->runner->executeReturning(
            "INSERT INTO media_items (media_title_id, part_number, kind, created_at, updated_at, extra_key, media_title_extra_id)
             SELECT media_title_id, part_number, 'companion', :created, :now, extra_key, media_title_extra_id FROM media_items WHERE id = :item RETURNING id",
            [':item' => [$itemId, SQLITE3_INTEGER], ':created' => [$createdAt, SQLITE3_TEXT], ':now' => [$now, SQLITE3_TEXT]],
            'LineageStatements copyItemForSideFile',
            LogCategory::forClass(self::class),
        );
        if ($done->isFailure()) {
            return $done;
        }
        $rows = $done->getValue();
        if (count($rows) !== 1) {
            return Result::databaseFailure('Item ' . $itemId . ' was not there to copy for a side file.')->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithInt(RowCast::int($rows[0]['id'] ?? null));
    }

    /**
     * Names the line of a video in the line of a side file.
     *
     * @return Result<int> The lines changed.
     */
    public function pointAtVideo(int $sideFileItemId, int $videoItemId): Result
    {
        return $this->run(new SqlFragment(
            'UPDATE media_items SET video_item_id = :video WHERE id = :item',
            [':video' => [$videoItemId, SQLITE3_INTEGER], ':item' => [$sideFileItemId, SQLITE3_INTEGER]],
        ));
    }

    /**
     * Copies the episode and track links of one item to another, with their positions.
     *
     * @return Result<int> The links copied.
     */
    public function copyLinks(int $fromItemId, int $toItemId): Result
    {
        return $this->run(new SqlFragment(
            'INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at)
             SELECT media_entry_id, :to, media_title_id, position, created_at FROM media_entry_items WHERE media_item_id = :from',
            [':from' => [$fromItemId, SQLITE3_INTEGER], ':to' => [$toItemId, SQLITE3_INTEGER]],
        ));
    }

    /** @return Result<int> */
    public function moveRow(int $fileId, int $itemId): Result
    {
        return $this->run(new SqlFragment(
            'UPDATE media_files SET media_item_id = :item WHERE id = :id',
            [':item' => [$itemId, SQLITE3_INTEGER], ':id' => [$fileId, SQLITE3_INTEGER]],
        ));
    }

    /**
     * Keeps the links of the item a file came from as the link history of the item it continues on,
     * from `$started` to `$ended`, leaving out an episode the item links now at the same position.
     *
     * @return Result<int> The history rows written.
     */
    public function keepLinksInHistory(int $fromItemId, int $toItemId, string $started, string $ended): Result
    {
        return $this->run(new SqlFragment(
            'INSERT INTO media_entry_item_spans (media_entry_id, media_item_id, position, started_at, ended_at)
             SELECT l.media_entry_id, :to, l.position, :started, :ended FROM media_entry_items l
              WHERE l.media_item_id = :from
                AND NOT EXISTS (SELECT 1 FROM media_entry_items n WHERE n.media_item_id = :to AND n.media_entry_id = l.media_entry_id AND n.position = l.position)
                AND NOT EXISTS (SELECT 1 FROM media_entry_item_spans h WHERE h.media_item_id = :to AND h.media_entry_id = l.media_entry_id
                                   AND h.started_at = :started AND h.ended_at = :ended)',
            [':from' => [$fromItemId, SQLITE3_INTEGER], ':to' => [$toItemId, SQLITE3_INTEGER],
                ':started' => [$started, SQLITE3_TEXT], ':ended' => [$ended, SQLITE3_TEXT]],
        ));
    }

    /**
     * Moves a check onto another item. Where that item holds the same check already, the check
     * stays where it is and the one there takes its kind when a person made it, as
     * {@see self::takePersonsKind()} says.
     *
     * @return Result<int> 1 when it moved.
     */
    public function moveCheck(int $checkId, int $itemId): Result
    {
        $moved = $this->run(new SqlFragment(
            'UPDATE OR IGNORE media_subtitle_checks SET media_item_id = :item WHERE id = :id',
            [':item' => [$itemId, SQLITE3_INTEGER], ':id' => [$checkId, SQLITE3_INTEGER]],
        ));
        if ($moved->isFailure() || $moved->getValue() > 0) {
            return $moved;
        }
        $taken = $this->takePersonsKind($checkId, $itemId);

        return $taken->isFailure() ? $taken : Result::successWithInt(0);
    }

    /**
     * Copies a check onto another item. Where that item holds the same check already, the one
     * there takes its kind when a person made it, as {@see self::takePersonsKind()} says.
     *
     * @return Result<int> 1 when it was copied.
     */
    public function copyCheck(int $checkId, int $itemId): Result
    {
        $copied = $this->run(new SqlFragment(
            'INSERT OR IGNORE INTO media_subtitle_checks (media_item_id, subtitle_kind, subtitle_hash, video_edge_hash, video_size, check_kind, checked_at)
             SELECT :item, subtitle_kind, subtitle_hash, video_edge_hash, video_size, check_kind, checked_at FROM media_subtitle_checks WHERE id = :id',
            [':item' => [$itemId, SQLITE3_INTEGER], ':id' => [$checkId, SQLITE3_INTEGER]],
        ));
        if ($copied->isFailure() || $copied->getValue() > 0) {
            return $copied;
        }
        $taken = $this->takePersonsKind($checkId, $itemId);

        return $taken->isFailure() ? $taken : Result::successWithInt(0);
    }

    /**
     * Gives the same check on `$itemId` the kind and time of check `$checkId` when a person made
     * that one and Tabularr made the one on the item, as a rename that carried a person's check to
     * the file's new item did. Both say the same subtitle fits the same video, and only the kind
     * says who said so.
     *
     * @return Result<int> 1 when the check on the item took the kind.
     */
    private function takePersonsKind(int $checkId, int $itemId): Result
    {
        // The kinds Tabularr writes, `carried` and `embedded`, as SubtitleCheckKind names them when the step ships.
        $tabularrs = "carried', 'embedded";

        return $this->run(new SqlFragment(
            "UPDATE media_subtitle_checks AS held
                SET check_kind = source.check_kind, checked_at = source.checked_at
               FROM (SELECT subtitle_kind, subtitle_hash, video_edge_hash, video_size, check_kind, checked_at FROM media_subtitle_checks WHERE id = :id) AS source
              WHERE held.media_item_id = :item AND held.subtitle_kind = source.subtitle_kind AND held.subtitle_hash = source.subtitle_hash
                AND held.video_edge_hash = source.video_edge_hash AND held.video_size = source.video_size
                AND held.check_kind IN ('" . $tabularrs . "') AND source.check_kind NOT IN ('" . $tabularrs . "')",
            [':item' => [$itemId, SQLITE3_INTEGER], ':id' => [$checkId, SQLITE3_INTEGER]],
        ));
    }

    /** @return Result<int> The rows changed. */
    private function run(SqlFragment $query): Result
    {
        return $this->runner->execute($query->sql, $query->bindings, 'LineageStatements write', LogCategory::forClass(self::class));
    }
}
