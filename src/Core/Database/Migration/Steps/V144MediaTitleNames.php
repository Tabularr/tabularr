<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Config\Model\MediaKind;
use App\Core\Database\Migration\LeavesRefreshOwed;
use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Migration\OwedRefresh;
use App\Core\Database\Migration\OwedRefreshCost;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatement;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Core\Utils\TitleNormalizer;

/**
 * v143 to v144: a title's other names move to `media_title_names`, which the general search
 * indexes, and a media manager title gains Sonarr 5's episode order and metadata language.
 *
 * Each `alternate_titles_json` list and each `original_title` becomes rows of the names table,
 * and the JSON column is dropped. `original_title` keeps its column too. The new columns and
 * Sonarr's translations arrive empty, and a forced Servarr refresh fills them. Stored Sonarr
 * rows also lack alternate titles, because they predate the read that keeps them on a first
 * match. See docs/MEDIA_MANAGERS.md "API versions".
 */
final class V144MediaTitleNames implements MigrationStep, LeavesRefreshOwed
{
    private const string CATEGORY = self::class;

    /** The rows one read of the names move holds, which bounds its memory on a large library. */
    private const int PAGE_ROWS = 2000;

    /** Each column `mediamanager_titles` gains. */
    private const array COLUMNS = ['episode_order', 'episode_order_name', 'metadata_language'];

