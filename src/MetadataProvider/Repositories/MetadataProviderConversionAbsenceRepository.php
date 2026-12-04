<?php

declare(strict_types=1);

namespace App\MetadataProvider\Repositories;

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
use App\Core\Utils\RowCast;

/**
 * `runtime.metadataprovider_conversion_absences`, each id a provider connection answered that it
 * holds no title under, keyed by
 * {@see \App\MetadataProvider\MetadataProviderAnchors::conversionKey()}: an id of another
 * scheme it could not convert, or one of its own ids a source names that it no longer holds.
 *
 * A pass reads a miss as the answer and sends no request, until the miss is older than the
 * refetch age and the id is asked again. A changed id is another key, so it is asked at once.
 * An id a connection answers for with a record loses its miss. Losing the table costs one request
 * per such id on the next pass, and until then an NFO file's id fills its title again.
 */
class MetadataProviderConversionAbsenceRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * The conversion keys a connection answered with no title at or after the instant.
     *
     * @return Result<list<string>>
     */
    public function missesSince(int $connectionId, string $instant): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT conversion_key FROM "runtime"."metadataprovider_conversion_absences"
              WHERE connection_id = :connection_id AND asked_at >= :instant',
            [':connection_id' => [$connectionId, SQLITE3_INTEGER], ':instant' => [$instant, SQLITE3_TEXT]],
            'metadata provider conversion absences',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(
            array_map(static fn(array $row): string => RowCast::string($row['conversion_key'] ?? null), $rows->getValue()),
            'Conversion absences read.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Which of the keys a connection answered with no title at or after the instant.
     *
     * @param list<string> $keys
     * @return Result<array<string, true>>
     */
    public function missesAmong(int $connectionId, array $keys, string $instant): Result
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($keys)), 400) as $chunk) {
            $in = SqlFragment::inList('conversion_key', $chunk, new SqlPlaceholderAllocator());
            $rows = $this->runner->fetchAll(
                'SELECT conversion_key FROM "runtime"."metadataprovider_conversion_absences"
                  WHERE connection_id = :connection_id AND asked_at >= :instant AND ' . $in->sql,
                [':connection_id' => [$connectionId, SQLITE3_INTEGER], ':instant' => [$instant, SQLITE3_TEXT], ...$in->bindings],
                'metadata provider conversion absences among keys',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $out[RowCast::string($row['conversion_key'] ?? null)] = true;
            }
        }

        return Result::successWithArray($out, 'Conversion absences read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Which of the keys a connection of the type answered with no title, each with when it was
     * last asked.
     *
     * @param list<string> $keys
     * @return Result<array<string, string>> the time it was asked, by key
     */
    public function missesOfType(string $type, array $keys): Result
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($keys)), 400) as $chunk) {
            $in = SqlFragment::inList('m.conversion_key', $chunk, new SqlPlaceholderAllocator());
            $rows = $this->runner->fetchAll(
                'SELECT m.conversion_key, MAX(m.asked_at) AS asked_at FROM connections c
                   CROSS JOIN "runtime"."metadataprovider_conversion_absences" m ON m.connection_id = c.id
                  WHERE c.type = :type AND c.deleted_at IS NULL AND ' . $in->sql . '
                  GROUP BY m.conversion_key',
                [':type' => [$type, SQLITE3_TEXT], ...$in->bindings],
                'metadata provider conversion absences of a type',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $out[RowCast::string($row['conversion_key'] ?? null)] = RowCast::string($row['asked_at'] ?? null);
            }
        }

        return Result::successWithArray($out, 'Conversion absences read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The keys a connection last answered with no title before the instant.
     *
     * @return Result<list<string>>
     */
    public function missesBefore(int $connectionId, string $instant): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT conversion_key FROM "runtime"."metadataprovider_conversion_absences"
              WHERE connection_id = :connection_id AND asked_at < :instant',
            [':connection_id' => [$connectionId, SQLITE3_INTEGER], ':instant' => [$instant, SQLITE3_TEXT]],
            'old metadata provider conversion absences',
            LogCategory::forClass(self::class),
        );

        return $rows->isFailure()
            ? $rows
            : Result::successWithArray(
                array_map(static fn(array $row): string => RowCast::string($row['conversion_key'] ?? null), $rows->getValue()),
                'Conversion absences read.',
                LogLevel::Debug,
            )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Deletes the misses of keys a connection now answers for with a record.
     *
     * @param list<string> $keys
     * @return Result<null>
     */
    public function forget(int $connectionId, array $keys): Result
    {
        foreach (array_chunk(array_values(array_unique($keys)), 400) as $chunk) {
            $in = SqlFragment::inList('conversion_key', $chunk, new SqlPlaceholderAllocator());
            $deleted = $this->runner->execute(
                'DELETE FROM "runtime"."metadataprovider_conversion_absences" WHERE connection_id = :connection_id AND ' . $in->sql,
                [':connection_id' => [$connectionId, SQLITE3_INTEGER], ...$in->bindings],
                'forget metadata provider conversion absences',
                LogCategory::forClass(self::class),
            );
            if ($deleted->isFailure()) {
                return $deleted;
            }
        }

        /** @var Result<null> */
        return Result::success('Conversion absences forgotten.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Records that a connection holds no title under each of these conversion keys, as of now.
     *
     * @param list<string> $keys
     * @return Result<null>
     */
    public function record(int $connectionId, array $keys): Result
    {
        $now = DbClock::now();
        foreach (array_chunk(array_values(array_unique($keys)), 400) as $chunk) {
            $values = [];
            $bindings = [':connection_id' => [$connectionId, SQLITE3_INTEGER], ':asked_at' => [$now, SQLITE3_TEXT]];
            foreach ($chunk as $index => $key) {
                $values[] = '(:connection_id, :k' . $index . ', :asked_at)';
                $bindings[':k' . $index] = [$key, SQLITE3_TEXT];
            }
            $written = $this->runner->execute(
                /* sql-identifier: the VALUES list is placeholders built above */
                'INSERT OR REPLACE INTO "runtime"."metadataprovider_conversion_absences" (connection_id, conversion_key, asked_at) VALUES ' . implode(', ', $values),
                $bindings,
                'record metadata provider conversion absences',
                LogCategory::forClass(self::class),
            );
            if ($written->isFailure()) {
                return $written;
            }
        }

        /** @var Result<null> */
        return Result::success('Conversion absences recorded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Deletes every miss asked before the instant, which no pass reads any more.
     *
     * @return Result<int>
     */
    public function deleteAskedBefore(string $instant): Result
    {
        return $this->runner->execute(
            'DELETE FROM "runtime"."metadataprovider_conversion_absences" WHERE asked_at < :instant',
            [':instant' => [$instant, SQLITE3_TEXT]],
            'delete old metadata provider conversion absences',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Deletes every miss of a connection, as removing it does.
     *
     * @return Result<int>
     */
    public function purgeConnection(int $connectionId): Result
    {
        return $this->runner->execute(
            'DELETE FROM "runtime"."metadataprovider_conversion_absences" WHERE connection_id = :connection_id',
            [':connection_id' => [$connectionId, SQLITE3_INTEGER]],
            'purge metadata provider conversion absences',
            LogCategory::forClass(self::class),
        );
    }
}
