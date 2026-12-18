<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\FileLineageSplit;
use App\Core\Database\Migration\LineageStatements;
use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;

/**
 * v355 to v356: each extra of a film, a trailer or a featurette, is a row of `media_title_extras`,
 * which holds the extra's key and is unique on it within its title, and two copies of one extra are
 * two lines of versions that name that row in `media_items.media_title_extra_id`, as
 * docs/MEDIA_IDENTITY.md "Film extras" says.
 *
 * The unique index `idx_media_items_extra_key` let one item alone hold an extra, so it is made again
 * with the same name, columns, and condition, without its uniqueness, because two copies of one extra
 * are two lines with the one key. Each extra item becomes the extra's row, and {@see FileLineageSplit} then splits
 * every extra item that held two physical files, as {@see V355FileLineages} split every other item,
 * the line of the newest live video keeping the item's ID, a side file staying on its video's line,
 * and a check going with every line whose video had its bytes. One transaction covers the data, so a
 * failure changes nothing, and a second run finds nothing to split.
 */
final class V356TitleExtras implements MigrationStep
{
    public function targetVersion(): int
    {
        return 356;
    }

    public function describe(): string
    {
        return 'Giving each copy of a film\'s extra its own line of versions';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        foreach (CurrentSchema::MEDIA_TITLE_EXTRAS_DDL as $statement) {
            if ($db->exec($statement) === false) {
                return Result::databaseFailure('Could not make the table of the films\' extras: ' . $db->lastErrorMsg())->withCategory($category);
            }
        }
        if (!$ddl->columnExists('media_items', 'media_title_extra_id')
            && $db->exec('ALTER TABLE media_items ADD COLUMN media_title_extra_id INTEGER REFERENCES media_title_extras(id)') === false) {
            return Result::databaseFailure('Could not let a line name its extra: ' . $db->lastErrorMsg())->withCategory($category);
        }
        if ($db->exec(CurrentSchema::MEDIA_ITEMS_TITLE_EXTRA_INDEX) === false) {
            return Result::databaseFailure('Could not index the lines of each extra: ' . $db->lastErrorMsg())->withCategory($category);
        }
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin giving each extra its lines: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $done = $this->moveExtras($db, $logger);
        if ($done->isFailure()) {
            $db->exec('ROLLBACK');

            return $done;
        }
        if ($db->exec('COMMIT') === false) {
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not keep the lines of the extras: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $logger->info('Each copy of a film\'s extra has its own line of versions: ' . (Json::encodeDisplayValue($done->getValue()) ?? ''), $category);

        return Result::success('Each copy of a film\'s extra has its own line of versions.', LogLevel::Debug)->withCategory($category);
    }

    /**
     * The step's data, inside the caller's transaction.
     *
     * @return Result<array<string, int>>
     */
    private function moveExtras(SqliteConnection $db, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        $now = DbClock::now();
        // The key's index loses only its uniqueness: the same name, columns, and condition.
        $statements = [
            'DROP INDEX IF EXISTS idx_media_items_extra_key',
            CurrentSchema::CURRENT_MEDIA_ITEMS_EXTRA_KEY_INDEX,
            "INSERT OR IGNORE INTO media_title_extras (media_title_id, extra_key, created_at, updated_at)
             SELECT media_title_id, extra_key, MIN(created_at), MAX(updated_at) FROM media_items
              WHERE kind = 'extra' GROUP BY media_title_id, extra_key ORDER BY MIN(id)",
            // The trigger would move a check with every subtitle row it names, also onto a line whose
            // video never had the check's bytes, so the split places the checks itself.
            'DROP TRIGGER IF EXISTS media_new_subtitles_follow_file',
        ];
        foreach ($statements as $sql) {
            /* sql-identifier: literal DDL of this step and CurrentSchema's own constants */
            if ($db->exec($sql) === false) {
                return Result::databaseFailure('Could not make the extras\' own rows: ' . $db->lastErrorMsg())->withCategory($category);
            }
        }
        $runner = new SqliteStatementRunner($db, $logger);
        $split = (new FileLineageSplit($runner, new LineageStatements($runner), sideFilesApart: false, scope: FileLineageSplit::SCOPE_EXTRAS))->run($now);
        if ($split->isFailure()) {
            return Result::databaseFailure('Could not give each copy of an extra its own line: ' . $split->getMessage())->withCategory($category);
        }
        $linked = $runner->execute(
            "UPDATE media_items SET media_title_extra_id = (SELECT e.id FROM media_title_extras e
                                                              WHERE e.media_title_id = media_items.media_title_id AND e.extra_key = media_items.extra_key)
              WHERE kind = 'extra' AND media_title_extra_id IS NULL",
            [],
            'V356TitleExtras link',
            $category,
        );
        if ($linked->isFailure()) {
            return Result::databaseFailure('Could not link each line of an extra to its extra: ' . $linked->getMessage())->withCategory($category);
        }
        if ($db->exec(CurrentSchema::newSubtitlesFollowFileTrigger()) === false) {
            return Result::databaseFailure('Could not restore the trigger of the new subtitles: ' . $db->lastErrorMsg())->withCategory($category);
        }

        return Result::successWithArray([...$split->getValue(), 'extra_lines_linked' => $linked->getValue()]);
    }
}
