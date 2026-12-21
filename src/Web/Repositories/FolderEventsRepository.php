<?php

declare(strict_types=1);

namespace App\Web\Repositories;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\PathScopeCondition;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;
use App\Library\Files\DeleteReason;
use App\Web\Services\FolderEvents\FolderEventScope;
use App\Web\Services\FolderEvents\FolderFile;
use App\Web\Services\FolderEvents\FolderFileChange;

/**
 * Reads what a folder's events are built from: the title's file rows, the durable change log
 * of those files, and the rows of other titles a file moved to or came from.
 *
 * Every read seeks by the title, by a file id, by an end stamp, or by a content hash, so the
 * cost follows the title rather than the library.
 */
class FolderEventsRepository
{
    private const string FILE_COLUMNS = 'mf.id, mf.media_item_id, mf.file_path, mf.filename, mf.file_extension,
                    mf.file_size, mf.edge_hash, mf.created_at, mf.deleted_at, mf.deleted_reason';

    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
    ) {
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * The title a folder is, or is a season of, and null for any other folder. A season's
     * folder is a direct child of the title's whose files belong to one volume.
     *
     * @return Result<FolderEventScope|null>
     */
    public function scopeOf(string $path): Result
    {
        $path = rtrim(PathNormalizer::normalize($path), '/');
        $candidates = $path === '' ? [] : array_values(array_unique(array_filter(
            [$path, rtrim(PathNormalizer::normalize(dirname($path)), '/')],
            static fn(string $candidate): bool => $candidate !== '' && $candidate !== '.',
        )));
        if ($candidates === []) {
            return self::noScope();
        }
        $in = SqlFragment::inList('title_path', $candidates, new SqlPlaceholderAllocator());
        $titles = $this->sqliteStatementRunner->fetchAll(
            'SELECT id, title_path FROM media_titles WHERE ' . $in->sql . ' ORDER BY LENGTH(title_path) DESC',
            $in->bindings,
            'FolderEvents title',
            LogCategory::forClass(self::class),
        );
        if ($titles->isFailure()) {
            return $titles;
        }
        $title = $titles->getValue()[0] ?? null;
        if ($title === null) {
            return self::noScope();
        }
        $scope = new FolderEventScope(
            RowCast::int($title['id'] ?? 0),
            RowCast::string($title['title_path'] ?? ''),
            $path,
        );
        if ($scope->path !== $scope->titlePath) {
            $volumes = $this->volumeCount($scope);
            if ($volumes->isFailure()) {
                return $volumes;
            }
            if ($volumes->getValue() !== 1) {
                return self::noScope();
            }
        }

        return Result::successWithNullableObject($scope, FolderEventScope::class, 'Folder event scope read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Every file row of a title, live and ended, and every row at a path in the title's folder.
     *
     * A file that moved to another title took its earlier rows along on its line, so a row in this folder
     * can be another title's now, and a row of this title can be from the folder of the title its file
     * came from. The first is an event of this folder and is read by its path. The second is an event of
     * the other folder and is left out, while a row in a folder no title has, as after the title's own
     * folder was renamed, stays.
     *
     * @return Result<list<FolderFile>>
     */
    public function titleFiles(FolderEventScope $scope): Result
    {
        $ofTitle = $this->files(
            'SELECT ' . self::FILE_COLUMNS . '
               FROM media_items mi JOIN media_files mf ON mf.media_item_id = mi.id
              WHERE mi.media_title_id = :title_id',
            [':title_id' => [$scope->titleId, SQLITE3_INTEGER]],
            'FolderEvents files',
        );
        if ($ofTitle->isFailure()) {
            return $ofTitle;
        }
        $under = PathScopeCondition::chunks([$scope->titlePath], [])[0] ?? null;
        $inFolder = $under === null ? Result::successWithArray([]) : $this->files(
            'SELECT ' . self::FILE_COLUMNS . ' FROM media_files mf WHERE (' . $under->sql . ')',
            $under->bindings,
            'FolderEvents files by path',
        );
        $inFolder = $inFolder->isFailure() ? $inFolder : Result::successWithArray(array_column($inFolder->getValue(), null, 'id'));
        $elsewhere = $inFolder->isFailure() ? [] : array_diff_key(array_column($ofTitle->getValue(), null, 'id'), $inFolder->getValue());
        $folders = $inFolder->isFailure() ? $inFolder : $this->foldersOfOtherTitles($scope->titleId, $elsewhere);
        if ($folders->isFailure()) {
            return $folders;
        }
        $kept = array_filter($elsewhere, static fn(FolderFile $file): bool => !array_any(
            $folders->getValue(),
            static fn(string $folder): bool => str_starts_with($file->path, $folder . '/'),
        ));

        return Result::successWithArray(array_values($inFolder->getValue() + $kept), 'Files of the folder read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The folders of other titles that hold any of these files.
     *
     * @param array<int, FolderFile> $files
     * @return Result<list<string>>
     */
    private function foldersOfOtherTitles(int $titleId, array $files): Result
    {
        $folders = [];
        foreach ($files as $file) {
            for ($folder = dirname($file->path); strlen($folder) > 1 && !isset($folders[$folder]); $folder = dirname($folder)) {
                $folders[$folder] = true;
            }
        }
        $found = [];
        foreach (array_chunk(array_map(strval(...), array_keys($folders)), SettingsRegistry::FOLDER_HISTORY_ITEM_ID_CHUNK) as $chunk) {
            $in = SqlFragment::inList('title_path', $chunk, new SqlPlaceholderAllocator());
            $read = $this->sqliteStatementRunner->fetchColumnList(
                'SELECT title_path FROM media_titles WHERE ' . $in->sql . ' AND id <> :title_id',
                $in->bindings + [':title_id' => [$titleId, SQLITE3_INTEGER]],
                'FolderEvents folders of other titles',
                LogCategory::forClass(self::class),
            );
            if ($read->isFailure()) {
                return $read;
            }
            array_push($found, ...array_map(RowCast::string(...), $read->getValue()));
        }

        return Result::successWithArray($found, 'Folders of other titles read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The change log rows that name any of the files, as the file changed or the one it became.
     *
     * @param list<int> $fileIds
     * @return Result<list<FolderFileChange>>
     */
    public function changes(array $fileIds): Result
    {
        $changes = [];
        foreach (array_chunk($fileIds, SettingsRegistry::FOLDER_HISTORY_ITEM_ID_CHUNK) as $chunk) {
            $in = SqlFragment::placeholders($chunk, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
            $read = $this->sqliteStatementRunner->fetchAll(
                "SELECT ev.id, ev.media_file_id, ev.new_media_file_id, ev.job_id, ev.kind, ev.created_at,
                        -- The job names its task. The event's own key is stamped by its worker.
                        COALESCE(NULLIF(TRIM(j.task_key), ''), NULLIF(TRIM(ev.task_key), ''), '') AS task_key,
                        -- A change to the file's records names what it changed in its detail, and
                        -- carries the run's sentence too when it tells the run's change, so the
                        -- detail comes first. Any other change has the sentence alone.
                        CASE WHEN json_valid(ev.details_json)
                            THEN COALESCE(json_extract(ev.details_json, '$.detail'), json_extract(ev.details_json, '$.summary'), '')
                            ELSE ''
                        END AS detail
                   FROM media_file_events ev LEFT JOIN jobs j ON j.id = ev.job_id
                  WHERE ev.media_file_id IN ({$in->sql}) OR ev.new_media_file_id IN ({$in->sql})",
                $in->bindings,
                'FolderEvents changes',
                LogCategory::forClass(self::class),
            );
            if ($read->isFailure()) {
                return $read;
            }
            foreach ($read->getValue() as $row) {
                // A change whose two files fall in different chunks is read twice.
                $changes[RowCast::int($row['id'] ?? 0)] = FolderFileChange::fromRow($row);
            }
        }

        return Result::successWithArray(array_values($changes), 'Folder changes read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param list<int> $fileIds
     * @return Result<list<FolderFile>>
     */
    public function filesById(array $fileIds): Result
    {
        return $this->filesIn($fileIds, 'mf.id', SQLITE3_INTEGER, '', 'FolderEvents other files');
    }

    /**
     * Rows that ended as moved or renamed at any of the stamps, which is where a scan's new
     * rows may have come from.
     *
     * @param list<string> $stamps
     * @return Result<list<FolderFile>>
     */
    public function relocatedAt(array $stamps): Result
    {
        return $this->filesIn(
            $stamps,
            'mf.deleted_at',
            SQLITE3_TEXT,
            " AND mf.deleted_at IS NOT NULL AND mf.deleted_reason IN ('" . DeleteReason::MOVED . "', '" . DeleteReason::RENAMED . "')",
            'FolderEvents moved in',
        );
    }

    /**
     * Live rows with any of the content hashes, which is where a moved file may be now.
     *
     * @param list<string> $edgeHashes
     * @return Result<list<FolderFile>>
     */
    public function liveByContent(array $edgeHashes): Result
    {
        return $this->filesIn($edgeHashes, 'mf.edge_hash', SQLITE3_BLOB, ' AND mf.deleted_at IS NULL', 'FolderEvents moved out');
    }

    /**
     * @param list<int|string> $values
     * @param 'mf.id'|'mf.deleted_at'|'mf.edge_hash' $column
     * @return Result<list<FolderFile>>
     */
    private function filesIn(array $values, string $column, int $type, string $condition, string $context): Result
    {
        $files = [];
        foreach (array_chunk(array_values(array_unique($values)), SettingsRegistry::FOLDER_HISTORY_ITEM_ID_CHUNK) as $chunk) {
            $in = SqlFragment::placeholders($chunk, new SqlPlaceholderAllocator(), $type);
            /* sql-identifier: the column is one of three literals and the condition is built from constants */
            $read = $this->files(
                'SELECT ' . self::FILE_COLUMNS . "
                   FROM media_files mf LEFT JOIN media_items mi ON mi.id = mf.media_item_id
                  WHERE {$column} IN ({$in->sql}){$condition}",
                $in->bindings,
                $context,
            );
            if ($read->isFailure()) {
                return $read;
            }
            $files = [...$files, ...$read->getValue()];
        }

        return Result::successWithArray($files, $context, LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param array<string, array{0: mixed, 1: int}> $bindings
     * @return Result<list<FolderFile>>
     */
    private function files(string $sql, array $bindings, string $context): Result
    {
        /* sql-identifier: every caller passes literals, the column constant, and a placeholder run */
        $read = $this->sqliteStatementRunner->fetchAll($sql, $bindings, $context, LogCategory::forClass(self::class));
        if ($read->isFailure()) {
            return $read;
        }

        return Result::successWithArray(array_map(FolderFile::fromRow(...), $read->getValue()), $context, LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * How many volumes the files under a title's folder belong to.
     *
     * @return Result<int>
     */
    private function volumeCount(FolderEventScope $scope): Result
    {
        $under = PathScopeCondition::chunks([$scope->path], [])[0] ?? null;
        if ($under === null) {
            return Result::successWithInt(0, 'No folder.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $read = $this->sqliteStatementRunner->fetchAll(
            'SELECT DISTINCT me.media_volume_id
               FROM media_files mf
               JOIN media_entry_items mei ON mei.media_item_id = mf.media_item_id
               JOIN media_entries me ON me.id = mei.media_entry_id
              WHERE (' . $under->sql . ') AND mei.media_title_id = :title_id
              LIMIT 2',
            $under->bindings + [':title_id' => [$scope->titleId, SQLITE3_INTEGER]],
            'FolderEvents volumes',
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return $read;
        }

        return Result::successWithInt(count($read->getValue()), 'Folder volumes read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<FolderEventScope|null> */
    private static function noScope(): Result
    {
        return Result::successWithNullableObject(null, FolderEventScope::class, 'The folder is neither a title nor a season.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
