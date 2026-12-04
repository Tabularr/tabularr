<?php

declare(strict_types=1);

namespace App\MetadataProvider;

use App\Connections\Registry\ConnectionRows;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\MetadataProvider\Repositories\MetadataProviderDetailLinkRows;

/**
 * Deletes what one connection keeps while its Details to Keep is Detailed: its links from titles
 * to keywords, companies, ratings, and official lists, and then every lookup row that no link of
 * any connection names any more.
 *
 * A connection's purge runs it, and so does Delete Provider Details, the task that turning
 * Detailed off queues, which counts the same rows with {@see countStatement()} before it asks. A
 * link table keeps no rowid to walk, so the deletes walk the title ids in ranges of `$chunk`,
 * which the link's primary key seeks, and each range is one transaction.
 */
final class MetadataProviderDetailPurge
{
    /**
     * Deletes the connection's links a range of titles at a time, then the lookup rows no link
     * names. Each step yields the rows it deleted.
     *
     * @return \Generator<int, Result<int>>
     */
    public static function clear(ConnectionRows $rows, int $connectionId, int $chunk): \Generator
    {
        $highest = self::highestTitleId($rows->runner());
        if ($highest->isFailure()) {
            yield $highest;

            return;
        }
        $chunk = max(1, $chunk);
        for ($after = 0; $after < $highest->getValue(); $after += $chunk) {
            yield $rows->execute($connectionId, self::rangeStatements($after, $after + $chunk));
        }
        yield $rows->execute($connectionId, self::sweepStatements());
    }

    /**
     * One statement that counts the connection's links, which is how many rows turning Detailed
     * off deletes, as `row_count`. It binds `:connection_id`.
     */
    public static function countStatement(): string
    {
        $parts = [];
        foreach (array_keys(MetadataProviderDetailLinkRows::LINK_TABLES) as $link) {
            $parts[] = '(SELECT COUNT(*) FROM ' . $link . ' WHERE connection_id = :connection_id)';
        }

        return 'SELECT ' . implode(' + ', $parts) . ' AS row_count';
    }

    /**
     * The deletes of the connection's links of the titles after `$after` up to `$upTo`.
     *
     * @return list<string>
     */
    private static function rangeStatements(int $after, int $upTo): array
    {
        $statements = [];
        foreach (array_keys(MetadataProviderDetailLinkRows::LINK_TABLES) as $link) {
            $statements[] = 'DELETE FROM ' . $link . ' WHERE media_title_id > ' . $after . ' AND media_title_id <= ' . $upTo
                . ' AND connection_id = :connection_id';
        }

        return $statements;
    }

    /**
     * The deletes of the lookup rows no link of any connection names, one for each lookup table,
     * which {@see MetadataProviderLookupSweep} runs every week as well. Each binds nothing, and
     * the index on each link's lookup column answers its `NOT EXISTS` with one seek.
     *
     * @return list<string>
     */
    public static function unlinkedLookupDeletes(): array
    {
        $statements = [];
        foreach (MetadataProviderDetailLinkRows::LINK_TABLES as $link => ['lookup' => $lookup, 'column' => $column]) {
            $statements[] = 'DELETE FROM ' . $lookup . ' WHERE NOT EXISTS (SELECT 1 FROM ' . $link . ' l WHERE l.' . $column . ' = ' . $lookup . '.id)';
        }

        return $statements;
    }

    /**
     * The deletes of {@see unlinkedLookupDeletes()}, each with the binding every statement
     * ConnectionRows runs takes.
     *
     * @return list<string>
     */
    private static function sweepStatements(): array
    {
        return array_map(static fn(string $delete): string => $delete . ' AND :connection_id IS NOT NULL', self::unlinkedLookupDeletes());
    }

    /** @return Result<int> */
    private static function highestTitleId(SqliteStatementRunner $runner): Result
    {
        $row = $runner->fetchOne('SELECT COALESCE(MAX(id), 0) AS id FROM media_titles', [], 'highest title id', LogCategory::forClass(self::class));
        if ($row->isFailure()) {
            return $row;
        }

        return Result::successWithInt(RowCast::int($row->getValue()['id'] ?? null), 'Highest title ID read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
