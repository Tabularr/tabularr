<?php

declare(strict_types=1);

namespace App\MediaServer\Repositories;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Library\Identity\ChangedRows;
use App\Library\Identity\PeopleRepository;
use App\Library\Merge\MediaTitleOwedMergeRepository;
use App\MediaServer\MediaServerService;
use App\MediaServer\Support\MediaServerAnotherWork;
use App\MetadataProvider\MetadataProviderIdChanges;

/**
 * Judges whether each media server item matched another work and stores the answer in
 * `mediaserver_titles.matched_another_work`, see {@see MediaServerAnotherWork}. An item judged
 * so also loses its season and episode rows, because they carry the other work's names and
 * dates, and no reader of those rows knows which item wrote them. A title whose items of a
 * server that writes cast all matched another work loses that server's cast, and the people
 * only that cast named. An item of such a server newly judged so owes its title a metadata
 * provider fetch with credits, because the provider's stored answer asked for none while the
 * server's cast stood.
 *
 * An item newly judged so owes its title a merge after its data went, in the write that judges it,
 * because the title may hold an id or a name only that item gave, which a merge otherwise keeps.
 *
 * An item judged the same work again marks its server library as not seen in full, in the same
 * write, so the next plain sync walks the library and writes back the rows the verdict deleted.
 *
 * A write changes only a row whose answer changed, so judging a settled title costs reads.
 */
class MediaServerAnotherWorkRepository
{
    /** The roles a media server's cast fills, which a music tag's performer credit is not. */
    public const array CAST_ROLES = ['actor', 'director', 'writer', 'producer'];

    /** The columns a judging UPDATE returns for each row whose answer changed. */
    private const string RETURNED = 'media_title_id, service, matched_another_work, connection_id, remote_library_id';

    private readonly SqliteStatementRunner $sqliteStatementRunner;
    private readonly SqliteTransactionRunner $transactionRunner;

    public function __construct(
        MainDatabase        $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        LoggerInterface     $logger,
        private readonly PeopleRepository $people,
        private readonly MetadataProviderIdChanges $providerFetches,
        private readonly MediaTitleOwedMergeRepository $owedMerges,
    ) {
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $logger,
            SqliteRetryPolicy::defaultWrite(),
        );
        $this->transactionRunner = $sqliteRunnerFactory->createTransactionRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Judges the item a sync just wrote and returns whether it matched another work. Its
     * season and episode rows are left to {@see judgeTitles()}, which the merge after the
     * sync runs, because a walk writes them before the item's own row.
     *
     * @return Result<bool>
     */
    public function judgeItem(int $connectionId, string $remoteId): Result
    {
        $predicate = MediaServerAnotherWork::predicate('mediaserver_titles');
        $key = [':cid' => [$connectionId, SQLITE3_INTEGER], ':rid' => [$remoteId, SQLITE3_TEXT]];
        $judged = $this->transactionRunner->runSavepoint(function () use ($predicate, $key): Result {
            /* sql-identifier: the predicate is static SQL MediaServerAnotherWork builds over a literal alias */
            $judged = $this->sqliteStatementRunner->executeReturning(
                'UPDATE mediaserver_titles SET matched_another_work = ' . $predicate
                . ' WHERE connection_id = :cid AND remote_id = :rid AND matched_another_work <> ' . $predicate
                . ' RETURNING ' . self::RETURNED,
                $key,
                'judgeItem',
                LogCategory::forClass(self::class),
            );

            if ($judged->isFailure()) {
                return $judged;
            }
            $walks = $this->oweWalksOfWhatCameBack($judged->getValue());

            return $walks->isFailure() ? $walks : $this->oweWhatWentAside($judged->getValue());
        }, 'judgeItem');
        if ($judged->isFailure()) {
            return $judged;
        }
        $this->providerFetches->castLost(self::titlesSetAside($judged->getValue()));
        $flag = $this->sqliteStatementRunner->fetchScalarInt(
            'SELECT matched_another_work FROM mediaserver_titles WHERE connection_id = :cid AND remote_id = :rid',
            $key,
            'judgeItem read',
            LogCategory::forClass(self::class),
        );
        if ($flag->isFailure()) {
            return $flag;
        }

        return Result::successWithBool($flag->getValue() === 1);
    }

