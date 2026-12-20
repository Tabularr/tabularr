<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleAlertRepository;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleListing;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleReads;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleReason;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleSettings;
use App\MediaProcessing\Subtitles\Checks\NewSubtitlesNotifier;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleSource;
use App\MediaProcessing\Subtitles\Checks\SubtitleChecks;
use App\MediaProcessing\Subtitles\Facts\SubtitleContentFactsService;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Jobs\ActiveLibraryScans;
use App\Tasks\System\ReadNewSubtitlesSystemTask;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\SystemTaskLines;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Tasks/System/ReadNewSubtitlesSystemTask.php
 *
 * A run of Read New Subtitles takes no more memory for more rows, because it reads the rows a
 * batch at a time from the database and holds one batch. The doubles the run calls once a batch
 * are plain classes, because a PHPUnit stub with a configured method keeps every call, about 400
 * bytes each, which would grow with the rows. The first run loads what every run reuses, so it is
 * not compared. List Existing Subtitles can list a
 * whole library's subtitles at once, 300,000 rows on a large library, and a run that held every
 * row's id would grow with them. The reads themselves are a stand-in that keeps each row's kinds,
 * so the run walks every row as it does on a server.
 */
final class ReadNewSubtitlesMemoryTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string RULES = 'rules';

    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('rns-memory');
    }

    public function testARunTakesNoMoreMemoryForMoreRows(): void
    {
        $growth = [];
        // The first run loads the classes and the statements, which every later run reuses, so it
        // warms up and is not compared.
        foreach (['warm-up' => 50, 'small' => 2_000, 'large' => 30_000] as $name => $rows) {
            $db = $this->migratedDatabase($name);
            $this->seedRows($db, $rows);
            $task = $this->task($db);
            gc_collect_cycles();
            memory_reset_peak_usage();
            $before = memory_get_usage();
            $result = $task->execute(new TaskExecutionContext(1, TaskKeys::of(ReadNewSubtitlesSystemTask::class), [], [], null), $this->reporter());
            SystemTaskLines::assertLeavesTheCountToTheBar($result);
            $growth[$name] = memory_get_peak_usage() - $before;
            self::assertTrue($result->isSuccess(), $result->getMessage());
            self::assertSame($rows, (int) $db->querySingle('SELECT COUNT(*) FROM runtime.cache_new_subtitle_alerts'), 'The ' . $name . ' run read every row.');
            $db->close();
        }

        self::assertLessThan(
            262_144,
            $growth['large'] - $growth['small'],
            sprintf('A run over 30,000 rows took %d bytes more than a run over 200.', $growth['large'] - $growth['small']),
        );
    }

    /** `$count` waiting subtitle files, each of its own media item, listed one second apart. */
    private function seedRows(SqliteConnection $db, int $count): void
    {
        $statements = [
            "INSERT INTO media_titles (id, title, title_path, created_at, updated_at) VALUES (1, 'Example', '/media/Example', '2026-12-07 00:00:00', '2026-12-07 00:00:00')",
            "WITH RECURSIVE f(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM f WHERE i < {$count})
             INSERT INTO media_items (id, media_title_id, created_at, updated_at) SELECT i, 1, '2026-12-07 00:00:00', '2026-12-07 00:00:00' FROM f",
            "WITH RECURSIVE f(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM f WHERE i < {$count})
             INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
             SELECT i, i, '/media/Example/E' || i || '.en.srt', 'E' || i || '.en.srt', 'srt', 1000, 1748000000, '2026-12-07 00:00:00' FROM f",
            "WITH RECURSIVE f(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM f WHERE i < {$count})
             INSERT INTO media_new_subtitles (id, media_item_id, media_file_id, subtitle_hash, source_kind, reason_kind, listed_at, language)
             SELECT i, i, i, 'hash-' || i, 'scan', 'new', datetime('2026-12-07 00:00:00', '+' || i || ' seconds'), 'EN' FROM f",
        ];
        foreach ($statements as $sql) {
            self::assertTrue($db->exec($sql), $db->lastErrorMsg());
        }
    }

    private function task(SqliteConnection $db): ReadNewSubtitlesSystemTask
    {
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($db);
        $logger = self::createStub(LoggerInterface::class);
        $facts = self::createStub(SubtitleContentFactsService::class);
        $facts->method('rulesKey')->willReturn(self::RULES);

        return new ReadNewSubtitlesSystemTask(
            new NewSubtitleAlertRepository($mainDatabase, $logger, new SqliteRunnerFactory()),
            new ListsEachRow(),
            new KeepsEachRowRead($db),
            $facts,
            self::createStub(NewSubtitlesNotifier::class),
            new NoScanRuns(),
            new \Tests\Support\Tasks\FixedBackgroundRoom(),
            new SystemMonotonicClock(),
            self::createStub(RunOptions::class),
            new ResultHandler($logger),
        );
    }

    private function reporter(): TaskProgressReporter
    {
        return new ReportsNothing();
    }

    private function migratedDatabase(string $name): SqliteConnection
    {
        mkdir($this->tempDir . '/' . $name);
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->tempDir . '/' . $name);
        $db = (new MainDatabase(new SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class)))->getDb();

        $runtime = self::createStub(RuntimeDatabase::class);
        $runtime->method('ensureAttached')->willReturn(Result::success('attached.', LogLevel::Debug)->withCategory('RuntimeDatabase'));
        $cacheSchema = self::createStub(CacheSchema::class);
        $cacheSchema->method('ensure')->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($db);
        (new SchemaMigrator(new SystemMonotonicClock(), $mainDatabase, self::createStub(LoggerInterface::class), $runtime, $cacheSchema, MigrationStates::temporary(), MigrationStates::temporaryLock()))->migrate();
        self::assertTrue($db->exec("ATTACH DATABASE ':memory:' AS runtime"));
        (new RuntimeSchema())->ensure($db);

        return $db;
    }
}

