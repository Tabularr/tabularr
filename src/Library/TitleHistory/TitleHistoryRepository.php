<?php

declare(strict_types=1);

namespace App\Library\TitleHistory;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\MetadataProvider\Support\ShownTitleIdentity;

/**
 * Reads a title's Title History for its dialog: the rows of `media_title_events`, newest first,
 * and the names they need, the titles, tags, tag links, episodes, and task runs they point at.
 * Each read seeks one index. See docs/MEDIA_IDENTITY.md "Title History".
 */
class TitleHistoryRepository
{
    /** The most rows the dialog shows, which a title reaches only after years of changes. */
    public const int ROWS = 500;

    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultRead());
    }

    /**
     * The rows of one title, newest first.
     *
     * @return Result<list<TitleEvent>>
     */
    public function events(int $titleId): Result
    {
        $read = $this->runner->fetchAll(
            'SELECT id, at, action, actor, job_id, part_of, other_title_id, value
               FROM media_title_events WHERE media_title_id = :title ORDER BY id DESC LIMIT :rows',
            [':title' => [$titleId, SQLITE3_INTEGER], ':rows' => [self::ROWS, SQLITE3_INTEGER]],
            'titleEvents',
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return $read;
        }
        $events = [];
        foreach ($read->getValue() as $row) {
            $action = TitleEventAction::tryFrom(RowCast::int($row['action'] ?? null));
            if ($action === null) {
                continue;
            }
            $events[] = new TitleEvent(
                RowCast::int($row['id'] ?? null),
                RowCast::int($row['at'] ?? null),
                $action,
                RowCast::int($row['actor'] ?? null),
                RowCast::nullableInt($row['job_id'] ?? null),
                RowCast::nullableInt($row['part_of'] ?? null),
                RowCast::nullableInt($row['other_title_id'] ?? null),
                RowCast::string($row['value'] ?? null),
            );
        }

        return Result::successWithArray($events);
    }

    /**
     * When the Title History began, in Unix seconds, for a database that held titles before it,
     * or null when it keeps the history of every title from the start. See V354TitleHistoryStart.
     *
     * @return Result<int|null>
     */
    public function began(): Result
    {
        $read = $this->runner->fetchOne(
            'SELECT began_at FROM media_title_history_starts WHERE id = 1',
            [],
            'titleHistoryBegan',
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return $read;
        }
        $row = $read->getValue();

        return Result::successWithNullableInt(is_array($row) ? RowCast::nullableInt($row['began_at'] ?? null) : null, '', LogLevel::Debug);
    }

    /**
     * Where the title that had each of these folders has its folder now, by the old folder, for a
     * path whose title folder was renamed. A folder that two titles had is left out, because it
     * names neither. A title merged into another counts as the title it was merged into, through
     * every later merge, because that one holds its files.
     *
     * @param list<string> $folders
     * @return Result<array<string, string>>
     */
    public function foldersNow(array $folders): Result
    {
        $json = Json::encodeValue($folders);
        if ($json === null) {
            return Result::invalidJsonFailure('The folders could not be written as JSON: ' . json_last_error_msg())->withCategory(LogCategory::forClass(self::class));
        }
        $read = $this->runner->fetchAll(
            "/* plan-audit-allow */ WITH RECURSIVE had(old_folder, title_id) AS (
                 SELECT value, media_title_id FROM media_title_events
                  WHERE action = :folder AND value IN (SELECT value FROM json_each(:folders))
                 UNION
                 SELECT h.old_folder, t.merged_into_id FROM had h JOIN media_titles t ON t.id = h.title_id
                  WHERE t.merged_into_id IS NOT NULL
             )
             SELECT h.old_folder, MIN(t.title_path) AS folder
               FROM had h JOIN media_titles t ON t.id = h.title_id
              WHERE t.merged_into_id IS NULL AND t.title_path <> ''
              GROUP BY h.old_folder HAVING COUNT(*) = 1",
            [':folder' => [TitleEventAction::Folder->value, SQLITE3_INTEGER], ':folders' => [$json, SQLITE3_TEXT]],
            'titleFoldersNow',
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return $read;
        }

        $now = [];
        foreach ($read->getValue() as $row) {
            $old = RowCast::string($row['old_folder'] ?? null);
            $folder = RowCast::string($row['folder'] ?? null);
            if ($folder !== $old) {
                $now[$old] = $folder;
            }
        }

        return Result::successWithArray($now);
    }

    /**
     * The folder rows of these titles, oldest first, by title: each row's id and the folder the
     * title had until then, so the folder a title had at any row of the history can be told.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, list<array{id: int, folder: string}>>>
     */
    public function folderRows(array $titleIds): Result
    {
        $read = $this->read('SELECT media_title_id, id, value FROM media_title_events WHERE media_title_id IN (SELECT value FROM json_each(:ids)) AND action = 1 ORDER BY id', $titleIds, 'historyFolderRows');
        if ($read->isFailure()) {
            return $read;
        }
        $rows = [];
        foreach ($read->getValue() as $row) {
            $rows[RowCast::int($row['media_title_id'] ?? null)][] = ['id' => RowCast::int($row['id'] ?? null), 'folder' => RowCast::string($row['value'] ?? null)];
        }

        return Result::successWithArray($rows);
    }

    /**
     * What the dialog says of each of these titles: its name, year, folder, kind, when Tabularr found
     * it, the title it is merged into, and whether it holds a live file.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, array{title: string, year: ?int, path: string, kind: string, found_at: string, merged_into: ?int, live: bool}>>
     */
    public function titles(array $titleIds): Result
    {
        $ids = Json::encodeValue(array_values(array_unique($titleIds)));
        if ($titleIds === [] || $ids === null) {
            return Result::successWithArray([]);
        }
        $read = $this->runner->fetchAll(
            /* sql-identifier: the year is ShownTitleIdentity's code-built SQL, and the ids are a bound JSON list */
            'SELECT t.id, t.title, ' . ShownTitleIdentity::titleYearSql('t') . ' AS release_year, t.title_path, t.kind, t.created_at, t.merged_into_id,
                    EXISTS (SELECT 1 FROM media_items mi JOIN media_files mf ON mf.media_item_id = mi.id
                             WHERE mi.media_title_id = t.id AND mf.deleted_at IS NULL) AS live
               FROM media_titles t WHERE t.id IN (SELECT value FROM json_each(:ids))',
            [':ids' => [$ids, SQLITE3_TEXT]],
            'historyTitles',
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return $read;
        }
        $titles = [];
        foreach ($read->getValue() as $row) {
            $year = RowCast::nullableInt($row['release_year'] ?? null);
            $titles[RowCast::int($row['id'] ?? null)] = [
                'title'       => RowCast::string($row['title'] ?? null),
                'year'        => $year !== null && $year > 0 ? $year : null,
                'path'        => RowCast::string($row['title_path'] ?? null),
                'kind'        => RowCast::string($row['kind'] ?? null),
                'found_at'    => RowCast::string($row['created_at'] ?? null),
                'merged_into' => RowCast::nullableInt($row['merged_into_id'] ?? null),
                'live'        => RowCast::int($row['live'] ?? null) === 1,
            ];
        }

        return Result::successWithArray($titles);
    }

    /**
     * Each tag's label, by id, for the tag rows.
     *
     * @param list<int> $tagIds
     * @return Result<array<int, string>>
     */
    public function tagLabels(array $tagIds): Result
    {
        return self::labelsOf($this->read('SELECT id, label FROM tags WHERE id IN (SELECT value FROM json_each(:ids))', $tagIds, 'historyTagLabels'));
    }

    /**
     * Each app tag link's tag label and connection name, by link id, for the rows of hidden links.
     *
     * @param list<int> $mappingIds
     * @return Result<array<int, string>>
     */
    public function linkLabels(array $mappingIds): Result
    {
        return self::labelsOf($this->read(
            "SELECT m.id, t.label || CASE WHEN c.name IS NULL THEN '' ELSE ' in ' || c.name END AS label
               FROM tag_mappings m JOIN tags t ON t.id = m.tag_id LEFT JOIN connections c ON c.id = m.connection_id
              WHERE m.id IN (SELECT value FROM json_each(:ids))",
            $mappingIds,
            'historyLinkLabels',
        ));
    }

    /**
     * Each episode's season and episode numbers, by entry id, as `S01E05`, for the episode match rows.
     *
     * @param list<int> $entryIds
     * @return Result<array<int, string>>
     */
    public function episodeLabels(array $entryIds): Result
    {
        return self::labelsOf($this->read(
            "SELECT e.id, 'S' || printf('%02d', COALESCE(v.number, 0)) || 'E' || printf('%02d', e.number) AS label
               FROM media_entries e LEFT JOIN media_volumes v ON v.id = e.media_volume_id
              WHERE e.id IN (SELECT value FROM json_each(:ids))",
            $entryIds,
            'historyEpisodeLabels',
        ));
    }

    /**
     * Each task run's task key, by job id, so the dialog names the task that made a change.
     *
     * @param list<int> $jobIds
     * @return Result<array<int, string>>
     */
    public function jobTaskKeys(array $jobIds): Result
    {
        return self::labelsOf($this->read('SELECT id, task_key AS label FROM jobs WHERE id IN (SELECT value FROM json_each(:ids))', $jobIds, 'historyJobTasks'));
    }

    /**
     * The rows of a literal query of this class over a list of ids.
     *
     * @param literal-string $sql
     * @param list<int> $ids
     * @return Result<list<array<string, mixed>>>
     */
    private function read(string $sql, array $ids, string $context): Result
    {
        $json = Json::encodeValue(array_values(array_unique($ids)));
        if ($ids === [] || $json === null) {
            return Result::successWithArray([]);
        }

        /* sql-identifier: each caller passes one literal query of this class */
        return $this->runner->fetchAll($sql, [':ids' => [$json, SQLITE3_TEXT]], $context, LogCategory::forClass(self::class));
    }

    /**
     * Each row's label by its id.
     *
     * @param Result<list<array<string, mixed>>> $read
     * @return Result<array<int, string>>
     */
    private static function labelsOf(Result $read): Result
    {
        if ($read->isFailure()) {
            return $read;
        }
        $labels = [];
        foreach ($read->getValue() as $row) {
            $labels[RowCast::int($row['id'] ?? null)] = RowCast::string($row['label'] ?? null);
        }

        return Result::successWithArray($labels);
    }
}
