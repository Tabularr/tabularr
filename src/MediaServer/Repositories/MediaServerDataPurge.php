<?php

declare(strict_types=1);

namespace App\MediaServer\Repositories;

use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionDataCount;
use App\Connections\Registry\ConnectionDataCounter;
use App\Connections\Registry\ConnectionDataKind;
use App\Connections\Registry\ConnectionDataPurge;
use App\Connections\Registry\ConnectionRows;
use App\Connections\Registry\MissingConnectionSql;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Library\Identity\PeopleRepository;
use App\Library\Merge\MediaTitleOwedMergeRepository;
use App\MediaServer\MediaServerService;
use App\MetadataProvider\MetadataProviderIdChanges;

/**
 * Deletes everything a media server connection stored: its satellite rows, the records of what
 * was read from it, and the cast a server that writes one gave the titles no other connection
 * of its service holds.
 *
 * A server's cast is the credits in {@see MediaServerAnotherWorkRepository::CAST_ROLES} with no
 * provider connection that a connection of the server's type wrote, which `server_connection_id`
 * names: a metadata provider's credit names its connection, and a file's tags credit performers.
 * A credit that names no server, which an older sync wrote, counts as the server's only while no
 * item of another server that writes cast feeds its title, so clearing a Jellyfin never takes the
 * cast a Plex wrote. Each title that loses a row is owed a merge, and one that loses its cast a
 * metadata provider fetch with credits.
 */
final class MediaServerDataPurge implements ConnectionDataPurge
{
    /** What a person would miss, and the query that counts it. */
    private const array COUNTS = [
        [ConnectionDataKind::Titles, 'SELECT COUNT(*) AS row_count FROM mediaserver_titles WHERE connection_id = :connection_id'],
        [ConnectionDataKind::Episodes, 'SELECT COUNT(*) AS row_count FROM mediaserver_entries WHERE connection_id = :connection_id'],
        [ConnectionDataKind::Files, 'SELECT COUNT(*) AS row_count FROM mediaserver_files WHERE connection_id = :connection_id'],
        [ConnectionDataKind::Labels, 'SELECT COUNT(*) AS row_count FROM mediaserver_labels WHERE connection_id = :connection_id'],
        [ConnectionDataKind::Collections, 'SELECT COUNT(*) AS row_count FROM mediaserver_collections WHERE connection_id = :connection_id'],
    ];

    /** The records of what was read from the connection, so it is read again from the start. */
    private const array READ_RECORDS = [
        'DELETE FROM mediaserver_libraries WHERE connection_id = :connection_id',
        "DELETE FROM scan_owed_work_items WHERE reason IN ('media-server-read', 'media-server-unanswered') AND source = CAST(:connection_id AS TEXT)",
        'DELETE FROM "runtime"."mediaserver_title_absences" WHERE connection_id = :connection_id',
        'DELETE FROM "runtime"."mediaserver_library_fills" WHERE connection_id = :connection_id',
        'DELETE FROM "runtime"."mediaserver_library_fill_tries" WHERE connection_id = :connection_id',
        'DELETE FROM "runtime"."mediaserver_unmatched_syncs"
          WHERE connection_config_key = (SELECT config_key FROM connections WHERE id = :connection_id)',
    ];

    public function __construct(
        private readonly ConnectionRows $rows,
        private readonly MediaTitleOwedMergeRepository $owedMerges,
        private readonly PeopleRepository $people,
        private readonly MetadataProviderIdChanges $providerFetches,
    ) {}

