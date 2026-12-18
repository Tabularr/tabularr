<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Config\Model\MediaKind;
use App\Core\Database\Migration\LeavesRefreshOwed;
use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Migration\OwedRefresh;
use App\Core\Database\Migration\OwedRefreshCost;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;

/**
 * v153 to v154: `media_items` takes the `extra` kind and the `extra_key` column, so a film's
 * trailer or featurette gets an item of its own.
 *
 * SQLite cannot widen a CHECK in place, so the table is rebuilt with every id, every row and
 * the AUTOINCREMENT high-water mark kept. No row changes kind here. Re-read Names moves the
 * extras already indexed and renumbers a film's parts by its folder, the two refreshes this
 * step leaves owed to movie libraries. See docs/MEDIA_IDENTITY.md "Film extras".
 */
final class V154FilmExtraItems implements MigrationStep, LeavesRefreshOwed
{
    private const string ITEMS_DDL = "CREATE TABLE media_items_v154 (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_title_id INTEGER NOT NULL,
                part_number INTEGER NOT NULL DEFAULT 1 CHECK (part_number > 0),
                kind TEXT NOT NULL DEFAULT 'title' CHECK (kind IN ('title', 'entry', 'dedicated', 'extra')),
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                processing_enabled INTEGER NOT NULL DEFAULT 1,
                extra_key TEXT CHECK ((kind = 'extra') = (extra_key IS NOT NULL)),
                FOREIGN KEY(media_title_id) REFERENCES media_titles(id),
                UNIQUE (id, media_title_id)
            )";

    /** The columns v153 holds, copied across unchanged. */
    private const string COPIED_COLUMNS = 'id, media_title_id, part_number, kind, created_at, updated_at, processing_enabled';

    private const string LOOKUP_INDEX = 'CREATE INDEX IF NOT EXISTS idx_media_items_lookup ON media_items(media_title_id, part_number)';

    /** The key's index as this step made it, unique until {@see V356TitleExtras} moved the uniqueness to the extra. */
    private const string EXTRA_KEY_INDEX = "CREATE UNIQUE INDEX IF NOT EXISTS idx_media_items_extra_key
        ON media_items(media_title_id, extra_key) WHERE kind = 'extra'";

    /** The trigger that drops with the table, by the name CurrentSchema gives it. */
    private const string DELETE_TRIGGER = 'media_items_generation_deleted';

    public function targetVersion(): int
    {
        return 154;
    }

    public function describe(): string
    {
        return 'Giving a film\'s extras an item of their own';
    }

    /** @return list<OwedRefresh> */
    public function owedRefreshes(): array
    {
        return [
            new OwedRefresh(
                key       : 'film_extra_items',
                preset    : OwedRefresh::REREAD_NAMES,
                mediaKinds: [MediaKind::Movie],
                title     : 'Film extras',
                benefit   : 'Gives each trailer, featurette, and deleted scene beside a film its own history, so it no longer counts as a version of the film.',
                cost      : OwedRefreshCost::Light,
            ),
            new OwedRefresh(
                key       : 'film_part_numbers',
                preset    : OwedRefresh::REREAD_NAMES,
                mediaKinds: [MediaKind::Movie],
                title     : 'Film parts',
                benefit   : 'Numbers a film\'s parts the way Plex stacks them, so a film whose own title says Part 2 is one whole film again.',
                cost      : OwedRefreshCost::Light,
            ),
        ];
    }

    /**
     * Foreign keys are off for the rebuild, because dropping `media_items` with them on deletes
     * or refuses every file and entry link that references an item.
     *
     * @return Result<null>
     */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if ($ddl->columnExists('media_items', 'extra_key')) {
            return Result::success('media_items already holds extras.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $foreignKeys = $db->querySingle('PRAGMA foreign_keys') === 1;
        if ($foreignKeys && $db->exec('PRAGMA foreign_keys = OFF') === false) {
            return Result::databaseFailure('Could not turn foreign keys off: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        try {
            return $this->applyInTransaction($db, $logger);
        } finally {
            if ($foreignKeys) {
                $db->exec('PRAGMA foreign_keys = ON');
            }
        }
    }

    /** @return Result<null> */
    private function applyInTransaction(SqliteConnection $db, LoggerInterface $logger): Result
    {
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        $rebuilt = $this->rebuild($db);
        if ($rebuilt->isFailure()) {
            $db->exec('ROLLBACK');
            return $rebuilt;
        }

        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory(LogCategory::forClass(self::class));
        }

        $logger->info(sprintf(
            'Rebuilt media_items with room for film extras, keeping %s items.',
            CountFormatter::format($rebuilt->getValue()),
        ), LogCategory::forClass(self::class));

        return Result::success('media_items holds extras.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Copies every row into the new shape and puts the indexes and the trigger back.
     *
     * @return Result<int> the number of items kept
     */
    private function rebuild(SqliteConnection $db): Result
    {
        $before = $db->querySingle('SELECT COUNT(*) FROM media_items');
        $highWater = $db->querySingle("SELECT seq FROM sqlite_sequence WHERE name = 'media_items'");

        $statements = [
            'DROP TABLE IF EXISTS media_items_v154',
            self::ITEMS_DDL,
            'INSERT INTO media_items_v154 (' . self::COPIED_COLUMNS . ') SELECT ' . self::COPIED_COLUMNS . ' FROM media_items',
            'DROP TABLE media_items',
            'ALTER TABLE media_items_v154 RENAME TO media_items',
            self::LOOKUP_INDEX,
            self::EXTRA_KEY_INDEX,
            ...$this->deleteTrigger(),
        ];
        foreach ($statements as $sql) {
            /* sql-identifier: literal DDL from this class and CurrentSchema's own constants */
            if ($db->exec($sql) === false) {
                return Result::databaseFailure('Could not rebuild media_items: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
            }
        }

        if (is_int($highWater)) {
            $statement = $db->prepare("UPDATE sqlite_sequence SET seq = MAX(seq, :seq) WHERE name = 'media_items'");
            if ($statement === false) {
                return Result::databaseFailure('Could not prepare the media_items sequence update: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
            }
            $statement->bindValue(':seq', $highWater, SQLITE3_INTEGER);
            $executed = $statement->execute();
            $statement->close();
            if ($executed === false) {
                return Result::databaseFailure('Could not keep the media_items sequence: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
            }
        }

        $after = $db->querySingle('SELECT COUNT(*) FROM media_items');
        if (!is_int($before) || $after !== $before) {
            return Result::databaseFailure(sprintf(
                'The media_items rebuild kept %s rows of %s.',
                is_int($after) ? CountFormatter::format($after) : 'no',
                is_int($before) ? CountFormatter::format($before) : 'an unknown number',
            ))->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithInt($after);
    }

    /**
     * The delete trigger CurrentSchema declares on `media_items`, which a dropped table loses.
     *
     * @return list<string>
     */
    private function deleteTrigger(): array
    {
        return array_values(array_filter(
            CurrentSchema::libraryFileGenerationStatements(),
            static fn(string $sql): bool => str_contains($sql, self::DELETE_TRIGGER),
        ));
    }
}