    /** The names table, its indexes, its search index and the triggers that keep that in step. */
    private const array DDL = [
        "CREATE TABLE IF NOT EXISTS media_title_names (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            media_title_id INTEGER NOT NULL,
            connection_id INTEGER NOT NULL,
            kind TEXT NOT NULL CHECK (kind IN ('original', 'alternate', 'translation')),
            language TEXT,
            name TEXT NOT NULL,
            name_normalized TEXT NOT NULL,
            FOREIGN KEY(media_title_id) REFERENCES media_titles(id),
            FOREIGN KEY(connection_id) REFERENCES connections(id)
        )",
        'CREATE INDEX IF NOT EXISTS idx_media_title_names_title ON media_title_names(media_title_id, connection_id)',
        'CREATE INDEX IF NOT EXISTS idx_media_title_names_connection ON media_title_names(connection_id)',
        "CREATE VIRTUAL TABLE IF NOT EXISTS fts5_search_title_names USING fts5(
            name_normalized,
            content='media_title_names',
            content_rowid='id',
            tokenize='unicode61 remove_diacritics 2',
            prefix='2 3'
        )",
        'CREATE TRIGGER IF NOT EXISTS fts5_search_title_names_ai
            AFTER INSERT ON media_title_names BEGIN
                INSERT INTO fts5_search_title_names(rowid, name_normalized)
                VALUES (new.id, new.name_normalized);
            END',
        "CREATE TRIGGER IF NOT EXISTS fts5_search_title_names_ad
            AFTER DELETE ON media_title_names BEGIN
                INSERT INTO fts5_search_title_names(fts5_search_title_names, rowid, name_normalized)
                VALUES ('delete', old.id, old.name_normalized);
            END",
        "CREATE TRIGGER IF NOT EXISTS fts5_search_title_names_au
            AFTER UPDATE OF name_normalized ON media_title_names BEGIN
                INSERT INTO fts5_search_title_names(fts5_search_title_names, rowid, name_normalized)
                VALUES ('delete', old.id, old.name_normalized);
                INSERT INTO fts5_search_title_names(rowid, name_normalized)
                VALUES (new.id, new.name_normalized);
            END",
    ];

    public function targetVersion(): int
    {
        return 144;
    }

    public function describe(): string
    {
        return 'Moving alternate and original titles into a searchable names table';
    }

    /** @return list<OwedRefresh> */
    public function owedRefreshes(): array
    {
        return [
            new OwedRefresh(
                key       : 'sonarr_series_names',
                preset    : 'force-populate-servarr',
                mediaKinds: [MediaKind::Series],
                title     : 'Series names and episode orders',
                benefit   : 'Finds a series by its alternate and translated titles, and shows the episode order and metadata language Sonarr uses.',
                cost      : OwedRefreshCost::Heavy,
            ),
        ];
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if (!$ddl->columnExists('mediamanager_titles', 'title')) {
            return Result::success('mediamanager_titles absent.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $moved = $this->applyInTransaction($db, $ddl);
        if ($moved->isFailure()) {
            $db->exec('ROLLBACK');
            return $moved;
        }

        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        return Result::success(
            sprintf('Moved %s into media_title_names.', CountFormatter::withNoun($moved->getValue(), 'title name', 'title names')),
            LogLevel::Info,
        )->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * The original and alternate names one stored row gives, in that order, with blanks,
     * case-insensitive repeats and the row's own title removed.
     *
     * @return list<array{kind: string, name: string}>
     */
    public static function namesOfRow(string $title, string $originalTitle, string $alternateTitlesJson): array
    {
        $candidates = [['kind' => 'original', 'name' => $originalTitle]];
        $jsonError = null;
        $decoded = trim($alternateTitlesJson) === '' ? null : Json::decodeValue($alternateTitlesJson, $jsonError);
        foreach (is_array($decoded) ? $decoded : [] as $alternate) {
            if (is_scalar($alternate)) {
                $candidates[] = ['kind' => 'alternate', 'name' => (string) $alternate];
            }
        }

        $seen = [];
        $main = trim($title);
        if ($main !== '') {
            $seen[mb_strtolower($main)] = true;
        }
        $names = [];
        foreach ($candidates as $candidate) {
            $name = trim($candidate['name']);
            $key = mb_strtolower($name);
            if ($name === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $names[] = ['kind' => $candidate['kind'], 'name' => $name];
        }

        return $names;
    }

    /** @return Result<int> The names moved. */
    private function applyInTransaction(SqliteConnection $db, SchemaDdlOperations $ddl): Result
    {
        foreach (self::COLUMNS as $column) {
            $ddl->addColumnIfMissing('mediamanager_titles', $column, 'TEXT');
            if (!$ddl->columnExists('mediamanager_titles', $column)) {
                return Result::databaseFailure(sprintf('Could not add mediamanager_titles.%s: %s', $column, $db->lastErrorMsg()))->withCategory(LogCategory::forClass(self::CATEGORY));
            }
        }

        foreach (self::DDL as $sql) {
            if ($db->exec($sql) === false) {
                return Result::databaseFailure('Could not create the title names table: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
            }
        }

        // A rerun after the commit finds the column gone and the names already moved.
        if (!$ddl->columnExists('mediamanager_titles', 'alternate_titles_json')) {
            return Result::successWithInt(0, 'The names were moved before.', LogLevel::Debug);
        }

        $moved = $this->moveNames($db);
        if ($moved->isFailure()) {
            return $moved;
        }

        if ($db->exec('ALTER TABLE mediamanager_titles DROP COLUMN alternate_titles_json') === false) {
            return Result::databaseFailure('Could not drop mediamanager_titles.alternate_titles_json: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        return $moved;
    }

    /**
     * Reads every row holding an original or alternate title in pages of
     * {@see self::PAGE_ROWS}, keyed on its id, and writes its names.
     *
     * @return Result<int> The names written.
     */
    private function moveNames(SqliteConnection $db): Result
    {
        $read = $db->prepare(
            "SELECT id, media_title_id, connection_id, title, original_title, alternate_titles_json
               FROM mediamanager_titles
              WHERE id > :after
                AND (COALESCE(original_title, '') <> ''
                     OR COALESCE(alternate_titles_json, '[]') NOT IN ('', '[]'))
              ORDER BY id
              LIMIT " . self::PAGE_ROWS,
        );
        if ($read === false) {
            return Result::databaseFailure('Could not prepare the title names read: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $insert = $db->prepare(
            'INSERT INTO media_title_names (media_title_id, connection_id, kind, name, name_normalized)
             VALUES (:media_title_id, :connection_id, :kind, :name, :name_normalized)',
        );
        if ($insert === false) {
            $read->close();
            return Result::databaseFailure('Could not prepare the title names write: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $written = 0;
        $after = 0;
        do {
            $page = $this->page($read, $after);
            if ($page === null) {
                $error = $db->lastErrorMsg();
                $read->close();
                $insert->close();
                return Result::databaseFailure('Could not read the stored title names: ' . $error)->withCategory(LogCategory::forClass(self::CATEGORY));
            }
            foreach ($page as $row) {
                $after = RowCast::int($row['id'] ?? null);
                $names = self::namesOfRow(
                    RowCast::string($row['title'] ?? null),
                    RowCast::string($row['original_title'] ?? null),
                    RowCast::string($row['alternate_titles_json'] ?? null),
                );
                foreach ($names as $name) {
                    if (!$this->insertName($insert, RowCast::int($row['media_title_id'] ?? null), RowCast::int($row['connection_id'] ?? null), $name)) {
                        $error = $db->lastErrorMsg();
                        $read->close();
                        $insert->close();
                        return Result::databaseFailure('Could not write a title name: ' . $error)->withCategory(LogCategory::forClass(self::CATEGORY));
                    }
                    $written++;
                }
            }
        } while (count($page) === self::PAGE_ROWS);
        $read->close();
        $insert->close();

        return Result::successWithInt($written, 'Title names moved.', LogLevel::Debug);
    }

    /**
     * One page of the names read, after the row id `$after`, or null when the read failed.
     *
     * @return list<array<string, mixed>>|null
     */
    private function page(SqliteStatement $read, int $after): ?array
    {
        $read->reset();
        $read->bindValue(':after', $after, SQLITE3_INTEGER);
        $result = $read->execute();
        if ($result === false) {
            return null;
        }
        $fetched = $result->fetchAll(SQLITE3_ASSOC);
        $result->finalize();

        $rows = [];
        foreach ($fetched === false ? [] : $fetched as $row) {
            if (is_array($row)) {
                /** @var array<string, mixed> $row */
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /** @param array{kind: string, name: string} $name */
    private function insertName(SqliteStatement $insert, int $mediaTitleId, int $connectionId, array $name): bool
    {
        $insert->reset();
        $insert->bindValue(':media_title_id', $mediaTitleId, SQLITE3_INTEGER);
        $insert->bindValue(':connection_id', $connectionId, SQLITE3_INTEGER);
        $insert->bindValue(':kind', $name['kind'], SQLITE3_TEXT);
        $insert->bindValue(':name', $name['name'], SQLITE3_TEXT);
        $insert->bindValue(':name_normalized', TitleNormalizer::normalize($name['name']), SQLITE3_TEXT);
        $result = $insert->execute();
        if ($result === false) {
            return false;
        }
        $result->finalize();

        return true;
    }
}
