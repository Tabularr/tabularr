<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\Steps\V219EpisodeOrderFailures;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use Tests\Support\BeforeEpisodeOrderGroups;
use Tests\Support\Database\ChangeCountsBeforeV279;
use Tests\Support\LibraryMutationDatabaseTest;

/** V219 rebuilds the episode orders with every row, id, and index, and adds the columns empty. */
final class V219EpisodeOrderFailuresTest extends LibraryMutationDatabaseTest
{
    private const string NOW = '2026-11-25 12:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        ChangeCountsBeforeV279::main($this->db);
        BeforeEpisodeOrderGroups::main($this->db);
        $this->exec('ALTER TABLE connections DROP COLUMN episodes_unread_since');
        foreach (['failure', 'failures', 'next_try_at'] as $column) {
            $this->exec('ALTER TABLE metadataprovider_episode_orders DROP COLUMN ' . $column);
        }
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (3, 'tmdb-3', 'TMDB', 'themoviedb')");
        $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (1, '/tv/Show', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        foreach ([4, 9] as $id) {
            $this->exec("INSERT INTO metadataprovider_episode_orders (id, media_title_id, connection_id, service, episode_order, order_id, name, seasons_json, at_number, score_key, fetched_at, created_at, updated_at, members_json)
                VALUES ({$id}, 1, 3, 'themoviedb', 'alternate', 'g{$id}', 'Seasons', '{\"1\":2}', 2, 'key', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "', '[[1,1,null,\"41\"]]')");
        }
        $this->exec('DELETE FROM metadataprovider_episode_orders WHERE id = 9');
    }

    public function testEveryOrderIsKeptAndTheNewColumnsAreEmpty(): void
    {
        $before = $this->rows('SELECT id, media_title_id, connection_id, service, episode_order, order_id, name, seasons_json, at_number, score_key, fetched_at, members_json FROM metadataprovider_episode_orders');
        $this->apply();
        $this->apply();

        self::assertSame(219, (new V219EpisodeOrderFailures())->targetVersion());
        self::assertNotSame('', (new V219EpisodeOrderFailures())->describe());
        self::assertSame($before, $this->rows('SELECT id, media_title_id, connection_id, service, episode_order, order_id, name, seasons_json, at_number, score_key, fetched_at, members_json FROM metadataprovider_episode_orders'));
        self::assertSame([['failure' => null, 'failures' => 0, 'next_try_at' => null]], $this->rows('SELECT failure, failures, next_try_at FROM metadataprovider_episode_orders'));
        self::assertSame([['episodes_unread_since' => null]], $this->rows('SELECT episodes_unread_since FROM connections'));
        self::assertSame(1, $this->db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name = 'idx_metadataprovider_episode_orders_fetched'"));
        $columns = array_column($this->rows("SELECT name FROM pragma_table_info('metadataprovider_episode_orders')"), 'name');
        self::assertSame('members_json', $columns[count($columns) - 1], 'A read of the counts walks no page of it.');
        $this->exec("INSERT INTO metadataprovider_episode_orders (media_title_id, connection_id, service, episode_order, order_id, seasons_json, fetched_at, created_at, updated_at, members_json) VALUES (1, 3, 'themoviedb', 'dvd', 'n', '{}', '', '', '', '[]')");
        self::assertSame(10, $this->db->querySingle('SELECT MAX(id) FROM metadataprovider_episode_orders'), 'No id is given twice.');
    }

    public function testAFreshDatabaseIsLeftAsItIs(): void
    {
        $this->apply();
        $this->exec("UPDATE metadataprovider_episode_orders SET failures = 3");
        $this->apply();

        self::assertSame(3, $this->db->querySingle('SELECT failures FROM metadataprovider_episode_orders'));
        self::assertStringContainsString('metadataprovider_episode_orders', CurrentSchema::episodeOrdersDdl());
    }

    private function apply(): void
    {
        $applied = (new V219EpisodeOrderFailures())->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger);
        self::assertTrue($applied->isSuccess(), $applied->getMessage());
    }
}
