<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\Steps\V216EpisodeReviewCounts;
use App\Core\Database\Schema\SchemaDdlOperations;
use Tests\Support\Database\ChangeCountsBeforeV279;
use Tests\Support\Database\EpisodeMapOnTheProviderRow;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\NamesBeforeTableFamilies;

/** V216 adds the two columns, counts none to review where every file fits, and owes the rest a merge. */
final class V216EpisodeReviewCountsTest extends LibraryMutationDatabaseTest
{
    private const string NOW = '2026-11-24 12:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        ChangeCountsBeforeV279::main($this->db);
        NamesBeforeTableFamilies::main($this->db);
        EpisodeMapOnTheProviderRow::main($this->db);
        foreach (['metadataprovider_titles' => 'episodes_to_review', 'mediaserver_entries' => 'shown_episode_event_id'] as $table => $column) {
            $this->exec('ALTER TABLE ' . $table . ' DROP COLUMN ' . $column);
        }
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (3, 'tmdb-3', 'TMDB', 'themoviedb')");
        foreach ([1 => '1', 2 => 'NULL', 3 => '0'] as $id => $fits) {
            $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES ({$id}, '/tv/{$id}', 'series', '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, episodes_at_another, episodes_fit, created_at, updated_at) VALUES ({$id}, 3, 'themoviedb', '{$id}', 'source_id', 4, {$fits}, '" . self::NOW . "', '" . self::NOW . "')");
        }
    }

    public function testASeriesThatFitsHasNoneToReviewAndAnotherWaitsForItsMerge(): void
    {
        $this->apply();
        $this->apply();

        self::assertSame(216, (new V216EpisodeReviewCounts())->targetVersion());
        self::assertNotSame('', (new V216EpisodeReviewCounts())->describe());
        self::assertSame(
            [['episodes_at_another' => 4, 'episodes_to_review' => 0], ['episodes_at_another' => 4, 'episodes_to_review' => null], ['episodes_at_another' => 4, 'episodes_to_review' => null]],
            $this->rows('SELECT episodes_at_another, episodes_to_review FROM metadataprovider_titles ORDER BY media_title_id'),
        );
        self::assertSame([], $this->rows('SELECT shown_episode_event_id FROM mediaserver_entries'));
        self::assertSame([['job_id' => 0]], $this->rows('SELECT job_id FROM metadata_merge_debts'));
    }

    public function testALibraryWhoseSeriesAllFitOwesNoMerge(): void
    {
        $this->exec('DELETE FROM metadataprovider_titles WHERE episodes_fit = 0');
        $this->apply();

        self::assertSame([], $this->rows('SELECT job_id FROM metadata_merge_debts'));
    }

    private function apply(): void
    {
        $applied = (new V216EpisodeReviewCounts())->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger);
        self::assertTrue($applied->isSuccess(), $applied->getMessage());
    }
}
