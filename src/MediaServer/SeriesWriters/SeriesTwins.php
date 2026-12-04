<?php

declare(strict_types=1);

namespace App\MediaServer\SeriesWriters;

use App\Connections\Registry\ConnectionInUseSql;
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
use App\Core\Utils\RowCast;

/**
 * Finds the other folders a media server holds as the same show. Plex keeps one set of watch marks
 * for a show, whatever libraries it is in.
 */
class SeriesTwins
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * The folders, with those of the same shows on a media server connection in use.
     *
     * @param list<string> $titlePaths
     * @return Result<list<string>>
     */
    public function with(array $titlePaths): Result
    {
        $in = SqlFragment::inList('mt.title_path', $titlePaths, new SqlPlaceholderAllocator());
        /* sql-identifier: ConnectionInUseSql and the winning row builders give static SQL over literal aliases */
        $rows = $this->runner->fetchAll(
            "SELECT DISTINCT other.title_path
               FROM media_titles mt
               JOIN mediaserver_titles s ON s.media_title_id = mt.id AND s.guid IS NOT NULL AND s.guid <> '' AND " . ConnectionInUseSql::predicate('s.connection_id') . "
               JOIN mediaserver_titles twin ON twin.guid = s.guid AND twin.connection_id = s.connection_id AND " . ConnectionInUseSql::predicate('twin.connection_id') . "
               JOIN media_titles other ON other.id = twin.media_title_id
              WHERE " . $in->sql,
            $in->bindings,
            'folders of a show',
            LogCategory::forClass(self::class),
        );

        return $rows->isFailure()
            ? $rows
            : Result::successWithArray(array_values(array_unique([...$titlePaths, ...array_filter(array_map(static fn(array $row): string => RowCast::string($row['title_path'] ?? null), $rows->getValue()), static fn(string $path): bool => $path !== '')])), '', LogLevel::Debug);
    }
}
