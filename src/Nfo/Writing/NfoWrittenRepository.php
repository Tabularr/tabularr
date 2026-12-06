<?php

declare(strict_types=1);

namespace App\Nfo\Writing;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Merge\MediaTitleOwedMergeRepository;
use App\Nfo\Reading\NfoParser;
use App\Nfo\Scan\NfoRole;
use App\Nfo\Storage\NfoFileRepository;
use App\Nfo\Storage\NfoIdChanges;
use App\Nfo\Storage\NfoJoin;
use App\Nfo\Storage\NfoValueWriter;

/**
 * Records the NFO files Tabularr wrote, in the rows a scan reads them into: the hash of the bytes, the
 * source of each value, the ids the file is pinned to, and the episodes it is of.
 *
 * A file that a rename or another tool moved is found again by its bytes. What was read of a file that is
 * replaced leaves with it, so the values of somebody else's file stop counting when Tabularr's takes its
 * place.
 */
class NfoWrittenRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly NfoFileRepository $files,
        private readonly NfoJoin $join,
        private readonly NfoIdChanges $idChanges,
        private readonly NfoValueWriter $values,
        private readonly MediaTitleOwedMergeRepository $owedMerges,
        private readonly MediaWriteTransaction $transaction,
        private readonly ResultHandler $resultHandler,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * What is recorded of the file at a path, or of one with the same bytes that lay elsewhere. The
     * sources count only for the bytes they were recorded with.
     *
     * @param string|null $hash The hash of the bytes there, null where they are not Tabularr's.
     * @return Result<NfoWritten|null>
     */
    public function find(string $path, ?string $hash): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT written_hash, written_at, pinned_id, written_sources_json FROM nfo_files WHERE file_path = :path AND written_hash IS NOT NULL',
            [':path' => [$path, SQLITE3_TEXT]],
            'nfoWrittenAt',
            LogCategory::forClass(self::class),
        );
        $known = $row->isSuccess() && $row->getValue() !== null && $hash !== null && ($row->getValue()['written_hash'] ?? null) === $hash && ($row->getValue()['written_sources_json'] ?? null) !== null;
        if ($row->isSuccess() && !$known && $hash !== null) {
            $moved = $this->runner->fetchOne(
                'SELECT written_hash, written_at, pinned_id, written_sources_json FROM nfo_files
                  WHERE written_hash = :hash AND written_sources_json IS NOT NULL ORDER BY deleted_at IS NULL, id DESC',
                [':hash' => [$hash, SQLITE3_BLOB]],
                'nfoWrittenAs',
                LogCategory::forClass(self::class),
            );
            $row = $moved->isFailure() || $moved->getValue() !== null ? $moved : $row;
        }
        if ($row->isFailure()) {
            return $row;
        }
        $found = $row->getValue();
        if ($found === null) {
            return Result::successWithNullableObject(null, NfoWritten::class, '', LogLevel::Debug);
        }

        return Result::successWithNullableObject(new NfoWritten(
            $hash !== null && ($found['written_hash'] ?? null) === $hash ? self::sources(RowCast::nullableString($found['written_sources_json'] ?? null)) : null,
            NfoPins::read(RowCast::nullableString($found['pinned_id'] ?? null)),
            RowCast::nullableString($found['written_at'] ?? null),
        ), NfoWritten::class, '', LogLevel::Debug);
    }

    /**
     * Records that the file holds the plan's bytes, because it was written or because it held them. A
     * file that was recorded so already is left alone.
     *
     * @return Result<null>
     */
    public function record(NfoPlan $plan): Result
    {
        $path = $plan->target->path;
        $native = WindowsLongPath::forPhp($path);
        clearstatcache(true, $native);
        $size = @filesize($native);
        $mtime = @filemtime($native);
        if ($size === false || $mtime === false) {
            return Result::fileSystemFailure("The NFO file could not be found after it was written\n" . LogText::path($path))->withCategory(LogCategory::forClass(self::class));
        }
        $row = $this->runner->fetchOne(
            'SELECT id, content_hash, written_hash, media_title_id, written_sources_json, pinned_id, file_size, file_mtime, deleted_at,
                    EXISTS (SELECT 1 FROM nfo_titles t WHERE t.nfo_file_id = nfo_files.id) OR EXISTS (SELECT 1 FROM nfo_entries e WHERE e.nfo_file_id = nfo_files.id AND e.title IS NOT NULL) AS has_values
               FROM nfo_files WHERE file_path = :path',
            [':path' => [$path, SQLITE3_TEXT]],
            'nfoRowToWrite',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $before = $row->getValue();
        $id = RowCast::int($before['id'] ?? null);
        $hash = $plan->hash();
        $sources = $plan->fieldSources();
        $sourcesJson = Json::encodeStored($sources === [] ? (object) [] : $sources);
        $unchanged = $before !== null && ($before['written_hash'] ?? null) === $hash && ($before['content_hash'] ?? null) === $hash
            && RowCast::int($before['media_title_id'] ?? null) === $plan->target->titleId && ($before['written_sources_json'] ?? null) === $sourcesJson
            && RowCast::nullableString($before['pinned_id'] ?? null) === $plan->pins() && ($before['deleted_at'] ?? null) === null
            && RowCast::int($before['file_size'] ?? null) === $size && RowCast::int($before['file_mtime'] ?? null) === $mtime && RowCast::int($before['has_values'] ?? null) === 1;
        if ($unchanged) {
            return Result::success('The NFO file is recorded already.', LogLevel::Debug);
        }
        // Values were read of a file that is not Tabularr's, and only those may lose a title its file.
        $spoke = $id > 0 && ($before['content_hash'] ?? null) !== null && ($before['content_hash'] ?? null) !== ($before['written_hash'] ?? null);
        $written = $this->transaction->run(fn(): Result => $this->idChanges->around($spoke ? [$id] : [], function () use ($plan, $id, $spoke, $path, $size, $mtime, $hash, $sourcesJson): Result {
            if ($spoke) {
                $lost = $this->files->markGone([$id], DbClock::now());
                $chosen = $lost->isFailure() ? $lost : $this->join->chooseWinnersAfter($lost->getValue());
                if ($chosen->isFailure()) {
                    return $chosen;
                }
            }

            return $this->save($plan, $path, $size, $mtime, $hash, $sourcesJson);
        }));
        if (!$written instanceof Result) {
            return Result::databaseFailure('The NFO file was not recorded.')->withCategory(LogCategory::forClass(self::class));
        }
        $written->log($this->resultHandler, __METHOD__);

        return $written;
    }

    /** @return Result<null> */
    private function save(NfoPlan $plan, string $path, int $size, int $mtime, string $hash, ?string $sourcesJson): Result
    {
        $now = DbClock::now();
        $pins = $plan->pins();
        $target = $plan->target;
        $saved = $this->runner->executeReturning(
            "INSERT INTO nfo_files (file_path, role_kind, media_title_id, file_size, file_mtime, content_hash, state_kind, locked, read_owed, read_at,
                    written_hash, written_at, pinned_id, written_sources_json, created_at, updated_at)
             VALUES (:path, :role, :title, :size, :mtime, :hash, 'read', 0, 0, :now, :hash, :now, :pins, :sources, :now, :now)
             ON CONFLICT (file_path) DO UPDATE SET
                role_kind = excluded.role_kind, media_title_id = excluded.media_title_id, file_size = excluded.file_size, file_mtime = excluded.file_mtime,
                content_hash = excluded.content_hash, state_kind = 'read', problem_kind = NULL, problem_line = NULL, root_name = NULL, skipped_tags_json = NULL,
                locked = 0, read_owed = 0, read_at = :now, written_at = CASE WHEN written_hash IS excluded.written_hash THEN written_at ELSE :now END,
                written_hash = excluded.written_hash, pinned_id = excluded.pinned_id, written_sources_json = excluded.written_sources_json,
                filled_json = NULL, numbers_differ = 0, deleted_at = NULL, updated_at = :now
             RETURNING id",
            [
                ':path'    => [$path, SQLITE3_TEXT],
                ':role'    => [$target->role->value, SQLITE3_TEXT],
                ':title'   => [$target->titleId, SQLITE3_INTEGER],
                ':size'    => [$size, SQLITE3_INTEGER],
                ':mtime'   => [$mtime, SQLITE3_INTEGER],
                ':hash'    => [$hash, SQLITE3_BLOB],
                ':pins'    => [$pins, $pins === null ? SQLITE3_NULL : SQLITE3_TEXT],
                ':sources' => [$sourcesJson, $sourcesJson === null ? SQLITE3_NULL : SQLITE3_TEXT],
                ':now'     => [$now, SQLITE3_TEXT],
            ],
            'recordNfoWritten',
            LogCategory::forClass(self::class),
        );
        if ($saved->isFailure()) {
            return $saved;
        }

        return $this->saveValues(RowCast::int($saved->getValue()[0]['id'] ?? null), $plan, $now);
    }

    /**
     * Stores what the file says, with the title and the episodes it is of. That tells which media server's
     * row repeats it, and what it gives once no source does, see {@see \App\Nfo\Source\NfoOwnRow}.
     *
     * @return Result<null>
     */
    private function saveValues(int $id, NfoPlan $plan, string $now): Result
    {
        $target = $plan->target;
        $values = $this->values->replace($id, $target->role->root(), NfoParser::parse($plan->bytes), $now);
        if ($values->isFailure()) {
            return $values;
        }
        $titleId = [':title' => [$target->titleId, SQLITE3_INTEGER], ':id' => [$id, SQLITE3_INTEGER]];
        $writes = [
            ['UPDATE nfo_titles SET media_title_id = :title WHERE nfo_file_id = :id', $titleId],
            ['UPDATE nfo_volumes SET media_title_id = :title WHERE nfo_file_id = :id', $titleId],
        ];
        foreach ($target->role === NfoRole::Episode ? $target->entries : [] as $entry) {
            $writes[] = [
                'UPDATE nfo_entries SET media_title_id = :title, media_entry_id = :entry, numbers_fit = 1
                  WHERE nfo_file_id = :id AND volume_number = :season AND entry_number = :episode',
                [
                    ...$titleId,
                    ':entry'   => [$entry['id'], SQLITE3_INTEGER],
                    ':season'  => [$entry['season'], SQLITE3_INTEGER],
                    ':episode' => [$entry['episode'], SQLITE3_INTEGER],
                ],
            ];
        }
        foreach ($writes as [$sql, $bindings]) {
            $joined = $this->runner->execute($sql, $bindings, 'joinNfoWritten', LogCategory::forClass(self::class));
            if ($joined->isFailure()) {
                return $joined;
            }
        }

        return Result::success('NFO file recorded.', LogLevel::Debug);
    }

    /**
     * Records that the bytes at a path are somebody else's now, where Tabularr's stood. The next scan
     * notes it too. What the file gave its title goes, so the title owes a merge.
     *
     * @return Result<int>
     */
    public function noteChanged(string $path, string $hash): Result
    {
        $noted = $this->transaction->run(function () use ($path, $hash): Result {
            $changed = $this->runner->executeReturning(
                // The next read stores what it says, so the hash is none any file has.
                'UPDATE nfo_files SET content_hash = zeroblob(16), read_owed = 1, updated_at = :now
                  WHERE file_path = :path AND written_hash IS NOT NULL AND written_hash <> :hash AND (content_hash IS NULL OR content_hash = written_hash)
                  RETURNING media_title_id',
                [':path' => [$path, SQLITE3_TEXT], ':hash' => [$hash, SQLITE3_BLOB], ':now' => [DbClock::now(), SQLITE3_TEXT]],
                'noteNfoChanged',
                LogCategory::forClass(self::class),
            );
            if ($changed->isFailure()) {
                return $changed;
            }
            $titles = array_map(static fn(array $row): int => RowCast::int($row['media_title_id'] ?? null), $changed->getValue());
            $owed = $this->owedMerges->owe($titles);

            return $owed->isFailure() ? $owed : Result::successWithInt(count($titles), '', LogLevel::Debug);
        });

        return $noted instanceof Result ? $noted : Result::databaseFailure('The changed NFO file was not noted.')->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The tags Fill Missing Tags added to the file at a path, by block key and tag, or none. A file that
     * moved with its video is found by its bytes among the title's files that held them.
     *
     * @param string $hash The binary hash of the bytes at the path.
     * @return Result<array<string, array<string, array{source: string, text: string}>>>
     */
    public function filled(string $path, string $hash = '', int $titleId = 0): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT filled_json FROM nfo_files WHERE file_path = :path AND filled_json IS NOT NULL AND deleted_at IS NULL',
            [':path' => [$path, SQLITE3_TEXT]],
            'nfoFilledAt',
            LogCategory::forClass(self::class),
        );
        if ($row->isSuccess() && $row->getValue() === null && $hash !== '' && $titleId > 0) {
            $row = $this->runner->fetchOne(
                'SELECT filled_json FROM nfo_files WHERE media_title_id = :title AND content_hash = :hash AND filled_json IS NOT NULL AND file_path <> :path
                  ORDER BY deleted_at IS NULL DESC, id DESC',
                [':title' => [$titleId, SQLITE3_INTEGER], ':hash' => [$hash, SQLITE3_BLOB], ':path' => [$path, SQLITE3_TEXT]],
                'nfoFilledAs',
                LogCategory::forClass(self::class),
            );
        }
        if ($row->isFailure()) {
            return $row;
        }

        return Result::successWithArray(NfoFiller::records(RowCast::string($row->getValue()['filled_json'] ?? null)), '', LogLevel::Debug);
    }

    /**
     * Records the tags a fill added to somebody else's file, and what the file says now. The file stays
     * somebody else's, so no hash of Tabularr's is kept, and the next scan of a path that reads NFO files
     * reads it again.
     *
     * @return Result<null>
     */
    public function recordFilled(NfoPlan $plan): Result
    {
        $path = $plan->target->path;
        $native = WindowsLongPath::forPhp($path);
        clearstatcache(true, $native);
        $size = @filesize($native);
        $mtime = @filemtime($native);
        $bytes = $size === false ? false : @file_get_contents($native);
        if ($size === false || $mtime === false || $bytes === false) {
            return Result::fileSystemFailure("The NFO file could not be found after it was written\n" . LogText::path($path))->withCategory(LogCategory::forClass(self::class));
        }
        $filledJson = $plan->filled === [] ? null : Json::encodeStored($plan->filled);
        $now = DbClock::now();
        $target = $plan->target;
        $recorded = $this->transaction->run(function () use ($path, $size, $mtime, $bytes, $filledJson, $now, $target): Result {
            $saved = $this->runner->executeReturning(
                "INSERT INTO nfo_files (file_path, role_kind, media_title_id, file_size, file_mtime, content_hash, state_kind, locked, read_owed, read_at,
                        filled_json, created_at, updated_at)
                 VALUES (:path, :role, :title, :size, :mtime, :hash, 'read', 0, 1, :now, :filled, :now, :now)
                 ON CONFLICT (file_path) DO UPDATE SET
                    role_kind = excluded.role_kind, media_title_id = excluded.media_title_id, file_size = excluded.file_size, file_mtime = excluded.file_mtime,
                    content_hash = excluded.content_hash, state_kind = 'read', problem_kind = NULL, problem_line = NULL, read_owed = 1, read_at = :now,
                    written_hash = NULL, written_at = NULL, pinned_id = NULL, written_sources_json = NULL, filled_json = excluded.filled_json,
                    deleted_at = NULL, updated_at = :now
                 RETURNING id",
                [
                    ':path'   => [$path, SQLITE3_TEXT],
                    ':role'   => [$target->role->value, SQLITE3_TEXT],
                    ':title'  => [$target->titleId, SQLITE3_INTEGER],
                    ':size'   => [$size, SQLITE3_INTEGER],
                    ':mtime'  => [$mtime, SQLITE3_INTEGER],
                    ':hash'   => [hash('xxh128', $bytes, true), SQLITE3_BLOB],
                    ':filled' => [$filledJson, $filledJson === null ? SQLITE3_NULL : SQLITE3_TEXT],
                    ':now'    => [$now, SQLITE3_TEXT],
                ],
                'recordNfoFilled',
                LogCategory::forClass(self::class),
            );
            if ($saved->isFailure()) {
                return $saved;
            }
            $id = RowCast::int($saved->getValue()[0]['id'] ?? null);
            $values = $this->saveValues($id, new NfoPlan(NfoPlanKind::Fill, $target, bytes: $bytes), $now);

            return $values->isFailure() ? $values : $this->owedMerges->owe([$target->titleId]);
        });

        return $recorded instanceof Result ? $recorded->log($this->resultHandler, __METHOD__) : Result::databaseFailure('The filled NFO file was not recorded.')->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The paths among these that hold a file Tabularr wrote or filled tags into, as far as the database knows.
     * The file's own mark, or its filled tags, decide when it is written.
     *
     * @param list<string> $paths
     * @return Result<array<string, true>>
     */
    public function ownAmong(array $paths): Result
    {
        $own = [];
        foreach (array_chunk(array_values(array_unique($paths)), 500) as $chunk) {
            $in = SqlFragment::inList('file_path', $chunk, new SqlPlaceholderAllocator());
            $rows = $this->runner->fetchAll(
                'SELECT file_path FROM nfo_files WHERE ' . $in->sql . ' AND (written_hash IS NOT NULL OR filled_json IS NOT NULL) AND deleted_at IS NULL',
                $in->bindings,
                'nfoOwnAmong',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $own[RowCast::string($row['file_path'] ?? null)] = true;
            }
        }

        return Result::successWithArray($own, '', LogLevel::Debug);
    }

    /**
     * Those of the library paths that hold a file Tabularr wrote or filled tags into, as far as the database knows.
     *
     * @param list<string> $roots
     * @return Result<list<string>>
     */
    public function rootsHoldingOwn(array $roots): Result
    {
        return $this->files->writtenRoots($roots, filledToo: true);
    }

    /** @return array<string, array<string, string>>|null */
    private static function sources(?string $json): ?array
    {
        $decoded = $json === null ? null : Json::decodeStored($json, $problem);
        if (!is_array($decoded)) {
            return null;
        }
        $sources = [];
        foreach ($decoded as $key => $fields) {
            foreach (is_array($fields) ? $fields : [] as $name => $source) {
                if (is_string($source)) {
                    $sources[(string) $key][(string) $name] = $source;
                }
            }
        }

        return $sources;
    }
}