    /**
     * Judges every item of the titles again, since a media manager or a metadata provider may
     * have changed the references, and deletes the season and episode rows of each item that
     * matched another work, and the cast of a title no item of its server feeds. Returns how
     * many items changed their answer.
     *
     * An item's sub-rows are the rows of its connection and its server library under the same
     * title, unless another item of that connection and library feeds the title.
     *
     * @param list<int> $titleIds
     * @param ChangedRows|null $changes Takes the title of each item that changed its answer.
     * @return Result<int>
     */
    public function judgeTitles(array $titleIds, ?ChangedRows $changes = null): Result
    {
        $changed = 0;
        $setAside = [];
        foreach (array_chunk(array_values(array_unique($titleIds)), 500) as $chunk) {
            $judged = $this->transactionRunner->runSavepoint(fn(): Result => $this->judgeChunk($chunk), 'judgeTitles');
            if ($judged->isFailure()) {
                return $judged;
            }
            $changed += count($judged->getValue());
            foreach ($judged->getValue() as $row) {
                $changes?->title(RowCast::int($row['media_title_id'] ?? null));
            }
            array_push($setAside, ...self::titlesSetAside($judged->getValue()));
        }
        $this->providerFetches->castLost(array_values(array_unique($setAside)));

        return Result::successWithInt($changed);
    }

    /**
     * Judges one chunk of titles, deletes the sub-rows and the cast of the items judged another work,
     * and owes the merges of the titles whose items newly are, inside the caller's savepoint.
     *
     * @param list<int> $chunk
     * @return Result<list<array<string, mixed>>> The rows whose answer changed.
     */
    private function judgeChunk(array $chunk): Result
    {
        $in = SqlFragment::inList('media_title_id', $chunk, new SqlPlaceholderAllocator());
        $predicate = MediaServerAnotherWork::predicate('mediaserver_titles');
        /* sql-identifier: the predicate is static SQL MediaServerAnotherWork builds over a literal alias, the IN list a SqlFragment */
        $judged = $this->sqliteStatementRunner->executeReturning(
            'UPDATE mediaserver_titles SET matched_another_work = ' . $predicate
            . ' WHERE ' . $in->sql . ' AND matched_another_work <> ' . $predicate
            . ' RETURNING ' . self::RETURNED,
            $in->bindings,
            'judgeTitles',
            LogCategory::forClass(self::class),
        );
        if ($judged->isFailure()) {
            return $judged;
        }

        foreach (['mediaserver_entries' => 'media_entries', 'mediaserver_volumes' => 'media_volumes'] as $table => $canonical) {
            $rows = SqlFragment::inList('c.media_title_id', $chunk, new SqlPlaceholderAllocator());
            $foreignKey = $canonical === 'media_entries' ? 'media_entry_id' : 'media_volume_id';
            /* sql-identifier: the table and column names come from the literal map above, the condition is static SQL MediaServerAnotherWork builds over literal aliases, the IN list a SqlFragment */
            $deleted = $this->sqliteStatementRunner->execute(
                'DELETE FROM ' . $table . ' WHERE id IN (
                     SELECT s.id FROM ' . $table . ' s
                       JOIN ' . $canonical . ' c ON c.id = s.' . $foreignKey . '
                      WHERE ' . $rows->sql . '
                        AND ' . MediaServerAnotherWork::setsAside('c.media_title_id', 's.connection_id', 's.remote_library_id') . ')',
                $rows->bindings,
                'judgeTitles sub-rows',
                LogCategory::forClass(self::class),
            );
            if ($deleted->isFailure()) {
                return $deleted;
            }
        }

        $cleared = $this->clearCastNoItemFeeds($chunk);
        if ($cleared->isFailure()) {
            return $cleared;
        }
        $walks = $this->oweWalksOfWhatCameBack($judged->getValue());
        if ($walks->isFailure()) {
            return $walks;
        }
        $owed = $this->oweWhatWentAside($judged->getValue());

