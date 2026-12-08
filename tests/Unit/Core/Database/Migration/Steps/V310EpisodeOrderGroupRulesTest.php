<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V310EpisodeOrderGroupRules;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V310EpisodeOrderGroupRules.php
 *
 * V310 gives a database of V309 the triggers of the stored Episode Matching groups as a fresh
 * database has them, including those that watch the order source of a provider row and the hide
 * of a wrong episode, marks every series as owed a new grouping, adds a row for a series that has
 * none, leaves other titles alone, and owes a merge to each series with a next episode, and a
 * second run does the same again.
 */
final class V310EpisodeOrderGroupRulesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string NOW = '2026-12-07 00:00:00';

    private MainDatabase $main;

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('episode-order-group-rules');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);
        $logger = self::createStub(LoggerInterface::class);
        $this->main = new MainDatabase(new SystemMonotonicClock(), $config, $logger);
        $this->db = $this->main->getDb();
        (new CurrentSchema($this->main, new SchemaDdlOperations($this->main, $logger)))->create();
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testTheStepRebuildsTheTriggersAsAFreshDatabaseHasThemAndMarksEverySeriesOwed(): void
    {
        $fresh = $this->triggers();
        self::assertStringContainsString('episode_order_source', $fresh['cache_episode_order_groups_provider_changed'] ?? '', 'A fresh database watches the order source.');
        self::assertStringContainsString('shown_episode_hidden_at', $fresh['cache_episode_order_groups_server_episode_changed'] ?? '', 'A fresh database watches the hide of a wrong episode.');
        $this->exec('DROP TRIGGER cache_episode_order_groups_provider_changed');
        $this->exec("CREATE TRIGGER cache_episode_order_groups_provider_changed AFTER UPDATE OF episode_order ON metadataprovider_titles BEGIN SELECT 1; END");
        $this->exec('DROP TRIGGER cache_episode_order_groups_server_episode_changed');
        foreach ([[1, 'series'], [2, 'series'], [3, 'movie']] as [$id, $kind]) {
            $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES ({$id}, 'Title {$id}', '/media/Title {$id}', '{$kind}', '" . self::NOW . "', '" . self::NOW . "')");
        }
        $this->exec('DELETE FROM cache_episode_order_groups WHERE media_title_id = 2');
        $this->exec("UPDATE cache_episode_order_groups SET review_group = 'ended', owed = 0");
        $step = new V310EpisodeOrderGroupRules();
        self::assertSame(310, $step->targetVersion());

        self::assertTrue($this->apply($step));
        self::assertSame($fresh, $this->triggers(), 'Every trigger is the one a fresh database has.');
        self::assertSame([[1, 'ended', 1], [2, null, 1]], $this->storedRows(), 'Every series is owed a new grouping, its stored group kept until then, and a movie has no row.');

        $this->exec('UPDATE cache_episode_order_groups SET owed = 0');
        self::assertTrue($this->apply($step), 'A second run succeeds.');
        self::assertSame($fresh, $this->triggers());
        self::assertSame([[1, 'ended', 1], [2, null, 1]], $this->storedRows());
    }

    /**
     * Each series with a stored next episode is owed a merge of values gained, so the merge judges
     * the episode again in the order Tabularr numbers the series by, and a series without one, or a
     * movie, is owed none.
     */
    public function testTheStepOwesAMergeToEachSeriesWithANextEpisode(): void
    {
        foreach ([[1, 'series', '3'], [2, 'series', 'NULL'], [3, 'movie', '4']] as [$id, $kind, $next]) {
            $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES ({$id}, 'Title {$id}', '/media/Title {$id}', '{$kind}', '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec("INSERT INTO media_title_details (media_title_id, next_episode_number) VALUES ({$id}, {$next})");
        }

        self::assertTrue($this->apply(new V310EpisodeOrderGroupRules()));
        self::assertSame([[1, 1, 0]], $this->owedMerges());
        self::assertTrue($this->apply(new V310EpisodeOrderGroupRules()), 'A second run succeeds.');
        self::assertSame([[1, 2, 0]], $this->owedMerges(), 'A second run owes the merge again.');
    }

    /** @return list<array{0: int, 1: int, 2: int}> Each owed merge as its title, generation, and whether data went. */
    private function owedMerges(): array
    {
        $result = $this->db->query('SELECT media_title_id, generation, data_went FROM media_title_owed_merges ORDER BY media_title_id');
        self::assertNotFalse($result);
        $out = [];
        while (is_array($row = $result->fetchArray(SQLITE3_ASSOC))) {
            $out[] = [RowCast::int($row['media_title_id'] ?? null), RowCast::int($row['generation'] ?? null), RowCast::int($row['data_went'] ?? null)];
        }

        return $out;
    }

    /** @return array<string, string> The SQL of each trigger of the stored groups, by name. */
    private function triggers(): array
    {
        $result = $this->db->query("SELECT name, sql FROM sqlite_master WHERE type = 'trigger' AND name LIKE 'cache\\_episode\\_order\\_groups\\_%' ESCAPE '\\' ORDER BY name");
        self::assertNotFalse($result);
        $out = [];
        while (is_array($row = $result->fetchArray(SQLITE3_ASSOC))) {
            $out[RowCast::string($row['name'] ?? null)] = RowCast::string($row['sql'] ?? null);
        }

        return $out;
    }

    /** @return list<array{0: int, 1: string|null, 2: int}> Each stored row as its series, group, and whether it is owed. */
    private function storedRows(): array
    {
        $result = $this->db->query('SELECT media_title_id, review_group, owed FROM cache_episode_order_groups ORDER BY media_title_id');
        self::assertNotFalse($result);
        $out = [];
        while (is_array($row = $result->fetchArray(SQLITE3_ASSOC))) {
            $out[] = [RowCast::int($row['media_title_id'] ?? null), RowCast::nullableString($row['review_group'] ?? null), RowCast::int($row['owed'] ?? null)];
        }

        return $out;
    }

    private function apply(V310EpisodeOrderGroupRules $step): bool
    {
        $logger = self::createStub(LoggerInterface::class);

        return $step->apply($this->db, new SchemaDdlOperations($this->main, $logger), $logger)->isSuccess();
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
    }
}
