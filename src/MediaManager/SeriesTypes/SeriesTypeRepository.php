<?php

declare(strict_types=1);

namespace App\MediaManager\SeriesTypes;

use App\Config\Model\MediaKind;
use App\Config\Model\SonarrSeriesType;
use App\Connections\Registry\ConnectionInUseSql;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;
use App\MediaManager\MediaManagerLibraryBindingSql;
use App\MediaManager\MediaManagerTitleKinds;
use App\MediaManager\MediaManagerWinningRow;

/**
 * `mediamanager_titles.series_type`, the type Sonarr gives each series.
 *
 * Every sync of a series writes the column with the rest of the row. It is NULL on a row no sync
 * has written since the column exists, and stays NULL when Sonarr does not list the series, because
 * a Sonarr that answers an empty list once, or one that is still starting, lists it the next time.
 */
class SeriesTypeRepository
{
    private readonly SqliteStatementRunner $runner;
    private readonly SqliteTransactionRunner $transactions;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
        $this->transactions = $sqliteRunnerFactory->createTransactionRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * What the library holds of the type of the series at a title folder, or null when no series is
     * there. The Sonarr whose library path holds the folder answers for it, whatever another
     * Sonarr says of the same series, and a series such a path does not hold takes the Sonarr of
     * the longest standing. A series its Sonarr has been asked for and does not hold is managed by
     * none. One whose record says that its Sonarr held it once has no type here, so the Sonarr
     * whose library path holds the folder is asked again, because the series can be back there before
     * the next sync says so.
     *
     * @return Result<?HeldSeriesType>
     */
    public function heldAt(string $titlePath): Result
    {
        $binding = MediaManagerLibraryBindingSql::forTitlePath('mt.title_path');
        $managers = SqlFragment::inList('c.type', MediaManagerTitleKinds::typesFor(MediaKind::Series), new SqlPlaceholderAllocator());
        /* sql-identifier: MediaManagerWinningRow and ConnectionInUseSql give static SQL over literal aliases */
        $row = $this->runner->fetchOne(
            'WITH title AS (SELECT mt.id, ' . $binding->sql . ' AS bound_id FROM media_titles mt WHERE mt.title_path = :title_path AND mt.kind = :kind)
             SELECT title.id, held.connection_id AS held_connection_id, held.remote_id, held.series_type,
                    (SELECT c.id FROM connections c WHERE c.id = title.bound_id AND ' . $managers->sql . ') AS bound_id,
                    EXISTS (SELECT 1 FROM mediamanager_title_absences a WHERE a.media_title_id = title.id) AS absent
               FROM title
               LEFT JOIN mediamanager_titles held ON held.id = CASE WHEN title.bound_id IS NULL
                    THEN ' . MediaManagerWinningRow::titleWinningIdSubquery('title.id') . '
                    ELSE (SELECT b.id FROM mediamanager_titles b WHERE b.media_title_id = title.id AND b.connection_id = title.bound_id AND ' . ConnectionInUseSql::predicate('b.connection_id') . ') END',
            [
                ':title_path' => [PathNormalizer::normalize($titlePath), SQLITE3_TEXT],
                ':kind'       => [MediaKind::Series->value, SQLITE3_TEXT],
            ] + $binding->bindings + $managers->bindings,
            'read the type of a series',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $found = $row->getValue();
        if ($found === null) {
            return Result::successWithNullableObject(null, HeldSeriesType::class, 'No series is at the folder.', LogLevel::Debug);
        }
        $heldBy = RowCast::int($found['held_connection_id'] ?? null);
        $boundTo = RowCast::int($found['bound_id'] ?? null);
        // The record of a series its Sonarr lost has no ID, and its type is the one Sonarr last gave.
        if ($heldBy > 0 && in_array(trim(RowCast::string($found['remote_id'] ?? null)), ['', '0'], true)) {
            return Result::successWithNullableObject(new HeldSeriesType(RowCast::int($found['id'] ?? null), $boundTo > 0, $boundTo, null, false), HeldSeriesType::class, 'Its Sonarr held the series once.', LogLevel::Debug);
        }
        $managed = $heldBy > 0 || ($boundTo > 0 && !RowCast::bool($found['absent'] ?? null));

        return Result::successWithNullableObject(
            new HeldSeriesType(RowCast::int($found['id'] ?? null), $managed, $managed ? ($heldBy > 0 ? $heldBy : $boundTo) : 0, SonarrSeriesType::of($found['series_type'] ?? null), $heldBy > 0),
            HeldSeriesType::class,
            'Read the type of the series.',
            LogLevel::Debug,
        );
    }

    /**
     * Whether Sonarr gives every one of these episodes of a season an absolute number. An episode
     * no Sonarr record names counts by the number the library holds for it, and one the library
     * does not hold has none.
     *
     * @param list<int> $episodes
     * @return Result<bool>
     */
    public function haveAbsoluteNumbers(int $mediaTitleId, int $season, array $episodes): Result
    {
        $episodes = array_values(array_unique($episodes));
        if ($episodes === []) {
            return Result::successWithBool(false, 'No episode to look up.', LogLevel::Debug);
        }
        $in = SqlFragment::inList('me.number', $episodes, new SqlPlaceholderAllocator());
        /* sql-identifier: MediaManagerWinningRow and absoluteNumberSql() give static SQL over literal aliases */
        $counted = $this->runner->fetchOne(
            'SELECT COUNT(DISTINCT me.number) AS numbered
               FROM media_entries me
               JOIN media_volumes mv ON mv.id = me.media_volume_id AND mv.number = :season
               LEFT JOIN mediamanager_entries mme ON mme.id = ' . MediaManagerWinningRow::entryWinningIdSubquery('me.id') . '
              WHERE me.media_title_id = :title AND ' . $in->sql . '
                AND ' . self::absoluteNumberSql('me', 'mme') . ' IS NOT NULL',
            [':title' => [$mediaTitleId, SQLITE3_INTEGER], ':season' => [$season, SQLITE3_INTEGER]] + $in->bindings,
            'count the episodes with an absolute number',
            LogCategory::forClass(self::class),
        );
        if ($counted->isFailure()) {
            return $counted;
        }

        return Result::successWithBool(RowCast::int($counted->getValue()['numbered'] ?? null) === count($episodes), 'Looked up the absolute numbers.', LogLevel::Debug);
    }

    /**
     * The absolute number Sonarr goes by for an episode, over the aliases of `media_entries` and of
     * the episode's `mediamanager_entries` row: Sonarr's own while it has a record of the episode,
     * even when that holds none, and the library's for an episode Sonarr does not know.
     */
    public static function absoluteNumberSql(string $entry, string $managerEntry): string
    {
        return "CASE WHEN {$managerEntry}.id IS NULL THEN {$entry}.absolute_number ELSE {$managerEntry}.absolute_number END";
    }

    /**
     * Stores the type a Sonarr answered for one series it manages.
     *
     * @return Result<int> Rows changed, which is 0 for a series the library holds no row of that Sonarr for.
     */
    public function store(int $mediaTitleId, int $connectionId, SonarrSeriesType $type): Result
    {
        return $this->runner->execute(
            'UPDATE mediamanager_titles SET series_type = :type WHERE media_title_id = :title AND connection_id = :connection',
            [
                ':type'       => [$type->value, SQLITE3_TEXT],
                ':title'      => [$mediaTitleId, SQLITE3_INTEGER],
                ':connection' => [$connectionId, SQLITE3_INTEGER],
            ],
            'store the type of a series',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The Sonarr connections in use that a series without a type is read from, as the database's
     * ID of each by its ID in the configuration. A record of a series its Sonarr does not hold has
     * no ID there and owes no type, or such a Sonarr would be asked again every day.
     *
     * @return Result<array<string, int>>
     */
    public function connectionsOwingTypes(): Result
    {
        $managers = SqlFragment::inList('c.type', MediaManagerTitleKinds::typesFor(MediaKind::Series), new SqlPlaceholderAllocator());
        /* sql-identifier: ConnectionInUseSql gives static SQL over a literal alias */
        $rows = $this->runner->fetchAll(
            /* bulk-read-allow: one row for each Sonarr connection */
            'SELECT c.id, c.config_key FROM connections c
              WHERE ' . $managers->sql . ' AND ' . ConnectionInUseSql::canBeAskedRow('c') . '
                AND EXISTS (SELECT 1 FROM mediamanager_titles t WHERE t.connection_id = c.id AND t.series_type IS NULL AND COALESCE(t.remote_id, \'\') NOT IN (\'\', \'0\'))
              ORDER BY c.id',
            $managers->bindings,
            'list the Sonarr connections that owe series types',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $connections = [];
        foreach ($rows->getValue() as $row) {
            $connections[RowCast::string($row['config_key'] ?? null)] = RowCast::int($row['id'] ?? null);
        }

        return Result::successWithArray($connections, 'Listed the connections.', LogLevel::Debug);
    }

    /**
     * Stores the types of one Sonarr's series on its rows that have none, in one transaction. A row
     * whose series that Sonarr did not list keeps no type, so a later run asks again.
     *
     * @param array<int, SonarrSeriesType> $types Each series' type by its ID in Sonarr.
     * @return Result<int> The series that got their type.
     */
    public function fill(int $connectionId, array $types): Result
    {
        $idsByType = [];
        foreach ($types as $remoteId => $type) {
            $idsByType[$type->value][] = (string) $remoteId;
        }

        return $this->transactions->runSavepoint(function () use ($connectionId, $idsByType): Result {
            $filled = 0;
            foreach ($idsByType as $type => $remoteIds) {
                foreach (array_chunk($remoteIds, 500) as $chunk) {
                    $in = SqlFragment::inList('remote_id', $chunk, new SqlPlaceholderAllocator());
                    $written = $this->runner->execute(
                        'UPDATE mediamanager_titles SET series_type = :type WHERE connection_id = :connection AND series_type IS NULL AND ' . $in->sql,
                        [':type' => [$type, SQLITE3_TEXT], ':connection' => [$connectionId, SQLITE3_INTEGER]] + $in->bindings,
                        'fill the types of series',
                        LogCategory::forClass(self::class),
                    );
                    if ($written->isFailure()) {
                        return $written;
                    }
                    $filled += $written->getValue();
                }
            }

            return Result::successWithInt($filled, 'Filled the types of the series.', LogLevel::Debug);
        }, 'fill the types of series');
    }
}
