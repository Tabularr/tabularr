<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Remote;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\RowCast;
use App\MediaServer\MediaServerService;

/**
 * Turns a local assignment change into owed push rows for the mappings that push.
 *
 * Callers hand over the titles and tags they changed, not the operation. The
 * operation is recomputed from the current `media_title_tags` state, so an enqueue
 * cannot disagree with what the database now says, and an add followed by a remove in
 * one request queues one remove.
 *
 * A mapping that only pulls is never enqueued for, whatever the change was. A push is
 * queued only where the app's stored state disagrees with what the mapping owes, as the
 * reconcile's difference pass decides, or where a queued row of the pair says otherwise.
 */
final class TitleTagPushEnqueuer
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly TitleTagOwedPushRepository $owedPushes,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /**
     * Queues the pushes owed after these titles changed.
     *
     * Runs inside the caller's transaction, so a request never returns having made a
     * local change whose push was lost.
     *
     * An empty `$tagIds` reconciles every tag that has a pushing mapping, which is what
     * a replace or a clear needs: those remove tags the caller never named, and a tag
     * filter built from the request would miss exactly those.
     *
     * @param list<int> $mediaTitleIds
     * @param list<int> $tagIds
     * @return Result<int> owed push rows written
     */
    public function enqueueForTitles(array $mediaTitleIds, array $tagIds = []): Result
    {
        $mediaTitleIds = self::positiveIds($mediaTitleIds);
        $tagIds = self::positiveIds($tagIds);
        if ($mediaTitleIds === []) {
            return Result::successWithInt(0, 'Nothing changed that a mapping pushes.', LogLevel::Debug);
        }

        $written = 0;
        $matches = TitleTagRemoteMatchesFactory::create($this->runner);
        foreach ($this->tagChunks($tagIds) as $tagChunk) {
            $mappings = $this->pushingMappings($tagChunk);
            if ($mappings->isFailure()) {
                return $mappings;
            }
            foreach ($mappings->getValue() as $mapping) {
                $values = $matches->values($mapping['connection_id'], $mapping['media_server'], $mapping['remote_key']);
                if ($values->isFailure()) {
                    return $values;
                }
                foreach (array_chunk($mediaTitleIds, SettingsRegistry::TITLE_TAG_SELECTION_CHUNK_SIZE) as $titleChunk) {
                    $rows = $this->owedRows($mapping, $values->getValue(), $titleChunk);
                    if ($rows->isFailure()) {
                        return $rows;
                    }
                    $queued = $this->owedPushes->enqueue($rows->getValue());
                    if ($queued->isFailure()) {
                        return $queued;
                    }
                    $written += $queued->getValue();
                }
            }
        }

        return Result::successWithInt($written, sprintf('%s tag push(es) queued.', CountFormatter::format($written)), LogLevel::Debug);
    }

    /**
     * The tag filters to walk, one chunk at a time, or a single unfiltered pass.
     *
     * @param list<int> $tagIds
     * @return list<list<int>>
     */
    private function tagChunks(array $tagIds): array
    {
        return $tagIds === [] ? [[]] : array_chunk($tagIds, SettingsRegistry::TITLE_TAG_SELECTION_CHUNK_SIZE);
    }

    /**
     * The enabled mappings that push and are not held, limited to `$tagIds` when it is not empty.
     *
     * @param list<int> $tagIds
     * @return Result<list<array{id: int, connection_id: int, remote_key: string, media_server: bool}>>
     */
    private function pushingMappings(array $tagIds): Result
    {
        $bindings = [];
        $tagSql = '';
        if ($tagIds !== []) {
            [$tagIn, $bindings] = self::inClause($tagIds, ':tag');
            $tagSql = " AND m.tag_id IN {$tagIn}";
        }

        /* sql-identifier: a run of named placeholders, one per bound tag id, and HeldTagLink's held test on a literal alias */
        $fetched = $this->runner->fetchAll(
            "SELECT m.id, m.connection_id, m.remote_key, c.type
               FROM tag_mappings m JOIN connections c ON c.id = m.connection_id
              WHERE m.enabled = 1
                AND m.direction IN ('outbound', 'bidirectional')
                AND " . HeldTagLink::isNotHeldSql('m') . "{$tagSql}
              ORDER BY m.id",
            $bindings,
            'pushing tag mappings',
            LogCategory::forClass(self::class),
        );
        if ($fetched->isFailure()) {
            return $fetched;
        }

        $mappings = [];
        foreach ($fetched->getValue() as $row) {
            $mappings[] = [
                'id' => RowCast::int($row['id'] ?? null),
                'connection_id' => RowCast::int($row['connection_id'] ?? null),
                'remote_key' => RowCast::string($row['remote_key'] ?? null),
                'media_server' => MediaServerService::tryFrom(RowCast::string($row['type'] ?? null)) !== null,
            ];
        }

        return Result::successWithArray($mappings);
    }

    /**
     * The pushes one mapping owes these titles.
     *
     * A queued row whose operation differs from what is owed now is replaced even when the
     * app already agrees, because draining it would undo the change just made here.
     *
     * @param array{id: int, connection_id: int, remote_key: string, media_server: bool} $mapping
     * @param list<string> $values
     * @param list<int> $mediaTitleIds
     * @return Result<list<array{mapping_id: int, media_title_id: int, operation: RemoteTagOperation}>>
     */
    private function owedRows(array $mapping, array $values, array $mediaTitleIds): Result
    {
        $allocator = new SqlPlaceholderAllocator();
        $holds = TitleTagMappingScopeSql::remoteHoldsTag('mt.id', $mapping['media_server'], $values, $allocator);
        $lacks = TitleTagMappingScopeSql::remoteLacksTag('mt.id', $mapping['media_server'], $values, $allocator);
        [$titleSql, $titleBindings] = self::inClause($mediaTitleIds, ':title');
        $owed = TitleTagMappingScopeSql::owedOperation('mt.id');

        /* sql-identifier: TitleTagMappingScopeSql builds its predicates from literal columns, over bound placeholder runs */
        $fetched = $this->runner->fetchAll(
            "SELECT m.id AS mapping_id, mt.id AS media_title_id, {$owed} AS operation
               FROM tag_mappings m
               JOIN media_titles mt ON mt.id IN {$titleSql}
              WHERE m.id = :mapping_id
                AND " . TitleTagMappingScopeSql::reachesTitle('mt.id') . '
                AND (' . TitleTagMappingScopeSql::owedChangesRemote('mt.id', $holds, $lacks) . "
                     OR EXISTS (SELECT 1 FROM tag_owed_pushes queued
                                 WHERE queued.mapping_id = m.id AND queued.media_title_id = mt.id
                                   AND queued.operation IS NOT {$owed}))",
            [':mapping_id' => [$mapping['id'], SQLITE3_INTEGER]] + $titleBindings + $holds->bindings + $lacks->bindings,
            'owed tag pushes',
            LogCategory::forClass(self::class),
        );
        if ($fetched->isFailure()) {
            return $fetched;
        }

        $rows = [];
        foreach ($fetched->getValue() as $row) {
            $operation = RemoteTagOperation::tryFrom(RowCast::string($row['operation'] ?? null));
            if ($operation === null) {
                continue;
            }
            $rows[] = [
                'mapping_id' => RowCast::int($row['mapping_id'] ?? null),
                'media_title_id' => RowCast::int($row['media_title_id'] ?? null),
                'operation' => $operation,
            ];
        }

        return Result::successWithArray($rows);
    }

    /**
     * @param list<int> $ids
     * @return array{0: string, 1: array<string, array{0: int, 1: int}>}
     */
    private static function inClause(array $ids, string $prefix): array
    {
        $placeholders = [];
        $bindings = [];
        foreach ($ids as $index => $id) {
            $placeholder = $prefix . $index;
            $placeholders[] = $placeholder;
            $bindings[$placeholder] = [$id, SQLITE3_INTEGER];
        }

        return ['(' . implode(', ', $placeholders) . ')', $bindings];
    }

    /**
     * @param list<int> $ids
     * @return list<int>
     */
    private static function positiveIds(array $ids): array
    {
        return array_values(array_unique(array_filter($ids, static fn(int $id): bool => $id > 0)));
    }
}
