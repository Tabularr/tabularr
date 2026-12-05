<?php

declare(strict_types=1);

namespace Tests\Support\Web;

use App\Core\Database\Changes\ConnectionChangeProbe;
use App\Core\Database\Changes\RunningWriters;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteConnectionFactory;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\FolderGroupCountCacheRepository;
use App\Web\Models\MediaQueryState;
use App\Web\Query\FolderCountLock;
use App\Web\Query\KeptFolderViews;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Query\PreparedSortFiles;
use App\Web\Query\SharedTitleSets;
use App\Web\Query\TitleSetMaterializer;
use App\Web\Query\TitleSortValues;
use App\Web\Repositories\MediaTableRepository;
use App\Web\Repositories\TitleCardRepository;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\TestCase;
use Tests\Support\Sqlite\RowCountingSqliteConnection;
use Tests\Support\Sqlite\StatementCount;

/**
 * Builds the Posters view of one web worker on a connection of its own to a database file and its
 * runtime.db, as FrankenPHP's workers each hold one, and opens another worker's connection that
 * counts every statement it runs.
 *
 * @phpstan-require-extends TestCase
 */
trait BuildsPostersViewWorkers
{
    /** The Unix time and the monotonic time of every worker the test builds. */
    private float $now = 1000.0;

    /** @var list<RowCountingSqliteConnection> */
    private array $workerConnections = [];

    /** The Posters view of a worker that reads `$db`, which has runtime.db attached. */
    private function postersWorker(SqliteConnection $db, string $databasePath, string $sortsFolder, LoggerInterface $logger): TitleCardRepository
    {
        $main = $this->createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $main->method('getDatabasePath')->willReturn($databasePath);
        $factory = new SqliteRunnerFactory();
        $results = new ResultHandler($logger);
        $clock = $this->createStub(MonotonicClock::class);
        $clock->method('now')->willReturnCallback(fn(): float => $this->now);
        $probe = new ConnectionChangeProbe($main, $factory, $logger, $results);
        $stamps = new FolderGroupCountCacheRepository($main, $logger, $factory);
        $sets = new TitleSetMaterializer(
            $clock,
            $main,
            $factory,
            $logger,
            $results,
            new MediaTableQueryBuilder(),
            $probe,
            $stamps,
            new TitleSortValues(new PreparedSortFiles($sortsFolder, $logger, $stamps, $clock), $probe, $main, $factory, $logger),
            new SharedTitleSets($main, $factory, $logger, $results, fn(): int => (int) $this->now),
            new KeptFolderViews($main, $factory, $logger, $results, $probe, new class implements RunningWriters {
                public function anyRunning(): bool
                {
                    return false;
                }
            }, $clock, new FolderCountLock($sortsFolder)),
            new FolderCountLock($sortsFolder),
        );
        $table = $this->createStub(MediaTableRepository::class);
        $table->method('inFilterRequest')->willReturnCallback(static fn(MediaQueryState $state, \Closure $read): mixed => $read($state));

        return new TitleCardRepository($main, $logger, $factory, $table, $sets);
    }

    /** Another worker's connection to the database file, with runtime.db attached, counting what it runs. */
    private function workerConnection(string $databasePath, string $runtimePath, LoggerInterface $logger): RowCountingSqliteConnection
    {
        $db = new RowCountingSqliteConnection($databasePath);
        (new SqliteConnectionFactory())->configure($db, $logger);
        $this->attachRuntimeOf($db, $runtimePath);
        $db->forget();

        return $this->workerConnections[] = $db;
    }

    /** Attaches runtime.db as a worker's connection holds it, with the tables of the stored sets. */
    private function attachRuntimeOf(SqliteConnection $db, string $runtimePath): void
    {
        Assert::assertTrue($db->exec("ATTACH DATABASE '" . $runtimePath . "' AS runtime"), $db->lastErrorMsg());
        foreach ([...RuntimeSchema::sharedTitleSetStatements(), ...RuntimeSchema::keptFolderViewStatements(), ...RuntimeSchema::keptFolderViewReadStatements()] as $sql) {
            Assert::assertTrue($db->exec($sql), $db->lastErrorMsg());
        }
    }

    private function closeWorkerConnections(): void
    {
        foreach ($this->workerConnections as $db) {
            $db->close();
        }
        $this->workerConnections = [];
    }

    /**
     * The statements a worker ran that match the library or order its titles, which only a build runs.
     *
     * @return list<string>
     */
    private static function buildStatements(RowCountingSqliteConnection $db): array
    {
        $built = array_filter($db->counts, static fn(StatementCount $count): bool => preg_match('/(INSERT INTO|CREATE TEMP TABLE) "?tbr_titles_|GROUP BY mi_ts\.media_title_id/', $count->sql) === 1);

        return array_values(array_map(static fn(StatementCount $count): string => substr($count->sql, 0, 120), $built));
    }

    private static function postersState(int $perPage = 200, int $page = 1): MediaQueryState
    {
        $state = MediaQueryState::forFilterRules([]);
        $state->view = 'folder';
        $state->postersView = true;
        $state->perPage = $perPage;
        $state->page = $page;

        return $state;
    }
}
