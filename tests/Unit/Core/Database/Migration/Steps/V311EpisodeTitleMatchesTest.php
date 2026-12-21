<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V311EpisodeTitleMatches;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\TestCase;
use Tests\Support\Database\EpisodeMapOnTheProviderRow;
use Tests\Support\OwedTablesBeforeTheLedger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V311EpisodeTitleMatches.php
 *
 * V311 gives a database of V310 the columns of each order's files among the specials, as a fresh
 * database has them, keeps every row, and owes a merge to each series whose episodes a provider
 * listed and to no other title, once more on a second run.
 */
final class V311EpisodeTitleMatchesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string NOW = '2026-12-08 00:00:00';

    /** The columns the step adds, by table. */
    private const array COLUMNS = ['metadataprovider_titles' => 'episodes_at_special', 'metadataprovider_episode_orders' => 'at_special'];

    private MainDatabase $main;

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('episode-title-matches');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);
        $logger = self::createStub(LoggerInterface::class);
        $this->main = new MainDatabase(new SystemMonotonicClock(), $config, $logger);
        $this->db = $this->main->getDb();
        (new CurrentSchema($this->main, new SchemaDdlOperations($this->main, $logger)))->create();
        // The step was written against the owed tables V363 later moved into the owed work ledger.
        OwedTablesBeforeTheLedger::create($this->db);
        // The step was written against the provider row that held the episode map's counts until V373.
        EpisodeMapOnTheProviderRow::main($this->db);
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testTheStepAddsTheColumnsAFreshDatabaseHasAndOwesEveryListedSeriesAMerge(): void
    {
        $fresh = $this->columns();
        self::assertSame(['metadataprovider_titles' => 'INTEGER', 'metadataprovider_episode_orders' => 'INTEGER'], $fresh, 'A database of the version before V373 has the columns.');
        foreach (self::COLUMNS as $table => $column) {
            $this->exec('ALTER TABLE ' . $table . ' DROP COLUMN ' . $column);
        }
        $this->exec("INSERT INTO connections (id, config_key, name, type, created_at, updated_at) VALUES (4, 'tmdb_main', 'TMDB', 'themoviedb', '" . self::NOW . "', '" . self::NOW . "')");
        foreach ([1 => 'series', 2 => 'series', 3 => 'movie'] as $id => $kind) {
            $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES ({$id}, 'Title {$id}', '/lib/Title {$id}', '{$kind}', '" . self::NOW . "', '" . self::NOW . "')");
        }
        // Series 1 has its episodes, series 2 only its record, and the movie never has episodes.
        foreach ([1 => "'" . self::NOW . "'", 2 => 'NULL', 3 => "'" . self::NOW . "'"] as $id => $fetched) {
            $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, episodes_at_number, episodes_fetched_at, created_at, updated_at)
                         VALUES ({$id}, 4, 'themoviedb', '{$id}0', 'source_id', 5, {$fetched}, '" . self::NOW . "', '" . self::NOW . "')");
        }
        $step = new V311EpisodeTitleMatches();
        self::assertSame(311, $step->targetVersion());

        self::assertTrue($this->apply($step));
        self::assertSame($fresh, $this->columns());
        self::assertSame([['media_title_id' => 1, 'episodes_at_number' => 5, 'episodes_at_special' => null]], $this->rows('SELECT media_title_id, episodes_at_number, episodes_at_special FROM metadataprovider_titles WHERE media_title_id = 1'), 'The row is kept, and its count waits for the merge.');
        self::assertSame([['media_title_id' => 1, 'generation' => 1, 'data_went' => 0]], $this->rows('SELECT media_title_id, generation, data_went FROM media_title_owed_merges'));

        self::assertTrue($this->apply($step), 'A second run adds no column.');
        self::assertSame($fresh, $this->columns());
        self::assertSame([['media_title_id' => 1, 'generation' => 2, 'data_went' => 0]], $this->rows('SELECT media_title_id, generation, data_went FROM media_title_owed_merges'));
    }

    /** @return array<string, string> The type of each table's column, where the table has it. */
    private function columns(): array
    {
        $types = [];
        foreach (self::COLUMNS as $table => $column) {
            foreach ($this->rows("SELECT type FROM pragma_table_info('{$table}') WHERE name = '{$column}'") as $row) {
                $types[$table] = RowCast::string($row['type'] ?? null);
            }
        }

        return $types;
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql): array
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result, $this->db->lastErrorMsg());
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = $row;
        }

        return $rows;
    }

    private function apply(V311EpisodeTitleMatches $step): bool
    {
        $logger = self::createStub(LoggerInterface::class);

        return $step->apply($this->db, new SchemaDdlOperations($this->main, $logger), $logger)->isSuccess();
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
    }
}