/** Lists the rows a run asks for as subtitle files of one show, keeping no call. */
final class ListsEachRow extends SubtitleChecks
{
    public function __construct() {}

    #[\Override]
    public function settings(): NewSubtitleSettings
    {
        return new NewSubtitleSettings(true, ['EN'], true, false);
    }

    /** No row of the test is a VobSub file that waits for its languages. */
    #[\Override]
    public function readOwedLanguages(callable $goesOn): Result
    {
        return Result::successWithArray(['read' => [], 'unread' => 0]);
    }

    #[\Override]
    public function listingsByIds(array $ids): Result
    {
        return Result::successWithArray(array_map(
            static fn(int $id): NewSubtitleListing => new NewSubtitleListing($id, $id, null, 'E' . $id . '.en.srt', '/media/Example/E' . $id . '.en.srt', NewSubtitleSource::Scan, NewSubtitleReason::New, '', null, 1, 'Example', null, 'series', 1, $id, language: 'EN'),
            $ids,
        ));
    }
}

/** Takes the run's progress and keeps none of it, and no cancel is asked. */
final class ReportsNothing extends TaskProgressReporter
{
    /** @noinspection PhpMissingParentConstructorInspection — nothing below the reporting is used. */
    public function __construct() {}

    /** @param array<string, mixed> $extra */
    #[\Override]
    public function emit(string $status, int $percent, string $message, ?string $currentFile = null, string $logLevel = 'info', array $extra = []): void {}

    #[\Override]
    public function isCancelRequested(): bool
    {
        return false;
    }

    #[\Override]
    public function systemCount(int $checked, int $whole): void {}
}

/** Answers that no library scan runs, keeping no call. */
final class NoScanRuns extends ActiveLibraryScans
{
    public function __construct() {}

    #[\Override]
    public function any(): Result
    {
        return Result::successWithBool(false);
    }
}

/**
 * Keeps each row it is handed as read with no kinds, as the page's reads keep the kinds of the
 * rows they read, in one statement per batch, so the run's memory is its own.
 */
final readonly class KeepsEachRowRead implements NewSubtitleReads
{
    public function __construct(private SqliteConnection $db) {}

    public function readRows(array $listings): array
    {
        $ids = implode(',', array_map(static fn(NewSubtitleListing $listing): int => $listing->id, $listings));
        $this->db->exec('INSERT OR REPLACE INTO runtime.cache_new_subtitle_alerts (new_subtitle_id, subtitle_hash, listed_at, rules_key, alert_kinds)
            SELECT id, subtitle_hash, listed_at, \'rules\', 0 FROM media_new_subtitles WHERE id IN (' . $ids . ')');

        return [];
    }
}
