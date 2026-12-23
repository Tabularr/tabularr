<?php

declare(strict_types=1);

namespace App\Library\Release;

use App\Core\Database\MainDatabase;
use App\Core\Database\PathScopeCondition;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Files\DeleteReason;

/** Persists filename-derived release facts beside media_files. */
class MediaFileReleaseRepository
{
    /** A row no one edited and no one overrode. */
    private const string UNEDITED = "edited_at IS NULL AND overrides_json IN ('', '[]')";

    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $runner;
    private readonly SqliteTransactionRunner $transactions;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly ReleaseFactsParser $parser,
        private readonly ReleaseFactsMerger $merger,
        private readonly ResultHandler $resultHandler,
        private readonly ReleaseFactsCorrector $corrector,
        private readonly ReleaseNameHistoryReader $histories,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->runner = $sqliteRunnerFactory->createStatementRunner(
            $this->db,
            $logger,
            SqliteRetryPolicy::defaultWrite(),
        );
        $this->transactions = $sqliteRunnerFactory->createTransactionRunner(
            $this->db,
            $logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /** @return Result<int> */
    public function parseAndStoreNew(int $mediaFileId, string $filename, string $now): Result
    {
        return $this->store(
            $mediaFileId,
            $this->parser->parse($filename),
            basename($filename),
            $now,
            null,
            false,
        );
    }

    /**
     * Fills a file that has no stored facts, and leaves stored ones as they are.
     *
     * The facts are the ones its names give in the order it had them, merged as each rename
     * merged them, so what a rename carried comes back with the row.
     *
     * @return Result<int>
     */
    public function parseAndStoreMissing(int $mediaFileId, string $now): Result
    {
        $file = $this->runner->fetchOne(
            'SELECT mf.filename
               FROM media_files mf
               LEFT JOIN media_file_releases mfr ON mfr.media_file_id = mf.id
              WHERE mf.id = :media_file_id AND mfr.media_file_id IS NULL',
            [':media_file_id' => [$mediaFileId, SQLITE3_INTEGER]],
            'parseAndStoreMissing read',
            LogCategory::forClass(self::class),
        );
        if ($file->isFailure()) {
            return $file;
        }
        $row = $file->getValue();
        if ($row === null) {
            return Result::successWithInt(0, 'The release facts are stored.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $filename = RowCast::string($row['filename'] ?? '');
        $history = $this->histories->forFile($mediaFileId, $filename);
        if ($history->isFailure()) {
            return $history;
        }
        $names = array_reverse($history->getValue()->names);
        $facts = $this->parser->parse($names[0]);
        foreach (array_slice($names, 1) as $index => $name) {
            $facts = $this->merger->merge($facts, $this->parser->parse($names[$index]), $this->parser->parse($name));
        }

        return $this->store($mediaFileId, $facts, basename($filename), $now, null, false);
    }

    /**
     * Gives a file a restore put back the facts of the file it displaced, which came from it and
     * hold what was edited since. Facts the restored row still has stay unless the displaced file's
     * were edited, and not earlier. With none on either side they are filled as
     * {@see parseAndStoreMissing()} does.
     *
     * @return Result<int>
     */
    public function carryBackOrStoreMissing(int $mediaFileId, ?int $displacedId, string $now): Result
    {
        $pair = $this->runner->fetchOne(
            'SELECT mf.filename, displaced.filename AS displaced_filename
               FROM media_files mf
               JOIN media_files displaced ON displaced.id = :displaced_id
               JOIN media_file_releases theirs ON theirs.media_file_id = displaced.id
               LEFT JOIN media_file_releases own ON own.media_file_id = mf.id
              WHERE mf.id = :media_file_id
                AND (own.media_file_id IS NULL OR theirs.edited_at >= COALESCE(own.edited_at, \'\'))',
            [
                ':displaced_id' => [$displacedId ?? 0, SQLITE3_INTEGER],
                ':media_file_id' => [$mediaFileId, SQLITE3_INTEGER],
            ],
            'carryBackOrStoreMissing read',
            LogCategory::forClass(self::class),
        );
        if ($pair->isFailure()) {
            return $pair;
        }
        $row = $pair->getValue();

        return $row === null
            ? $this->parseAndStoreMissing($mediaFileId, $now)
            : $this->carryOverAndMerge(
                (int) $displacedId,
                $mediaFileId,
                RowCast::string($row['displaced_filename'] ?? ''),
                RowCast::string($row['filename'] ?? ''),
                $now,
            );
    }

    /**
     * Fills the files of one backfill page that have no row from their names, and corrects the
     * rows an older parser read, inside a single transaction.
     *
     * A fact a rename carried is not in the name, so a stored value goes only where
     * {@see ReleaseFactsCorrector} can tell that the older parser got it wrong.
     *
     * A page is 500 rows, and one autocommit per row is 500 fsyncs against a library of
     * six figures. The whole page commits or none of it does, and the caller resumes from
     * its own keyset cursor either way.
     *
     * @param list<array{id: int, filename: string}> $rows
     * @return Result<int>
     */
    public function parseAndStoreBackfillPage(array $rows, string $now): Result
    {
        if ($rows === []) {
            return Result::successWithInt(0);
        }

        /** @var Result<never>|null $failure */
        $failure = null;
        $stored = $this->transactions->runImmediate(function () use ($rows, $now, &$failure): int|false {
            $read = $this->findByMediaFileIds(array_column($rows, 'id'));
            if ($read->isFailure()) {
                $failure = $read;

                return false;
            }
            $count = 0;
            foreach ($rows as $row) {
                $result = $this->storeBackfill($row['id'], $row['filename'], $read->getValue()[$row['id']]['facts'] ?? null, $now);
                if ($result->isFailure()) {
                    $failure = $result;

                    return false;
                }
                $count++;
            }

            return $count;
        }, 'parseAndStoreBackfillPage');

        if (!is_int($stored)) {
            return $failure ?? Result::databaseFailure('Could not store the release backfill page.')
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithInt($stored, 'Release backfill page stored.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<int> */
    private function storeBackfill(int $mediaFileId, string $filename, ?ReleaseFacts $stored, string $now): Result
    {
        if ($stored === null) {
            return $this->store($mediaFileId, $this->parser->parse($filename), basename($filename), $now, null, true);
        }
        $history = new ReleaseNameHistory([basename($filename)], false);
        if ($this->corrector->disputedFields($stored, $filename) !== []) {
            $recorded = $this->histories->forFile($mediaFileId, basename($filename));
            if ($recorded->isFailure()) {
                return $recorded;
            }
            $history = $recorded->getValue();
        }

        return $this->store($mediaFileId, $this->corrector->correct($stored, $history), basename($filename), $now, null, true);
    }

    /**
     * Carries release facts to a new file row and applies only facts changed by the rename.
     * The row keeps the parser version of the facts it carries, because no one read those again.
     *
     * @return Result<int>
     */
    public function carryOverAndMerge(
        int $oldMediaFileId,
        int $newMediaFileId,
        string $oldFilename,
        string $newFilename,
        string $now,
    ): Result {
        $rowResult = $this->runner->fetchOne(
            'SELECT * FROM media_file_releases WHERE media_file_id = :media_file_id',
            [':media_file_id' => [$oldMediaFileId, SQLITE3_INTEGER]],
            'carryOverAndMerge read',
            LogCategory::forClass(self::class),
        );
        if ($rowResult->isFailure()) {
            return $rowResult;
        }

        $oldParsed = $this->parser->parse($oldFilename);
        $row = $rowResult->getValue();
        $stored = $oldParsed;
        if ($row !== null) {
            $decoded = ReleaseFacts::fromRow($row)->log($this->resultHandler, __METHOD__);
            if ($decoded->isFailure()) {
                return $decoded;
            }
            $stored = $decoded->getValue();
        }
        $merged = $this->merger->merge($stored, $oldParsed, $this->parser->parse($newFilename));
        $editedAt = $row === null ? null : self::nullableString($row, 'edited_at');
        $version = $row === null ? ReleaseFactsParser::VERSION : RowCast::int($row['parser_version'] ?? 0);

        return $this->store(
            $newMediaFileId,
            $merged,
            basename($newFilename),
            $now,
            $editedAt,
            false,
            min($version, ReleaseFactsParser::VERSION),
        );
    }

    /**
     * Returns one keyset page of live files needing an initial parse or parser upgrade.
     *
     * @return Result<list<array{id: int, filename: string}>>
     */
    public function backfillPage(int $afterId, int $limit): Result
    {
        $result = $this->runner->fetchAll(
            'SELECT mf.id, mf.filename
               FROM media_files mf
               LEFT JOIN media_file_releases mfr ON mfr.media_file_id = mf.id
              WHERE mf.deleted_at IS NULL
                AND mf.id > :after_id
                AND (
                    mfr.media_file_id IS NULL
                    OR (mfr.parser_version < :parser_version AND mfr.edited_at IS NULL)
                )
              ORDER BY mf.id
              LIMIT :limit',
            [
                ':after_id' => [$afterId, SQLITE3_INTEGER],
                ':parser_version' => [ReleaseFactsParser::VERSION, SQLITE3_INTEGER],
                ':limit' => [max(1, $limit), SQLITE3_INTEGER],
            ],
            'backfillPage',
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return $result;
        }

        $rows = [];
        foreach ($result->getValue() as $row) {
            $rows[] = [
                'id' => RowCast::int($row['id'] ?? 0),
                'filename' => RowCast::string($row['filename'] ?? ''),
            ];
        }

        return Result::successWithArray($rows, 'Release backfill page loaded.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<int> */
    public function backfillCandidateCount(): Result
    {
        $result = $this->runner->fetchOne(
            'SELECT COUNT(*) AS total
               FROM media_files mf
               LEFT JOIN media_file_releases mfr ON mfr.media_file_id = mf.id
              WHERE mf.deleted_at IS NULL
                AND (
                    mfr.media_file_id IS NULL
                    OR (mfr.parser_version < :parser_version AND mfr.edited_at IS NULL)
                )',
            [':parser_version' => [ReleaseFactsParser::VERSION, SQLITE3_INTEGER]],
            'backfillCandidateCount',
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return $result;
        }

        return Result::successWithInt(RowCast::int($result->getValue()['total'] ?? 0));
    }

    /**
     * The streaming service codes live files carry, most used first.
     *
     * The CROSS JOIN keeps the releases table outer, so the query walks the
     * `streaming_service` index rather than every live file: 1.4 ms against 42 ms on a copy of a large
     * library on 2026-10-03.
     *
     * @return Result<list<string>>
     */
    public function streamingServices(): Result
    {
        $result = $this->runner->fetchAll(
            "SELECT /* bulk-read-allow: one row per streaming service, a few dozen */ mfr.streaming_service AS service, COUNT(*) AS files
               FROM media_file_releases mfr
              CROSS JOIN media_files mf ON mf.id = mfr.media_file_id
              WHERE mf.deleted_at IS NULL
                AND mfr.streaming_service IS NOT NULL AND mfr.streaming_service != ''
              GROUP BY mfr.streaming_service
              ORDER BY files DESC, service",
            [],
            'streamingServices',
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return $result;
        }

        /** @var Result<list<string>> $services */
        $services = Result::successWithArray(
            array_map(static fn(array $row): string => RowCast::string($row['service'] ?? null), $result->getValue()),
            'Streaming services loaded.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
        return $services;
    }

    /**
     * @param int[] $mediaFileIds
     * @return Result<array<int, array{facts: ReleaseFacts, parsed_from: string}>>
     */
    public function findByMediaFileIds(array $mediaFileIds): Result
    {
        $ids = array_values(array_unique(array_filter(
            $mediaFileIds,
            static fn(int $id): bool => $id > 0,
        )));
        if ($ids === []) {
            return Result::successWithArray([], 'No release rows requested.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $found = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $in = SqlFragment::placeholders(array_values($chunk), new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
            $result = $this->runner->fetchAll(
                'SELECT * FROM media_file_releases WHERE media_file_id IN (' . $in->sql . ')',
                $in->bindings,
                'findByMediaFileIds',
                LogCategory::forClass(self::class),
            );
            if ($result->isFailure()) {
                return $result;
            }
            foreach ($result->getValue() as $row) {
                $mediaFileId = RowCast::int($row['media_file_id'] ?? 0);
                $decoded = ReleaseFacts::fromRow($row)->log($this->resultHandler, __METHOD__);
                if ($decoded->isFailure()) {
                    return $decoded;
                }
                $found[$mediaFileId] = [
                    'facts' => $decoded->getValue(),
                    'parsed_from' => RowCast::string($row['parsed_from'] ?? ''),
                ];
            }
        }

        return Result::successWithArray($found, 'Release rows loaded.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Writes the given facts and stamps edited_at so a later parser backfill leaves them.
     *
     * @param list<array{media_file_id: int, facts: ReleaseFacts, parsed_from: string}> $updates
     * @return Result<int>
     */
    public function saveEdited(array $updates, string $now): Result
    {
        if ($updates === []) {
            return Result::successWithInt(0);
        }

        /** @var Result<int>|null $failure */
        $failure = null;
        $saved = $this->transactions->runImmediate(function () use ($updates, $now, &$failure): int|false {
            $count = 0;
            foreach ($updates as $update) {
                $result = $this->store(
                    $update['media_file_id'],
                    $update['facts'],
                    $update['parsed_from'] !== '' ? $update['parsed_from'] : 'manual',
                    $now,
                    $now,
                    false,
                );
                if ($result->isFailure()) {
                    $failure = $result;

                    return false;
                }
                $count++;
            }

            return $count;
        }, 'saveEdited');

        if (!is_int($saved)) {
            return $failure ?? Result::databaseFailure('Could not save release facts.')
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithInt($saved, 'Release facts saved.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Deletes the rows of removed files, and keeps the edited ones for a file that returns.
     *
     * @param int[] $mediaFileIds
     * @return Result<int>
     */
    public function deleteUneditedByMediaFileIds(array $mediaFileIds): Result
    {
        return $this->deleteRows($mediaFileIds, ' AND ' . self::UNEDITED);
    }

    /**
     * Deletes the rows of files whose own row a confirmed purge deletes, edited ones included.
     *
     * @param int[] $mediaFileIds
     * @return Result<int>
     */
    public function deleteByMediaFileIds(array $mediaFileIds): Result
    {
        return $this->deleteRows($mediaFileIds, '');
    }

    /**
     * @param int[] $mediaFileIds
     * @return Result<int>
     */
    private function deleteRows(array $mediaFileIds, string $condition): Result
    {
        if ($mediaFileIds === []) {
            return Result::successWithInt(0);
        }

        $deleted = 0;
        foreach (array_chunk($mediaFileIds, 500) as $chunk) {
            $run = SqlFragment::positional(count($chunk));
            /* sql-identifier: the condition is one of this class's two literals */
            $stmt = $this->db->prepare("DELETE FROM media_file_releases WHERE media_file_id IN ({$run->sql}){$condition}");
            if ($stmt === false) {
                return Result::databaseFailure('Could not prepare release-fact deletion: ' . $this->db->lastErrorMsg())
                    ->withCategory(LogCategory::forClass(self::class));
            }
            foreach (array_values($chunk) as $index => $id) {
                $stmt->bindValue($index + 1, $id, SQLITE3_INTEGER);
            }
            if ($this->runner->executeWrite($stmt, 'deleteByMediaFileIds', LogCategory::forClass(self::class)) === false) {
                return Result::databaseFailure('Could not delete release facts: ' . $this->db->lastErrorMsg())
                    ->withCategory(LogCategory::forClass(self::class));
            }
            $deleted += $this->db->changes();
        }

        return Result::successWithInt($deleted);
    }

    /**
     * Deletes the unedited rows of the removed files in a scope.
     *
     * The row of a file another row replaced went as its facts were carried, so one that is still
     * there holds facts whose carry failed, and it stays. A file a task wrote over without reading
     * it has no event to another row, and its row goes.
     *
     * @param array<int, string> $directoryScopes
     * @param array<int, string> $fileScopes
     * @return Result<int>
     */
    public function deleteByScope(array $directoryScopes, array $fileScopes): Result
    {
        $scopes = PathScopeCondition::chunks($directoryScopes, $fileScopes);
        if ($scopes === []) {
            return Result::successWithInt(0);
        }

        $deleted = 0;
        foreach ($scopes as $scope) {
            $stmt = $this->db->prepare(
                'DELETE FROM media_file_releases
                  WHERE ' . self::UNEDITED . '
                    AND media_file_id IN (
                      SELECT id FROM media_files' . PathScopeCondition::DELETED_SCOPE_INDEX_HINT . '
                       WHERE deleted_at IS NOT NULL
                         AND deleted_reason NOT IN (:restored, :renamed, :moved, :changed, :rolled_back)
                         AND NOT (deleted_reason = :processed AND EXISTS (
                             SELECT 1 FROM media_file_events e
                              WHERE e.media_file_id = media_files.id AND e.new_media_file_id IS NOT NULL
                         ))
                         AND (' . $scope->sql . ')
                  )',
            );
            if ($stmt === false) {
                return Result::databaseFailure('Could not prepare scoped release-fact deletion: ' . $this->db->lastErrorMsg())
                    ->withCategory(LogCategory::forClass(self::class));
            }
            $stmt->bindValue(':restored', DeleteReason::RESTORED_FROM_MISSING, SQLITE3_TEXT);
            $stmt->bindValue(':renamed', DeleteReason::RENAMED, SQLITE3_TEXT);
            $stmt->bindValue(':moved', DeleteReason::MOVED, SQLITE3_TEXT);
            $stmt->bindValue(':changed', DeleteReason::CHANGED, SQLITE3_TEXT);
            $stmt->bindValue(':processed', DeleteReason::PROCESSED, SQLITE3_TEXT);
            $stmt->bindValue(':rolled_back', DeleteReason::ROLLED_BACK, SQLITE3_TEXT);
            foreach ($scope->bindings as $key => [$value, $type]) {
                $stmt->bindValue($key, $value, $type);
            }
            if ($this->runner->executeWrite($stmt, 'deleteByScope', LogCategory::forClass(self::class)) === false) {
                return Result::databaseFailure('Could not delete scoped release facts: ' . $this->db->lastErrorMsg())
                    ->withCategory(LogCategory::forClass(self::class));
            }
            $deleted += $this->db->changes();
        }

        return Result::successWithInt($deleted);
    }

    /**
     * @return Result<int>
     */
    private function store(
        int $mediaFileId,
        ReleaseFacts $facts,
        string $parsedFrom,
        string $now,
        ?string $editedAt,
        bool $backfill,
        int $parserVersion = ReleaseFactsParser::VERSION,
    ): Result {
        $where = $backfill
            ? ' WHERE media_file_releases.edited_at IS NULL
                    AND media_file_releases.parser_version < excluded.parser_version'
            : '';
        $overridesJson = Json::encodeValue($facts->overrides);
        if ($overridesJson === null) {
            return Result::invalidJsonFailure('Could not encode overrides_json as JSON: ' . json_last_error_msg());
        }

        /* sql-identifier: the optional WHERE fragment is selected only by the internal backfill flag */
        return $this->runner->execute(
            'INSERT INTO media_file_releases (
                media_file_id, source, resolution, quality_name, streaming_service,
                release_group, edition, proper, repack, version, notes, revision_real, overrides_json, parsed_from,
                parser_version, edited_at, created_at, updated_at
             ) VALUES (
                :media_file_id, :source, :resolution, :quality_name, :streaming_service,
                :release_group, :edition, :proper, :repack, :version, :notes, :revision_real, :overrides_json, :parsed_from,
                :parser_version, :edited_at, :created_at, :updated_at
             )
             ON CONFLICT(media_file_id) DO UPDATE SET
                source = excluded.source,
                resolution = excluded.resolution,
                quality_name = excluded.quality_name,
                streaming_service = excluded.streaming_service,
                release_group = excluded.release_group,
                edition = excluded.edition,
                proper = excluded.proper,
                repack = excluded.repack,
                version = excluded.version,
                notes = excluded.notes,
                revision_real = excluded.revision_real,
                overrides_json = excluded.overrides_json,
                parsed_from = excluded.parsed_from,
                parser_version = excluded.parser_version,
                edited_at = excluded.edited_at,
                updated_at = excluded.updated_at' . $where,
            [
                ':media_file_id' => [$mediaFileId, SQLITE3_INTEGER],
                ':source' => self::textBinding($facts->source),
                ':resolution' => self::intBinding($facts->resolution),
                ':quality_name' => self::textBinding($facts->qualityName),
                ':streaming_service' => self::textBinding($facts->streamingService),
                ':release_group' => self::textBinding($facts->releaseGroup),
                ':edition' => self::textBinding($facts->edition),
                ':proper' => [$facts->proper ? 1 : 0, SQLITE3_INTEGER],
                ':repack' => [$facts->repack ? 1 : 0, SQLITE3_INTEGER],
                ':version' => self::textBinding($facts->version),
                ':notes' => self::textBinding($facts->notes),
                ':revision_real' => self::intBinding($facts->revisionReal),
                ':overrides_json' => [$overridesJson, SQLITE3_TEXT],
                ':parsed_from' => [$parsedFrom, SQLITE3_TEXT],
                ':parser_version' => [$parserVersion, SQLITE3_INTEGER],
                ':edited_at' => self::textBinding($editedAt),
                ':created_at' => [$now, SQLITE3_TEXT],
                ':updated_at' => [$now, SQLITE3_TEXT],
            ],
            'store',
            LogCategory::forClass(self::class),
        );
    }

    /** @return array{0: string|null, 1: int} */
    private static function textBinding(?string $value): array
    {
        return [$value, $value === null ? SQLITE3_NULL : SQLITE3_TEXT];
    }

    /** @return array{0: int|null, 1: int} */
    private static function intBinding(?int $value): array
    {
        return [$value, $value === null ? SQLITE3_NULL : SQLITE3_INTEGER];
    }

    /** @param array<string, mixed> $row */
    private static function nullableString(array $row, string $key): ?string
    {
        $value = RowCast::string($row[$key] ?? '');

        return $value !== '' ? $value : null;
    }
}
