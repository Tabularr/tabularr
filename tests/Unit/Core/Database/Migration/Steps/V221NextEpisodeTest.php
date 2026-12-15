<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\Steps\V221NextEpisode;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use Tests\Support\BeforeTitleHistory;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\NamesBeforeTableFamilies;

/** V221 adds the next episode's columns, empty, and owes one merge of the library. Applying it twice changes nothing more. */
final class V221NextEpisodeTest extends LibraryMutationDatabaseTest
{
    private const string NOW = '2026-11-25 12:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        NamesBeforeTableFamilies::main($this->db);
        BeforeTitleHistory::main($this->db);
        $this->exec('DROP INDEX idx_media_title_details_next_episode');
        foreach (CurrentSchema::NEXT_EPISODE_COLUMNS as $table => $columns) {
            foreach (array_keys($columns) as $column) {
                $this->exec("ALTER TABLE {$table} DROP COLUMN {$column}");
            }
        }
    }

    public function testItTargetsTwoHundredTwentyOne(): void
    {
        self::assertSame(221, (new V221NextEpisode())->targetVersion());
        self::assertNotSame('', (new V221NextEpisode())->describe());
    }

    public function testALibraryKeepsItsRowsAndOwesOneMerge(): void
    {
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (3, 'tmdb-1', 'TMDB', 'themoviedb')");
        $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (1, '/tv/Show', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO media_title_details (media_title_id, studio) VALUES (1, 'AMC')");
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, episodes_fetched_at, created_at, updated_at) VALUES (1, 3, 'themoviedb', '9', 'search', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");

        $this->apply();
        $this->apply();

        self::assertSame([['studio' => 'AMC', 'next_episode' => null, 'next_episode_fit' => null]], $this->rows('SELECT studio, next_episode, next_episode_fit FROM media_title_details'));
        self::assertSame([['job_id' => 0]], $this->rows('SELECT job_id FROM metadata_merge_debts'), 'The next scan merges the library.');
        self::assertCount(1, $this->rows("SELECT name FROM sqlite_master WHERE name = 'idx_media_title_details_next_episode'"));
    }

    public function testALibraryWithoutAProvidersEpisodesOwesNothing(): void
    {
        $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (1, '/tv/Show', 'series', '" . self::NOW . "', '" . self::NOW . "')");

        $this->apply();

        self::assertSame([], $this->rows('SELECT job_id FROM metadata_merge_debts'));
    }

    private function apply(): void
    {
        self::assertTrue((new V221NextEpisode())->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger)->isSuccess());
    }
}