        return $owed->isFailure() ? $owed : $judged;
    }

    /**
     * Marks the server library of each item these judged rows turned back to the same work as not
     * seen in full, so the next plain sync walks it and writes the item's seasons and episodes again.
     *
     * It empties `last_walked_at`, which the freshness gate then reads as a library the app's scope
     * outgrew, and the incremental baseline, so the walk is a full one. The stamp trio stays, because
     * it still says when the server last scanned the library, which the follow-up reads compare a file
     * with. An item that names no library marks every library of its connection.
     *
     * @param list<array<string, mixed>> $rows
     * @return Result<int>
     */
    private function oweWalksOfWhatCameBack(array $rows): Result
    {
        $marked = 0;
        foreach ($rows as $row) {
            if (RowCast::int($row['matched_another_work'] ?? null) !== 0) {
                continue;
            }
            $libraryId = RowCast::nullableString($row['remote_library_id'] ?? null);
            $result = $this->sqliteStatementRunner->execute(
                "UPDATE mediaserver_libraries
                    SET last_walked_at = '', remote_saved_watermark = NULL, walked_entry_total = NULL
                  WHERE connection_id = :cid AND (:lid IS NULL OR remote_library_id = :lid) AND last_walked_at <> ''",
                [
                    ':cid' => [RowCast::int($row['connection_id'] ?? null), SQLITE3_INTEGER],
                    ':lid' => $libraryId === null || $libraryId === '' ? [null, SQLITE3_NULL] : [$libraryId, SQLITE3_TEXT],
                ],
                'judge owes a walk',
                LogCategory::forClass(self::class),
            );
            if ($result->isFailure()) {
                return $result;
            }
            $marked += $result->getValue();
        }

        return Result::successWithInt($marked);
    }

    /**
     * Owes a merge after data went to each title whose item these judged rows newly set aside.
     *
     * @param list<array<string, mixed>> $rows
     * @return Result<list<array<string, mixed>>> The rows.
     */
    private function oweWhatWentAside(array $rows): Result
    {
        $aside = [];
        foreach ($rows as $row) {
            if (RowCast::int($row['matched_another_work'] ?? null) === 1) {
                $aside[] = RowCast::int($row['media_title_id'] ?? null);
            }
        }
        $owed = $aside === [] ? null : $this->owedMerges->owe($aside);

        return $owed !== null && $owed->isFailure() ? $owed : Result::successWithArray($rows);
    }

    /**
     * The titles of the returned rows newly judged another work whose server writes cast.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<int>
     */
    private static function titlesSetAside(array $rows): array
    {
        $titleIds = [];
        foreach ($rows as $row) {
            $service = MediaServerService::tryFrom(RowCast::string($row['service'] ?? null));
            if (RowCast::int($row['matched_another_work'] ?? null) === 1 && $service?->writesCast() === true) {
                $titleIds[] = RowCast::int($row['media_title_id'] ?? null);
            }
        }

        return $titleIds;
    }

    /**
     * Deletes the cast a media server wrote for each title whose items of that server all
     * matched another work, as the sync clears it, and the people only that cast named. The
     * sync judges an item when it writes it, which in a first scan can be before the media
     * manager and the metadata providers write the ids that decide it. A metadata provider's
     * credits stay, and so do the credits another server wrote, because a title Plex and
     * Jellyfin both hold keeps Plex's cast when every Jellyfin item matched another work. A
     * credit that names no server goes only when no item of a server that writes cast still
     * feeds the title.
     *
     * @param list<int> $titleIds
     * @return Result<int>
     */
    private function clearCastNoItemFeeds(array $titleIds): Result
    {
        $deleted = 0;
        $castServices = implode(', ', array_map(
            static fn(MediaServerService $service): string => $service->sqlLiteral(),
            array_filter(MediaServerService::cases(), static fn(MediaServerService $service): bool => $service->writesCast()),
        ));
        foreach (MediaServerService::cases() as $service) {
            if (!$service->writesCast()) {
                continue;
            }
            $allocator = new SqlPlaceholderAllocator();
            $in = SqlFragment::inList('c.media_title_id', $titleIds, $allocator);
            $roles = SqlFragment::inList('c.role_kind', self::CAST_ROLES, $allocator);
            /* sql-identifier: the service is a literal from the catalog, the IN lists SqlFragments */
            $result = $this->sqliteStatementRunner->executeReturning(
                'DELETE FROM media_title_people WHERE id IN (
                     SELECT c.id FROM media_title_people c
                      WHERE ' . $in->sql . ' AND ' . $roles->sql . ' AND c.provider_connection_id IS NULL
                        AND (EXISTS (SELECT 1 FROM connections sc WHERE sc.id = c.server_connection_id AND sc.type = ' . $service->sqlLiteral() . ')
                             OR (c.server_connection_id IS NULL
                                 AND NOT EXISTS (SELECT 1 FROM mediaserver_titles o
                                                  WHERE o.media_title_id = c.media_title_id AND o.service IN (' . $castServices . ')
                                                    AND o.matched_another_work = 0)))
                        AND EXISTS (SELECT 1 FROM mediaserver_titles t
                                     WHERE t.media_title_id = c.media_title_id AND t.service = ' . $service->sqlLiteral() . '
                                       AND t.matched_another_work = 1)
                        AND NOT EXISTS (SELECT 1 FROM mediaserver_titles t
                                         WHERE t.media_title_id = c.media_title_id AND t.service = ' . $service->sqlLiteral() . '
                                           AND t.matched_another_work = 0)) RETURNING person_id',
                [...$in->bindings, ...$roles->bindings],
                'judgeTitles cast',
                LogCategory::forClass(self::class),
            );
            if ($result->isFailure()) {
                return $result;
            }
            $deleted += count($result->getValue());
            $people = $this->people->deleteUncreditedPeople(array_map(static fn(array $row): int => RowCast::int($row['person_id'] ?? null), $result->getValue()));
            if ($people->isFailure()) {
                return $people;
            }
        }

        return Result::successWithInt($deleted);
    }
}
