<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\Steps\V203EpisodeMap;
use App\Core\Database\Schema\SchemaDdlOperations;
use Tests\Support\Database\ChangeCountsBeforeV279;
use Tests\Support\Database\EpisodeMapOnTheProviderRow;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\NamesBeforeTableFamilies;

/** V203 adds the episode map to a database without one, keeps every provider row, and owes one merge where it has work. */
final class V203EpisodeMapTest extends LibraryMutationDatabaseTest
{
    private const string NOW = '2026-11-23 12:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        ChangeCountsBeforeV279::main($this->db);
        NamesBeforeTableFamilies::main($this->db);
        EpisodeMapOnTheProviderRow::main($this->db);
        $this->exec('DROP TABLE metadataprovider_entry_matches');
        $this->exec('DROP INDEX idx_metadataprovider_entries_provider_id');
        foreach (['episodes_at_number', 'episodes_at_another', 'episodes_without_match', 'episode_map_key'] as $column) {
            $this->exec('ALTER TABLE metadataprovider_titles DROP COLUMN ' . $column);
        }
        $this->exec('ALTER TABLE metadataprovider_volumes DROP COLUMN joined');
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (3, 'tmdb-3', 'TMDB', 'themoviedb')");
        $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (1, '/tv/Show', 'series', '" . self::NOW . "', '" . self::NOW . "')");
    }

    public function testItTargetsTwoHundredThree(): void
    {
        self::assertSame(203, (new V203EpisodeMap())->targetVersion());
        self::assertNotSame('', (new V203EpisodeMap())->describe());
    }

    public function testAProviderWithEpisodesKeepsThemAndOwesOneMerge(): void
    {
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, episodes_fetched_at, episodes_fit, created_at, updated_at)
            VALUES (1, 3, 'themoviedb', '10', 'source_id', '" . self::NOW . "', 1, '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO metadataprovider_volumes (media_title_id, connection_id, service, season_number, name, fetched_at, created_at, updated_at) VALUES (1, 3, 'themoviedb', 1, 'Book 1', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");

        $this->apply();
        $this->apply();

        self::assertSame([], $this->rows('SELECT id FROM metadataprovider_entry_matches'));
        self::assertSame([['name' => 'Book 1', 'joined' => 0]], $this->rows('SELECT name, joined FROM metadataprovider_volumes'));
        self::assertSame([['provider_id' => '10', 'episodes_fit' => 1, 'episode_map_key' => null]], $this->rows('SELECT provider_id, episodes_fit, episode_map_key FROM metadataprovider_titles'));
        self::assertSame([['job_id' => 0]], $this->rows('SELECT job_id FROM metadata_merge_debts'), 'The next scan builds the map.');
        self::assertNotSame([], $this->rows("SELECT name FROM sqlite_master WHERE name = 'idx_metadataprovider_entries_provider_id'"));
    }

    public function testALibraryWithNoProviderEpisodesOwesNothing(): void
    {
        $this->apply();

        self::assertSame([], $this->rows('SELECT job_id FROM metadata_merge_debts'));
    }

    private function apply(): void
    {
        $applied = (new V203EpisodeMap())->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger);
        self::assertTrue($applied->isSuccess(), $applied->getMessage());
    }
}
