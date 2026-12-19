<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Config\Config;
use App\Connections\Jellyfin\Support\JellyfinFamilyItemMapper;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\RuntimeSteps\R105RenamedTaskHandles;
use App\Core\Database\Migration\Steps\V310EpisodeOrderGroupRules;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use App\MediaServer\EpisodeOrders\ShowOrder;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;
use PHPUnit\Framework\TestCase;
use Tests\Support\OwedTablesBeforeTheLedger;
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
        // The step was written against the owed tables V363 later moved into the owed work ledger.
        OwedTablesBeforeTheLedger::create($this->db);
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

    // The lock tasks' rename to Media Servers. This block holds only that rename's tests.

    /**
     * The presets and the triggers the app named after the lock tasks' labels take the labels that
     * name Media Servers, and a name a person gave stays, as does a preset whose new name its task
     * has already.
     */
    public function testThePresetsAndTriggersTheAppNamedAfterTheLockTasksTakeTheirNewLabels(): void
    {
        foreach ([
            ['20c92dd9', 'Default - Lock Titles and Summaries in Plex'],
            ['20c92dd9', 'Schedule - Lock Titles and Summaries in Plex - 20261207-101500'],
            ['20c92dd9', 'Lock Titles and Summaries in Plex, my way'],
            ['f716a4f8', 'Default - Unlock Titles and Summaries in Plex'],
            ['f716a4f8', 'Default - Unlock Titles and Summaries in Media Servers'],
        ] as $i => [$key, $name]) {
            $this->exec(sprintf("INSERT INTO task_presets (preset_name, task_key, uid) VALUES ('%s', '%s', 'lock-%d')", $name, $key, $i));
        }
        foreach ([['20c92dd9', 'Sonarr: Lock Titles and Summaries in Plex'], ['20c92dd9', 'Sonarr: Lock Titles and Summaries in Plex 2'], ['f716a4f8', 'Radarr: Unlock Titles and Summaries in Plex'], ['20c92dd9', 'My lock']] as [$key, $name]) {
            $this->exec(sprintf("INSERT INTO triggers (name, source, task_key) VALUES ('%s', 'sonarr', '%s')", $name, $key));
        }

        foreach ([1, 2] as $_) {
            self::assertTrue($this->apply(new V310EpisodeOrderGroupRules()));
        }

        self::assertSame(
            [
                'Default - Lock Titles and Summaries in Media Servers',
                'Schedule - Lock Titles and Summaries in Media Servers - 20261207-101500',
                'Lock Titles and Summaries in Plex, my way',
                'Default - Unlock Titles and Summaries in Plex',
                'Default - Unlock Titles and Summaries in Media Servers',
            ],
            $this->column("SELECT preset_name FROM task_presets WHERE uid LIKE 'lock-%' ORDER BY id"),
            'A preset whose new name its task has already keeps its name.',
        );
        self::assertSame(
            ['Sonarr: Lock Titles and Summaries in Media Servers', 'Sonarr: Lock Titles and Summaries in Media Servers 2', 'Radarr: Unlock Titles and Summaries in Media Servers', 'My lock'],
            $this->column("SELECT name FROM triggers WHERE task_key IN ('20c92dd9', 'f716a4f8') ORDER BY id"),
        );
    }

    /** Each new label of the lock tasks is the task's label now, and the runtime step gives its events the handle of that label. */
    public function testTheLockTasksNewLabelsAreTheirLabelsAndTheirEventsTakeTheNewHandles(): void
    {
        $registry = new TaskRegistry();
        foreach (V310EpisodeOrderGroupRules::LOCK_TASK_LABELS as $key => [$old, $new]) {
            self::assertSame($new, $registry->get($key)?->getLabel(), $key);
            self::assertSame(TaskDefinition::handleOf($new), R105RenamedTaskHandles::HANDLES[TaskDefinition::handleOf($old)] ?? null, $old);
        }
    }

    /** @return list<string> The first column of each row. */
    private function column(string $sql): array
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result);
        $out = [];
        while (is_array($row = $result->fetchArray(SQLITE3_NUM))) {
            $out[] = RowCast::string($row[0] ?? null);
        }

        return $out;
    }

    // The end of the lock tasks' rename block.

    // The rename of Set Episode Order in Plex to Media Servers. This block holds only that rename's tests.

    /**
     * The presets and the triggers the app named after Set Episode Order in Plex take the label that
     * names Media Servers, and a name a person gave stays.
     */
    public function testThePresetsAndTriggersTheAppNamedAfterSetEpisodeOrderTakeItsNewLabel(): void
    {
        foreach (['Default - Set Episode Order in Plex', 'Schedule - Set Episode Order in Plex - 20261207-101500', 'Set Episode Order in Plex, my way'] as $i => $name) {
            $this->exec(sprintf("INSERT INTO task_presets (preset_name, task_key, uid) VALUES ('%s', '79e7bc1a', 'order-%d')", $name, $i));
        }
        foreach (['Sonarr: Set Episode Order in Plex', 'Sonarr: Set Episode Order in Plex 2', 'My order'] as $name) {
            $this->exec(sprintf("INSERT INTO triggers (name, source, task_key) VALUES ('%s', 'sonarr', '79e7bc1a')", $name));
        }

        foreach ([1, 2] as $_) {
            self::assertTrue($this->apply(new V310EpisodeOrderGroupRules()));
        }

        self::assertSame(
            ['Default - Set Episode Order in Media Servers', 'Schedule - Set Episode Order in Media Servers - 20261207-101500', 'Set Episode Order in Plex, my way'],
            $this->column("SELECT preset_name FROM task_presets WHERE uid LIKE 'order-%' ORDER BY id"),
        );
        self::assertSame(
            ['Sonarr: Set Episode Order in Media Servers', 'Sonarr: Set Episode Order in Media Servers 2', 'My order'],
            $this->column("SELECT name FROM triggers WHERE task_key = '79e7bc1a' ORDER BY id"),
        );
    }

    /** The new label of Set Episode Order is the task's label now, and the runtime step gives its events the handle of that label. */
    public function testSetEpisodeOrdersNewLabelIsItsLabelAndItsEventsTakeTheNewHandle(): void
    {
        $registry = new TaskRegistry();
        foreach (V310EpisodeOrderGroupRules::EPISODE_ORDER_TASK_LABELS as $key => [$old, $new]) {
            self::assertSame($new, $registry->get($key)?->getLabel(), $key);
            self::assertSame(TaskDefinition::handleOf($new), R105RenamedTaskHandles::HANDLES[TaskDefinition::handleOf($old)] ?? null, $old);
        }
    }

    // The end of the Set Episode Order rename block.

    // The display orders of Jellyfin and Emby. This block holds only their tests.

    /**
     * K5: every Jellyfin and Emby series stored before takes the orders its server offers, as a
     * sync of this version writes them, and a movie, a Plex show, and a series that has a list keep
     * what they hold.
     */
    public function testEveryJellyfinAndEmbySeriesTakesTheOrdersItsServerOffers(): void
    {
        foreach ([[1, 'series'], [2, 'series'], [3, 'movie']] as [$id, $kind]) {
            $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES ({$id}, 'Title {$id}', '/media/Title {$id}', '{$kind}', '" . self::NOW . "', '" . self::NOW . "')");
        }
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (5, 'plex_5', 'Plex', 'plex'), (6, 'jellyfin_6', 'Den', 'jellyfin'), (7, 'emby_7', 'Attic', 'emby')");
        foreach ([[1, 5, 'plex', 'NULL'], [1, 6, 'jellyfin', 'NULL'], [1, 7, 'emby', 'NULL'], [2, 6, 'jellyfin', "'[]'"], [3, 6, 'jellyfin', 'NULL']] as [$title, $connection, $service, $list]) {
            $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_episode_orders_json, created_at, updated_at)
                VALUES ({$title}, {$connection}, '{$service}', {$list}, '" . self::NOW . "', '" . self::NOW . "')");
        }

        self::assertTrue($this->apply(new V310EpisodeOrderGroupRules()));
        $lists = $this->column("SELECT COALESCE(remote_episode_orders_json, 'none') FROM mediaserver_titles ORDER BY media_title_id, connection_id");
        self::assertSame(['none', V310EpisodeOrderGroupRules::JELLYFIN_ORDERS, V310EpisodeOrderGroupRules::EMBY_ORDERS, '[]', 'none'], $lists);
        self::assertTrue($this->apply(new V310EpisodeOrderGroupRules()), 'A second run succeeds.');
        self::assertSame($lists, $this->column("SELECT COALESCE(remote_episode_orders_json, 'none') FROM mediaserver_titles ORDER BY media_title_id, connection_id"));
    }

    /** The step's lists are the ones a sync of this version writes. */
    public function testTheStepsDisplayOrdersAreTheOnesASyncWrites(): void
    {
        self::assertSame(ShowOrder::listJson(JellyfinFamilyItemMapper::offeredOrders(false)), V310EpisodeOrderGroupRules::JELLYFIN_ORDERS);
        self::assertSame(ShowOrder::listJson(JellyfinFamilyItemMapper::offeredOrders(true)), V310EpisodeOrderGroupRules::EMBY_ORDERS);
    }

    // The end of the display orders block.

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
