<?php

declare(strict_types=1);

namespace App\MetadataProvider\Repositories;

use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\DueTime;
use App\Core\Utils\RowCast;

/**
 * `runtime.metadataprovider_owed_fetches`, the titles each metadata provider connection still
 * owes an answer.
 *
 * The canonical merge writes a row per usable connection when a title's tvdb, tmdb or imdb id
 * changes. A provider pass writes one for each title it found before it asks the provider, so a
 * pass that dies leaves the rest owed. The connection's next pass that covers a title works its
 * due row and deletes the row of every title it answered for, so each row retires itself.
 *
 * A row owed with credits makes the next pass fetch the title even when its stored answer is
 * current, because the title lost the cast that kept that answer from asking for credits.
 *
 * A fetch the provider answers with a failure, such as a 5xx or a body the adapter cannot read,
 * holds the row back for {@see SettingsRegistry::METADATA_PROVIDER_OWED_FETCH_RETRY_HOURS},
 * four times longer after each further failure, and the failure that reaches
 * {@see SettingsRegistry::METADATA_PROVIDER_OWED_FETCH_FAILURE_LIMIT} settles the row. The failed
 * `metadataprovider_titles` row then records the title for Scan & Update.
 */
class MetadataProviderOwedFetchRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Records that each of these connections owes these titles an answer, with credits when
     * `$credits` is true. A title already owed keeps its place in the queue, keeps a credits
     * flag it holds, and starts its failure count again, because a new reason to ask is a new
     * question.
     *
     * @param list<int> $connectionIds
     * @param list<int> $titleIds
     * @return Result<null>
     */
    public function owe(array $connectionIds, array $titleIds, bool $credits = false): Result
    {
        return $this->insert($connectionIds, $titleIds, $credits, 'DO UPDATE SET failures = 0, next_try_at = NULL, credits = max(credits, excluded.credits)');
    }

    /**
     * Owes the connection every movie and series title it holds no answer for, in one statement,
     * when the connection was turned on or added. A title the connection already owes keeps its
     * place, its failures, and its wait. The next pass that covers a title works its row, so the
     * next plain scan asks the provider about every title it never answered, and searches by
     * name for those no source names. See docs/LIBRARY_SCAN_CONTRACT.md "A metadata provider
     * turned on after a scan".
     *
     * @return Result<int> How many titles the connection newly owes.
     */
    public function oweUnanswered(int $connectionId): Result
    {
        $kinds = SqlFragment::inList('t.kind', [MediaKind::Movie->titleKind(), MediaKind::Series->titleKind()], new SqlPlaceholderAllocator());

        return $this->runner->execute(
            'INSERT INTO "runtime"."metadataprovider_owed_fetches" (connection_id, media_title_id, owed_at, credits)
             SELECT :connection_id, t.id, :owed_at, 0 FROM media_titles t
              WHERE ' . $kinds->sql . '
                AND NOT EXISTS (SELECT 1 FROM metadataprovider_titles m WHERE m.media_title_id = t.id AND m.connection_id = :connection_id)
             ON CONFLICT(connection_id, media_title_id) DO NOTHING',
            [':connection_id' => [$connectionId, SQLITE3_INTEGER], ':owed_at' => [DbClock::now(), SQLITE3_TEXT], ...$kinds->bindings],
            'owe a turned-on metadata provider its unanswered titles',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Owes the connection these titles unless it owes them already, so a title whose fetch failed
     * in a way that passes is asked again by a later scan that covers it. A title already owed keeps
     * its failure count and its wait, which {@see fail()} keeps.
     *
     * @param list<int> $titleIds
     * @return Result<null>
     */
    public function keepOwed(int $connectionId, array $titleIds): Result
    {
        return $this->insert([$connectionId], $titleIds, false, 'DO NOTHING');
    }

    /**
     * @param list<int> $connectionIds
     * @param list<int> $titleIds
     * @param 'DO NOTHING'|'DO UPDATE SET failures = 0, next_try_at = NULL, credits = max(credits, excluded.credits)' $onConflict
     * @return Result<null>
     */
    private function insert(array $connectionIds, array $titleIds, bool $credits, string $onConflict): Result
    {
        $now = DbClock::now();
        $titleIds = array_values(array_unique(array_filter($titleIds, static fn(int $id): bool => $id > 0)));
        foreach (array_values(array_unique(array_filter($connectionIds, static fn(int $id): bool => $id > 0))) as $connectionId) {
            foreach (array_chunk($titleIds, 400) as $chunk) {
                $values = [];
                $bindings = [
                    ':connection_id' => [$connectionId, SQLITE3_INTEGER],
                    ':owed_at'       => [$now, SQLITE3_TEXT],
                    ':credits'       => [$credits ? 1 : 0, SQLITE3_INTEGER],
                ];
                foreach ($chunk as $index => $titleId) {
                    $values[] = '(:connection_id, :t' . $index . ', :owed_at, :credits)';
                    $bindings[':t' . $index] = [$titleId, SQLITE3_INTEGER];
                }
                $written = $this->runner->execute(
                    /* sql-identifier: the VALUES list is placeholders built above */
                    'INSERT INTO "runtime"."metadataprovider_owed_fetches" (connection_id, media_title_id, owed_at, credits) VALUES '
                    . implode(', ', $values) . ' ON CONFLICT(connection_id, media_title_id) ' . $onConflict,
                    $bindings,
                    'owe metadata provider fetches',
                    LogCategory::forClass(self::class),
                );
                if ($written->isFailure()) {
                    return $written;
                }
            }
        }

        /** @var Result<null> */
        return Result::success('Owed fetches recorded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The titles the connection owes an answer whose next try is due, oldest first, each with
     * whether its fetch asks for credits.
     *
     * @return Result<array<int, bool>>
     */
    public function owed(int $connectionId, ?string $now = null): Result
    {
        $rows = $this->runner->fetchAll(
            /* bulk-read-allow: two ints per owed title, at most one per movie and series title, 47,000 on the reference library */
            'SELECT media_title_id, credits FROM "runtime"."metadataprovider_owed_fetches"
              WHERE connection_id = :connection_id AND (next_try_at IS NULL OR ' . DueTime::condition('next_try_at', ':now', self::longestWaitSeconds())->sql . ')
              ORDER BY owed_at, media_title_id',
            [':connection_id' => [$connectionId, SQLITE3_INTEGER], ':now' => [$now ?? DbClock::now(), SQLITE3_TEXT]],
            'owed metadata provider fetches',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $owed = [];
        foreach ($rows->getValue() as $row) {
            $owed[RowCast::int($row['media_title_id'] ?? null)] = RowCast::int($row['credits'] ?? null) === 1;
        }

        return Result::successWithArray($owed, 'Owed fetches read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Counts a failure the provider answered for each of these titles, holds each row back until
     * its next try, and settles the rows whose count reached the limit. Returns how many settled.
     *
     * @param list<int> $titleIds
     * @return Result<int>
     */
    public function fail(int $connectionId, array $titleIds, ?string $now = null): Result
    {
        $now ??= DbClock::now();
        $settled = 0;
        foreach (array_chunk(array_values(array_unique($titleIds)), 500) as $chunk) {
            $in = SqlFragment::inList('media_title_id', $chunk, new SqlPlaceholderAllocator());
            $bindings = [':connection_id' => [$connectionId, SQLITE3_INTEGER], ...$in->bindings];
            $counted = $this->runner->execute(
                'UPDATE "runtime"."metadataprovider_owed_fetches"
                    SET failures = failures + 1,
                        next_try_at = datetime(:now, (:retry_hours << (2 * min(failures, 8))) || :hours)
                  WHERE connection_id = :connection_id AND ' . $in->sql,
                [...$bindings, ':now' => [$now, SQLITE3_TEXT], ':retry_hours' => [SettingsRegistry::METADATA_PROVIDER_OWED_FETCH_RETRY_HOURS, SQLITE3_INTEGER], ':hours' => [' hours', SQLITE3_TEXT]],
                'count failed metadata provider fetches',
                LogCategory::forClass(self::class),
            );
            if ($counted->isFailure()) {
                return $counted;
            }
            $deleted = $this->runner->execute(
                'DELETE FROM "runtime"."metadataprovider_owed_fetches"
                  WHERE connection_id = :connection_id AND failures >= :limit AND ' . $in->sql,
                [...$bindings, ':limit' => [SettingsRegistry::METADATA_PROVIDER_OWED_FETCH_FAILURE_LIMIT, SQLITE3_INTEGER]],
                'settle repeatedly failed metadata provider fetches',
                LogCategory::forClass(self::class),
            );
            if ($deleted->isFailure()) {
                return $deleted;
            }
            $settled += $deleted->getValue();
        }

        return Result::successWithInt($settled, 'Failed fetches counted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Moves the connection's rows of these titles to the back of the owed list, with their failure
     * counts and waits kept, for a title a pass that takes only a share of the list worked and left
     * owed. The list is worked oldest first, so the next share starts with the titles behind them.
     * A row the pass settled is gone already and moves nowhere.
     *
     * @param list<int> $titleIds
     * @return Result<null>
     */
    public function requeue(int $connectionId, array $titleIds, ?string $now = null): Result
    {
        $now ??= DbClock::now();
        foreach (array_chunk(array_values(array_unique($titleIds)), 500) as $chunk) {
            $in = SqlFragment::inList('media_title_id', $chunk, new SqlPlaceholderAllocator());
            $moved = $this->runner->execute(
                'UPDATE "runtime"."metadataprovider_owed_fetches" SET owed_at = :now WHERE connection_id = :connection_id AND ' . $in->sql,
                [':connection_id' => [$connectionId, SQLITE3_INTEGER], ':now' => [$now, SQLITE3_TEXT], ...$in->bindings],
                'requeue metadata provider fetches',
                LogCategory::forClass(self::class),
            );
            if ($moved->isFailure()) {
                return $moved;
            }
        }

        /** @var Result<null> */
        return Result::success('Owed fetches moved to the back of the list.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Deletes the connection's rows of titles it answered for.
     *
     * @param list<int> $titleIds
     * @return Result<null>
     */
    public function settle(int $connectionId, array $titleIds): Result
    {
        foreach (array_chunk(array_values(array_unique($titleIds)), 500) as $chunk) {
            $in = SqlFragment::inList('media_title_id', $chunk, new SqlPlaceholderAllocator());
            $deleted = $this->runner->execute(
                'DELETE FROM "runtime"."metadataprovider_owed_fetches" WHERE connection_id = :connection_id AND ' . $in->sql,
                [':connection_id' => [$connectionId, SQLITE3_INTEGER], ...$in->bindings],
                'settle metadata provider fetches',
                LogCategory::forClass(self::class),
            );
            if ($deleted->isFailure()) {
                return $deleted;
            }
        }

        /** @var Result<null> */
        return Result::success('Owed fetches settled.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Deletes every owed fetch of the connection, which its type change leaves nobody to ask for,
     * because the connection of the new type owes the fetches its own scans find.
     *
     * @return Result<null>
     */
    public function purgeConnection(int $connectionId): Result
    {
        $deleted = $this->runner->execute(
            'DELETE FROM "runtime"."metadataprovider_owed_fetches" WHERE connection_id = :connection_id',
            [':connection_id' => [$connectionId, SQLITE3_INTEGER]],
            'purge a connection\'s owed metadata provider fetches',
            LogCategory::forClass(self::class),
        );

        /** @var Result<null> */
        return $deleted->isFailure() ? $deleted : Result::success('Owed fetches purged.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The longest wait {@see fail()} sets: the one after the last failure before the limit, as
     * its doubling shifts it. A metadata provider's episode orders wait the same.
     */
    public static function longestWaitSeconds(): int
    {
        return (SettingsRegistry::METADATA_PROVIDER_OWED_FETCH_RETRY_HOURS << (2 * min(SettingsRegistry::METADATA_PROVIDER_OWED_FETCH_FAILURE_LIMIT - 1, 8))) * 3600;
    }
}
