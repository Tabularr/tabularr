<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\Steps\V300MetadataSourceCounts;
use App\Core\Database\Schema\SchemaDdlOperations;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V300MetadataSourceCounts.php
 *
 * V300 gives each title the column of the sources its details came from, empty, and owes one merge of
 * the library, which fills it. Applying it twice changes nothing more, and a library with no title
 * owes nothing.
 */
final class V300MetadataSourceCountsTest extends LibraryMutationDatabaseTest
{
    private const string NOW = '2026-12-05 12:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        $this->exec('ALTER TABLE media_title_details DROP COLUMN metadata_sources_json');
        // The owed merges had a table of their own until V349OwedWork moved them into the ledger.
        $this->exec('CREATE TABLE scan_owed_merges (job_id INTEGER PRIMARY KEY, owed_at TEXT NOT NULL)');
    }

    public function testItTargetsTwoHundredNinetyEight(): void
    {
        self::assertSame(300, (new V300MetadataSourceCounts())->targetVersion());
        self::assertNotSame('', (new V300MetadataSourceCounts())->describe());
    }

    public function testALibraryKeepsItsRowsAndOwesOneMerge(): void
    {
        $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (1, '/tv/Show', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO media_title_details (media_title_id, studio) VALUES (1, 'AMC')");

        $this->apply();
        $this->apply();

        self::assertSame([['studio' => 'AMC', 'metadata_sources_json' => null]], $this->rows('SELECT studio, metadata_sources_json FROM media_title_details'));
        self::assertSame([['job_id' => 0]], $this->rows('SELECT job_id FROM scan_owed_merges'), 'The next scan merges the library.');
    }

    public function testALibraryWithNoTitleOwesNothing(): void
    {
        $this->apply();

        self::assertSame([], $this->rows('SELECT job_id FROM scan_owed_merges'));
        self::assertCount(1, $this->rows("SELECT name FROM pragma_table_info('media_title_details') WHERE name = 'metadata_sources_json'"));
    }

    private function apply(): void
    {
        self::assertTrue((new V300MetadataSourceCounts())->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger)->isSuccess());
    }
}
