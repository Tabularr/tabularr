<?php

declare(strict_types=1);

namespace App\Library\Statistics;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Libraries\FolderGroupCountCacheRepository;

/**
 * Read-through cache for {@see LibraryTotals}, the counts a dashboard asks for every minute.
 *
 * Summing the size of 138,000 live files costs about 40 ms, so the totals are kept in the one row
 * of `cache_library_totals` under the {@see FolderGroupCountCacheRepository::stamp()} read
 * before they were counted. A `media_files` row is write-once, so a file whose size changes
 * gets a new row, which raises the stamp, and a removed file raises its library's
 * generation. A title outlives its files until a purge, so the stored title count is also
 * compared with a live `COUNT(*)` of `media_titles`, which costs about 0.01 ms. A read costs
 * the stamp, that count and one row. A stamp or a count that moved recounts and overwrites.
 *
 * The DDL lives in {@see \App\Core\Database\Schema\CacheSchema}.
 */
class LibraryTotalsCache
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly FolderGroupCountCacheRepository $stamps,
        private readonly ResultHandler $resultHandler,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger);
    }

    /**
     * The totals as they stand, from the stored row while its stamp still matches.
     *
     * @return Result<LibraryTotals>
     */
    public function read(): Result
    {
        $stamp = $this->stamps->stamp([]);
        if ($stamp->isFailure()) {
            return $stamp;
        }

        $liveTitles = $this->runner->fetchOne(
            'SELECT COUNT(*) AS titles FROM media_titles',
            [],
            'library totals title count',
            LogCategory::forClass(self::class),
        );
        if ($liveTitles->isFailure()) {
            return $liveTitles;
        }

        $stored = $this->find($stamp->getValue(), RowCast::int(($liveTitles->getValue() ?? [])['titles'] ?? null));
        if ($stored->isFailure()) {
            return $stored;
        }
        $found = $stored->getValue();
        if ($found instanceof LibraryTotals) {
            return Result::successWithObject($found, 'Library totals read from the cache.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $counted = $this->count();
        if ($counted->isFailure()) {
            return $counted;
        }
        // A failed store costs the next read a recount and nothing else.
        $this->store($stamp->getValue(), $counted->getValue())->log($this->resultHandler, __METHOD__);

        return $counted;
    }

    /**
     * Counts the totals live: every live file and its bytes, and every title by its kind.
     *
     * @return Result<LibraryTotals>
     */
    public function count(): Result
    {
        $files = $this->runner->fetchOne(
            'SELECT COUNT(*) AS files, COALESCE(SUM(file_size), 0) AS bytes FROM media_files WHERE deleted_at IS NULL',
            [],
            'library totals files',
            LogCategory::forClass(self::class),
        );
        if ($files->isFailure()) {
            return $files;
        }
        $titles = $this->runner->fetchAll(
            'SELECT kind, COUNT(*) AS titles FROM media_titles GROUP BY kind',
            [],
            'library totals titles',
            LogCategory::forClass(self::class),
        );
        if ($titles->isFailure()) {
            return $titles;
        }

        $byKind = [];
        foreach ($titles->getValue() as $row) {
            $kind = RowCast::string($row['kind'] ?? null);
            $byKind[$kind] = ($byKind[$kind] ?? 0) + RowCast::int($row['titles'] ?? null);
        }
        $row = $files->getValue() ?? [];

        return Result::successWithObject(
            LibraryTotals::fromKindCounts(RowCast::int($row['files'] ?? null), RowCast::int($row['bytes'] ?? null), $byKind),
            'Library totals counted.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The stored totals when they were counted under `$stamp` with `$titles` titles, or null.
     *
     * @return Result<LibraryTotals|null>
     */
    private function find(int $stamp, int $titles): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT files, bytes, titles, titles_json FROM cache_library_totals WHERE id = 1 AND stamp = :stamp AND titles = :titles',
            [':stamp' => [$stamp, SQLITE3_INTEGER], ':titles' => [$titles, SQLITE3_INTEGER]],
            'library totals find',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $found = $row->getValue();
        $byKind = is_array($found) ? Json::decodeValue(RowCast::string($found['titles_json'] ?? null), $jsonError) : null;
        if (!is_array($found) || !is_array($byKind)) {
            return Result::successWithNullableObject(null, LibraryTotals::class, 'No stored library totals for this stamp.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $titlesByKind = [];
        foreach ($byKind as $kind => $count) {
            $titlesByKind[(string) $kind] = RowCast::int($count);
        }

        return Result::successWithNullableObject(
            new LibraryTotals(RowCast::int($found['files'] ?? null), RowCast::int($found['bytes'] ?? null), RowCast::int($found['titles'] ?? null), $titlesByKind),
            LibraryTotals::class,
            'Stored library totals found.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Stores totals under the stamp read before they were counted, so totals that raced a
     * write carry the older stamp and are never served.
     *
     * @return Result<null>
     */
    private function store(int $stamp, LibraryTotals $totals): Result
    {
        $titlesJson = Json::encodeValue($totals->titlesByKind);
        if ($titlesJson === null) {
            return Result::invalidJsonFailure('Could not encode the library title counts.');
        }

        $stored = $this->runner->execute(
            'INSERT INTO cache_library_totals (id, stamp, files, bytes, titles, titles_json, computed_at)
             VALUES (1, :stamp, :files, :bytes, :titles, :titles_json, CURRENT_TIMESTAMP)
             ON CONFLICT(id) DO UPDATE SET
                 stamp = excluded.stamp,
                 files = excluded.files,
                 bytes = excluded.bytes,
                 titles = excluded.titles,
                 titles_json = excluded.titles_json,
                 computed_at = excluded.computed_at',
            [
                ':stamp'       => [$stamp, SQLITE3_INTEGER],
                ':files'       => [$totals->files, SQLITE3_INTEGER],
                ':bytes'       => [$totals->bytes, SQLITE3_INTEGER],
                ':titles'      => [$totals->titles, SQLITE3_INTEGER],
                ':titles_json' => [$titlesJson, SQLITE3_TEXT],
            ],
            'library totals store',
            LogCategory::forClass(self::class),
        );
        if ($stored->isFailure()) {
            return $stored;
        }

        return Result::success('Library totals stored.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
