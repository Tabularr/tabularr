<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Config\AppSettingsRepository;
use App\Core\Database\Migration\Steps\V208MergedTexts;
use App\Core\Database\Migration\Steps\V236TableFamilies;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SharedStrings;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Merge\MetadataMergeService;
use App\Library\Merge\MetadataSourcePrecedence;
use App\Library\Merge\ScanOwedMergeRepository;
use App\Library\Owed\OwedWorkLedger;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Housekeeping\NfoRowSweeper;
use App\Tasks\System\RebuildTitleMetadataSystemTask;
use Tests\Support\Database\ChangeCountsBeforeV279;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\NamesBeforeTableFamilies;
use Tests\Support\Tasks\TaskKeys;

/** V208 adds the merged texts empty, keeps every row, and owes one merge where a library has titles. */
final class V208MergedTextsTest extends LibraryMutationDatabaseTest
{
    private const string NOW = '2026-11-24 12:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        ChangeCountsBeforeV279::main($this->db);
        NamesBeforeTableFamilies::main($this->db);
        foreach (['summary_id', 'tagline', 'original_title', 'countries_json', 'collection'] as $column) {
            $this->exec('ALTER TABLE media_title_details DROP COLUMN ' . $column);
        }
        $this->exec('ALTER TABLE media_volumes DROP COLUMN summary_id');
        $this->exec('ALTER TABLE media_entries DROP COLUMN summary_id');
    }

    public function testItTargetsTwoHundredEight(): void
    {
        self::assertSame(208, (new V208MergedTexts())->targetVersion());
        self::assertNotSame('', (new V208MergedTexts())->describe());
    }

    public function testALibraryKeepsItsRowsAndOwesOneMerge(): void
    {
        $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (1, '/tv/Show', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO media_title_details (media_title_id, studio) VALUES (1, 'AMC')");
        $this->exec("INSERT INTO media_volumes (id, media_title_id, number, name, created_at, updated_at) VALUES (1, 1, 1, 'Book 1', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, name, created_at, updated_at) VALUES (1, 1, 1, 1, 'Pilot', '" . self::NOW . "', '" . self::NOW . "')");

        $this->apply();
        $this->apply();

        self::assertSame([['studio' => 'AMC', 'summary_id' => null, 'tagline' => null, 'original_title' => null, 'countries_json' => null, 'collection' => null]], $this->rows('SELECT studio, summary_id, tagline, original_title, countries_json, collection FROM media_title_details'));
        self::assertSame([['name' => 'Book 1', 'summary_id' => null]], $this->rows('SELECT name, summary_id FROM media_volumes'));
        self::assertSame([['name' => 'Pilot', 'summary_id' => null]], $this->rows('SELECT name, summary_id FROM media_entries'));
        self::assertSame([['job_id' => 0]], $this->rows('SELECT job_id FROM metadata_merge_debts'), 'The next scan merges the library.');
    }

    /** A library that held the providers' plots before the merge read them gets them from the debt alone. */
    public function testTheOwedMergeGivesAnEarlierMergedTitleTheProvidersPlots(): void
    {
        $now = self::NOW;
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (4, 'tmdb-1', 'TMDB', 'themoviedb')");
        $this->exec("INSERT INTO media_titles (id, title_path, title, kind, created_at, updated_at) VALUES (1, '/tv/Show', 'Show', 'series', '{$now}', '{$now}')");
        $this->exec("INSERT INTO media_title_details (media_title_id, studio) VALUES (1, 'AMC')");
        $this->exec("INSERT INTO media_volumes (id, media_title_id, number, name, created_at, updated_at) VALUES (10, 1, 1, 'Book One', '{$now}', '{$now}')");
        $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, name, created_at, updated_at) VALUES (20, 10, 1, 1, 'Pilot', '{$now}', '{$now}')");
        foreach ([1 => 'The title.', 2 => 'The season.', 3 => 'The episode.'] as $id => $text) {
            $this->exec("INSERT INTO shared_strings (id, kind, hash, value) VALUES ({$id}, " . SharedStrings::KIND_OVERVIEW . ', ' . SharedStrings::hash($text) . ", '{$text}')");
        }
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, title, studio, summary_id, tagline, fetched_at, episodes_fetched_at, created_at, updated_at) VALUES (1, 4, 'themoviedb', '9', 'source_id', 'Show', 'AMC', 1, 'One line.', '{$now}', '{$now}', '{$now}', '{$now}')");
        $this->exec("INSERT INTO metadataprovider_volumes (media_title_id, connection_id, service, season_number, name, summary_id, joined, fetched_at, created_at, updated_at) VALUES (1, 4, 'themoviedb', 1, 'Book One', 2, 1, '{$now}', '{$now}', '{$now}')");
        $this->exec("INSERT INTO metadataprovider_entries (media_title_id, connection_id, service, season_number, episode_number, provider_id, name, summary_id, fetched_at, created_at, updated_at) VALUES (1, 4, 'themoviedb', 1, 1, 'e1', 'Pilot', 3, '{$now}', '{$now}', '{$now}')");
        $this->exec("INSERT INTO metadataprovider_entry_matches (media_entry_id, service, state, provider_id, joined, created_at, updated_at) VALUES (20, 'themoviedb', 'sure', 'e1', 1, '{$now}', '{$now}')");

        $this->apply();
        self::assertTrue((new V236TableFamilies())->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger)->isSuccess());
        $moved = (new \App\Core\Database\Migration\Steps\V350OwedWork())->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger);
        self::assertTrue($moved->isSuccess(), $moved->getMessage());

        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturn(Result::successWithArray([]));
        $precedence = new MetadataSourcePrecedence($settings, new ResultHandler($this->logger));
        $debts = new ScanOwedMergeRepository($this->main, $this->logger, $this->factory, new OwedWorkLedger($this->main, $this->logger, $this->factory));
        $merge = new MetadataMergeService($this->main, $this->factory, $precedence, new ResultHandler($this->logger), $this->logger);
        $sweeper = self::createStub(NfoRowSweeper::class);
        $sweeper->method('run')->willReturn(Result::successWithInt(0));
        $mercure = self::createStub(\App\Realtime\Mercure\MercurePublisher::class);
        $mercure->method('publishEvent')->willReturn(\App\Core\Models\Result::success());
        $task = new RebuildTitleMetadataSystemTask($merge, $precedence, $this->logger, $debts, $mercure, new \App\Core\Utils\ResultHandler($this->logger), $sweeper, new \App\Library\Merge\MediaTitleOwedMerges(new \App\Library\Merge\MediaTitleOwedMergeRepository($this->main, $this->logger, $this->factory, new \App\Library\Owed\OwedWorkLedger($this->main, $this->logger, $this->factory)), $merge));
        $repaid = $task->execute(new TaskExecutionContext(12, TaskKeys::of(RebuildTitleMetadataSystemTask::class), [], [], null), self::createStub(TaskProgressReporter::class));

        self::assertTrue($repaid->isSuccess(), $repaid->getMessage());
        self::assertSame([['summary_id' => 1, 'tagline' => 'One line.']], $this->rows('SELECT summary_id, tagline FROM media_title_details'));
        self::assertSame([['name' => 'Book One', 'summary_id' => 2]], $this->rows('SELECT name, summary_id FROM media_volumes'));
        self::assertSame([['name' => 'Pilot', 'summary_id' => 3]], $this->rows('SELECT name, summary_id FROM media_entries'));
        self::assertSame([], $this->rows("SELECT subject_id FROM scan_owed_work_items WHERE reason = 'canonical-merge'"), 'The merge settles the debt, which the rename and V350 carried into the ledger.');
    }

    public function testAnEmptyLibraryOwesNothing(): void
    {
        $this->apply();

        self::assertSame([], $this->rows('SELECT job_id FROM metadata_merge_debts'));
    }

    private function apply(): void
    {
        $applied = (new V208MergedTexts())->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger);
        self::assertTrue($applied->isSuccess(), $applied->getMessage());
    }
}