    public function clear(int $connectionId): \Generator
    {
        $service = $this->castService($connectionId);
        if ($service->isFailure()) {
            yield Result::databaseFailure($service->getMessage())->withCategory(LogCategory::forClass(self::class));

            return;
        }
        $castService = $service->getValue();

        yield from $this->rows->delete('mediaserver_titles', $connectionId, SettingsRegistry::CONNECTION_CLEAR_TITLE_CHUNK, function (array $ids) use ($connectionId, $castService): Result {
            $titles = $this->owe('SELECT DISTINCT media_title_id FROM mediaserver_titles WHERE ', 'id', $ids);
            if ($titles->isFailure() || $castService === null) {
                return $titles;
            }

            return $this->clearCast($connectionId, $castService, $titles->getValue());
        });
        yield from $this->rows->delete('mediaserver_volumes', $connectionId, SettingsRegistry::CONNECTION_CLEAR_ROW_CHUNK, fn(array $ids): Result
            => $this->owe('SELECT DISTINCT v.media_title_id FROM mediaserver_volumes s JOIN media_volumes v ON v.id = s.media_volume_id WHERE ', 's.id', $ids));
        yield from $this->rows->delete('mediaserver_entries', $connectionId, SettingsRegistry::CONNECTION_CLEAR_ROW_CHUNK, fn(array $ids): Result
            => $this->owe('SELECT DISTINCT e.media_title_id FROM mediaserver_entries s JOIN media_entries e ON e.id = s.media_entry_id WHERE ', 's.id', $ids));
        yield from $this->rows->delete('mediaserver_files', $connectionId, SettingsRegistry::CONNECTION_CLEAR_ROW_CHUNK);
        yield from $this->rows->delete('mediaserver_labels', $connectionId, SettingsRegistry::CONNECTION_CLEAR_ROW_CHUNK);
        yield from $this->rows->delete('mediaserver_collections', $connectionId, SettingsRegistry::CONNECTION_CLEAR_ROW_CHUNK);
        if ($castService !== null) {
            yield from $this->clearUnheldCast($connectionId, $castService);
        }
        yield $this->rows->execute($connectionId, self::READ_RECORDS);
    }

