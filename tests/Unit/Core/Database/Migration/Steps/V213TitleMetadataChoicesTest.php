<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\Steps\V213TitleMetadataChoices;
use App\Core\Database\Schema\SchemaDdlOperations;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\NamesBeforeTableFamilies;

/**
 * V213 adds the table of a title's metadata choices and the columns that show them, empty, and owes
 * one merge of the library. Applying it twice changes nothing more.
 */
final class V213TitleMetadataChoicesTest extends LibraryMutationDatabaseTest
{
    private const string NOW = '2026-11-24 12:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        NamesBeforeTableFamilies::main($this->db);
        $this->exec('DROP TABLE media_title_metadata_choices');
        $this->exec('ALTER TABLE media_title_details DROP COLUMN first_source');
        $this->exec('ALTER TABLE media_title_details DROP COLUMN metadata_choices_json');
    }

    public function testItTargetsTwoHundredThirteen(): void
    {
        self::assertSame(213, (new V213TitleMetadataChoices())->targetVersion());
        self::assertNotSame('', (new V213TitleMetadataChoices())->describe());
    }

    public function testALibraryKeepsItsRowsAndOwesOneMerge(): void
    {
        $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (1, '/tv/Show', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO media_title_details (media_title_id, studio) VALUES (1, 'AMC')");

        $this->apply();
        $this->exec("INSERT INTO media_title_metadata_choices (media_title_id, first_source, chosen_at) VALUES (1, 'plex', '" . self::NOW . "')");
        $this->apply();

        self::assertSame([['media_title_id' => 1, 'first_source' => 'plex', 'use_original_title' => null]], $this->rows('SELECT media_title_id, first_source, use_original_title FROM media_title_metadata_choices'));
        self::assertSame([['studio' => 'AMC', 'first_source' => null, 'metadata_choices_json' => null]], $this->rows('SELECT studio, first_source, metadata_choices_json FROM media_title_details'));
        self::assertSame([['job_id' => 0]], $this->rows('SELECT job_id FROM metadata_merge_debts'), 'The next scan merges the library.');
    }

    public function testALibraryWithNoTitlesOwesNothing(): void
    {
        $this->apply();

        self::assertSame([], $this->rows('SELECT job_id FROM metadata_merge_debts'));
    }

    private function apply(): void
    {
        self::assertTrue((new V213TitleMetadataChoices())->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger)->isSuccess());
    }
}