    public function countData(int $connectionId): Result
    {
        $counted = ConnectionDataCounter::count($this->rows->runner(), $connectionId, self::COUNTS, LogCategory::forClass(self::class));
        $service = $this->castService($connectionId);
        if ($counted->isFailure() || $service->isFailure()) {
            return $counted->isFailure() ? $counted : Result::databaseFailure($service->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        if ($service->getValue() === null) {
            return $counted;
        }
        $cast = $this->castSelection($connectionId, $service->getValue());
        /* sql-identifier: castSelection() returns literal SQL around bound placeholder runs */
        $row = $this->rows->runner()->fetchOne('SELECT COUNT(*) AS row_count ' . $cast->sql, $cast->bindings, 'count connection cast', LogCategory::forClass(self::class));
        if ($row->isFailure()) {
            return $row;
        }
        $found = $row->getValue();

        return Result::successWithArray(
            [...$counted->getValue(), new ConnectionDataCount(ConnectionDataKind::Credits, RowCast::int($found['row_count'] ?? null))],
            'Connection data counted.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The service that stored the connection's data when its sync writes a title's cast, else null.
     *
     * @return Result<MediaServerService|null>
     */
    private function castService(int $connectionId): Result
    {
        $row = $this->rows->runner()->fetchOne(
            'SELECT COALESCE((SELECT service FROM connection_data_clears WHERE connection_id = connections.id), type) AS type
               FROM connections WHERE id = :connection_id',
            [':connection_id' => [$connectionId, SQLITE3_INTEGER]],
            'connection service',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $found = $row->getValue();
        $service = MediaServerService::tryFrom(RowCast::string($found['type'] ?? null));

        return Result::successWithNullableObject($service?->writesCast() === true ? $service : null, MediaServerService::class, 'Service read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Owes a merge of each title the rows belong to.
     *
     * @param list<int> $ids
     * @return Result<list<int>> the titles
     */
    private function owe(string $select, string $column, array $ids): Result
    {
        $in = SqlFragment::inList($column, $ids, new SqlPlaceholderAllocator());
        /* sql-identifier: $select and $column are literals of clear() */
        $titles = $this->rows->runner()->fetchColumnList($select . $in->sql, $in->bindings, 'titles losing a source', LogCategory::forClass(self::class));
        if ($titles->isFailure()) {
            return $titles;
        }
        $titleIds = array_map(RowCast::int(...), $titles->getValue());
        $owed = $this->owedMerges->owe($titleIds);
        if ($owed->isFailure()) {
            return $owed;
        }

        return Result::successWithArray($titleIds, 'Merges owed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Deletes the service's cast of the titles no other connection of it holds, and the people
     * only that cast named.
     *
     * @param list<int> $titleIds
     * @return Result<null>
     */
    private function clearCast(int $connectionId, MediaServerService $service, array $titleIds): Result
    {
        $cast = $this->castSelection($connectionId, $service, $titleIds);

        return $this->deleteCast($cast);
    }

    /**
     * Deletes the cast of titles no row of the service names any more, once no other connection
     * of the service is left that could have written it. A connection that left the service
     * lost its rows at once, so beside another one it clears the titles that owe a merge.
     *
     * @return \Generator<int, Result<int>>
     */
    private function clearUnheldCast(int $connectionId, MediaServerService $service): \Generator
    {
        /* sql-identifier: MissingConnectionSql returns literals */
        $others = $this->rows->runner()->exists(
            'SELECT 1 FROM connections WHERE type = :service AND id <> :connection_id AND ' . MissingConnectionSql::keepsData('connections'),
            [':service' => [$service->value, SQLITE3_TEXT], ':connection_id' => [$connectionId, SQLITE3_INTEGER]],
            'another connection that writes cast',
        );
        if ($others->isFailure()) {
            yield Result::databaseFailure($others->getMessage())->withCategory(LogCategory::forClass(self::class));

            return;
        }
        $current = $this->rows->runner()->exists(
            'SELECT 1 FROM connections WHERE id = :connection_id AND type = :service',
            [':service' => [$service->value, SQLITE3_TEXT], ':connection_id' => [$connectionId, SQLITE3_INTEGER]],
            'connection still of the service',
        );
        if ($current->isFailure()) {
            yield Result::databaseFailure($current->getMessage())->withCategory(LogCategory::forClass(self::class));

            return;
        }
        if ($others->getValue() && $current->getValue()) {
            return;
        }
        $owedOnly = $others->getValue() ? " AND EXISTS (SELECT 1 FROM scan_owed_work_items o WHERE o.reason = 'title-merge' AND o.subject_id = c.media_title_id)" : '';
        while (true) {
            $allocator = new SqlPlaceholderAllocator();
            $roles = SqlFragment::inList('c.role_kind', MediaServerAnotherWorkRepository::CAST_ROLES, $allocator);
            /* sql-identifier: $owedOnly and serviceCredit() are literals */
            $titles = $this->rows->runner()->fetchColumnList(
                'SELECT DISTINCT c.media_title_id FROM media_title_people c
                  WHERE c.provider_connection_id IS NULL AND ' . $roles->sql . ' AND ' . self::serviceCredit(sweep: true) . '
                    AND NOT EXISTS (SELECT 1 FROM mediaserver_titles t WHERE t.media_title_id = c.media_title_id AND t.service = :service)' . $owedOnly . '
                  LIMIT ' . SettingsRegistry::CONNECTION_CLEAR_TITLE_CHUNK,
                [...$roles->bindings, ':service' => [$service->value, SQLITE3_TEXT], ':connection_id' => [$connectionId, SQLITE3_INTEGER]],
                'titles with cast no row names',
                LogCategory::forClass(self::class),
            );
            if ($titles->isFailure()) {
                yield $titles;

                return;
            }
            $titleIds = array_map(RowCast::int(...), $titles->getValue());
            if ($titleIds === []) {
                return;
            }
            $deleted = $this->rows->inTransaction(fn(): Result => $this->clearCast($connectionId, $service, $titleIds));
            if ($deleted->isFailure()) {
                yield Result::databaseFailure($deleted->getMessage())->withCategory(LogCategory::forClass(self::class));

                return;
            }
            yield Result::successWithInt(count($titleIds), 'Cast cleared.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
    }

    /** @return Result<null> */
    private function deleteCast(SqlFragment $cast): Result
    {
        /* sql-identifier: castSelection() returns literal SQL around bound placeholder runs */
        $deleted = $this->rows->runner()->executeReturning(
            'DELETE FROM media_title_people WHERE id IN (SELECT c.id ' . $cast->sql . ') RETURNING person_id, media_title_id',
            $cast->bindings,
            'clear connection cast',
            LogCategory::forClass(self::class),
        );
        if ($deleted->isFailure()) {
            return $deleted;
        }
        $personIds = array_map(static fn(array $row): int => RowCast::int($row['person_id'] ?? null), $deleted->getValue());
        $titleIds = array_map(static fn(array $row): int => RowCast::int($row['media_title_id'] ?? null), $deleted->getValue());
        $people = $this->people->deleteUncreditedPeople($personIds);
        if ($people->isFailure()) {
            return $people;
        }
        $this->providerFetches->castLost(array_values(array_unique($titleIds)));

        /** @var Result<null> */
        return Result::success('Cast cleared.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether the credit `c` is the service's: one the cleared connection or another connection
     * of `:service` wrote, or one that names no server. A credit that names no server counts on a
     * title the connection held while no item of another server that writes cast feeds the title,
     * and in the sweep of titles no row names while no connection of another such server keeps its
     * data, because nothing then tells whose it is. It reads `:service` and `:connection_id`.
     */
    private static function serviceCredit(bool $sweep = false): string
    {
        $others = implode(', ', array_map(
            static fn(MediaServerService $service): string => $service->sqlLiteral(),
            array_filter(MediaServerService::cases(), static fn(MediaServerService $service): bool => $service->writesCast()),
        ));
        $unnamed = $sweep
            ? 'NOT EXISTS (SELECT 1 FROM connections oc WHERE oc.id <> :connection_id AND oc.type IN (' . $others . ') AND oc.type <> :service AND ' . MissingConnectionSql::keepsData('oc') . ')'
            : 'NOT EXISTS (SELECT 1 FROM mediaserver_titles o WHERE o.media_title_id = c.media_title_id AND o.service IN (' . $others . ')
                                        AND o.service <> :service AND o.matched_another_work = 0)';

        return '(c.server_connection_id = :connection_id
                 OR EXISTS (SELECT 1 FROM connections sc WHERE sc.id = c.server_connection_id AND sc.type = :service)
                 OR (c.server_connection_id IS NULL AND ' . $unnamed . '))';
    }

    /**
     * The service's credits, as `c`, of the given titles or of every title the connection holds,
     * leaving out each title another connection of the service holds as its own work, which is
     * a live one or one missing from config.json, whose data stays.
     *
     * @param list<int>|null $titleIds
     */
    private function castSelection(int $connectionId, MediaServerService $service, ?array $titleIds = null): SqlFragment
    {
        $allocator = new SqlPlaceholderAllocator();
        $roles = SqlFragment::inList('c.role_kind', MediaServerAnotherWorkRepository::CAST_ROLES, $allocator);
        $titles = $titleIds === null
            ? new SqlFragment('own.connection_id = :connection_id')
            : SqlFragment::inList('own.media_title_id', $titleIds, $allocator);
        $heldElsewhere = 'SELECT 1 FROM mediaserver_titles other JOIN connections live ON live.id = other.connection_id AND ' . MissingConnectionSql::keepsData('live') . '
                     WHERE other.media_title_id = own.media_title_id AND other.service = :service AND other.connection_id <> :connection_id
                       AND other.matched_another_work = 0';

        // CROSS JOIN pins the titles first, 1.5 s on a large library against 3 s driven from the credits.
        return new SqlFragment(
            'FROM (SELECT DISTINCT own.media_title_id FROM ' . ($titleIds === null ? 'mediaserver_titles own' : '(SELECT id AS media_title_id FROM media_titles) own')
            . ' WHERE ' . $titles->sql . ' AND NOT EXISTS (' . $heldElsewhere . ')) held
               CROSS JOIN media_title_people c ON c.media_title_id = held.media_title_id
              WHERE ' . $roles->sql . ' AND c.provider_connection_id IS NULL AND ' . self::serviceCredit(),
            [
                ...$titles->bindings,
                ...$roles->bindings,
                ':service' => [$service->value, SQLITE3_TEXT],
                ':connection_id' => [$connectionId, SQLITE3_INTEGER],
            ],
        );
    }
}
