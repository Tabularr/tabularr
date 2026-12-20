<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Config\SettingsRegistry;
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
use App\Core\Utils\RowCast;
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
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\MigrationStates;
use Tests\Support\SystemTaskLines;
use Tests\Support\Tasks\FixedBackgroundRoom;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Tasks/System/ReadNewSubtitlesSystemTask.php
 *
 * A run of Read New Subtitles waits at its end for the track extractions its reads started, for as
 * long as they keep finishing, so a season whose videos take longer to extract than one wait is
 * read in the same run. A row whose extraction has not ended once nothing finished for a whole wait
 * is left unread, so the next run reads it once its extraction ends, rather than kept as Not Read,
 * which no run would read again. On a lab guest an episode's tracks took about four seconds each to
 * extract over NFS, so a library's first thousand rows wait far longer than one wait.
 */
final class ReadNewSubtitlesExtractionWaitTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private SettableMonotonicClock $clock;
    private SqliteConnection $db;

    private FixedBackgroundRoom $room;

    protected function setUp(): void
    {
        $this->room = new FixedBackgroundRoom();
        $this->clock = new SettableMonotonicClock(0.0);
        $this->db = $this->migratedDatabase($this->createTemporaryDirectory('rns-wait'));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** Twenty-five tracks whose extractions end one every 20 seconds are all read, past the first 300. */
    public function testTheWaitGoesOnWhileExtractionsKeepEnding(): void
    {
        $settle = [];
        for ($id = 1; $id <= 25; $id++) {
            $settle[$id] = $id * 20;
        }
        $this->seedRows(array_keys($settle));

        $result = $this->task(new ExtractsOverTime($this->db, $this->clock, $settle))->execute($this->context(), $this->reporter());
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertGreaterThan(SettingsRegistry::NEW_SUBTITLES_READ_EXTRACTION_WAIT_SECONDS, $this->clock->now());
        self::assertSame(25, $this->kept(), 'Every track was read once its extraction ended.');
        self::assertSame(0, $this->keptAsNotRead());
    }

    /** A track whose extraction never ends is left for the next run, not kept as Not Read. */
    public function testATrackStillWaitingIsLeftForTheNextRun(): void
    {
        $this->seedRows([1, 2]);

        $result = $this->task(new ExtractsOverTime($this->db, $this->clock, [1 => 10, 2 => PHP_INT_MAX]))->execute($this->context(), $this->reporter());
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(1, $this->kept(), 'The track whose extraction ended is read.');
        self::assertSame(0, $this->keptAsNotRead(), 'The track still waiting stays unread, so the next run reads it.');
    }

    /** On a server whose memory holds one run, a run ends for another task and keeps the rows it read. */
    public function testAnotherTaskThatNeedsTheMemoryEndsTheRunAndTheRowsWait(): void
    {
        $this->seedRows([1, 2, 3]);
        $this->room->endsAfter = 0;
        $extracts = new ExtractsOverTime($this->db, $this->clock, [1 => 0, 2 => 0, 3 => 0]);

        $paused = $this->task($extracts)->execute($this->context(), $this->reporter());
        SystemTaskLines::assertLeavesTheCountToTheBar($paused);
        self::assertStringStartsWith('Paused to leave memory for another task. The next run goes on by itself once there is room.', $paused->getMessage());
        self::assertSame(0, $this->keptAsNotRead(), 'A row left waiting is not kept as Not Read.');

        $this->room->endsAfter = -1;
        self::assertTrue($this->task($extracts)->execute($this->context(), $this->reporter())->isSuccess());
        self::assertSame(3, $this->kept(), 'The next run reads the rest.');
    }

    private function kept(): int
    {
        return (int) $this->db->querySingle('SELECT COUNT(*) FROM runtime.cache_new_subtitle_alerts');
    }

    private function keptAsNotRead(): int
    {
        return (int) $this->db->querySingle('SELECT COUNT(*) FROM runtime.cache_new_subtitle_alerts WHERE alert_kinds = -1');
    }

    /** @param list<int> $ids waiting subtitle tracks, each of its own media item */
    private function seedRows(array $ids): void
    {
        self::assertTrue($this->db->exec("INSERT INTO media_titles (id, title, title_path, created_at, updated_at) VALUES (1, 'Example', '/media/Example', '2026-12-07 00:00:00', '2026-12-07 00:00:00')"));
        foreach ($ids as $id) {
            self::assertTrue($this->db->exec("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES ({$id}, 1, '2026-12-07 00:00:00', '2026-12-07 00:00:00')"));
            self::assertTrue($this->db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
                VALUES ({$id}, {$id}, '/media/Example/E{$id}.mkv', 'E{$id}.mkv', 'mkv', 1000, 1748000000, '2026-12-07 00:00:00')"));
            self::assertTrue($this->db->exec("INSERT INTO media_new_subtitles (id, media_item_id, media_file_id, subtitle_hash, source_kind, reason_kind, listed_at, language, track_number)
                VALUES ({$id}, {$id}, {$id}, 'hash-{$id}', 'scan', 'new', '2026-12-07 00:00:00', 'EN', 3)"));
        }
    }

    private function task(NewSubtitleReads $reads): ReadNewSubtitlesSystemTask
    {
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);
        $checks = self::createStub(SubtitleChecks::class);
        $checks->method('settings')->willReturn(new NewSubtitleSettings(true, ['EN'], true, true));
        $checks->method('readOwedLanguages')->willReturn(Result::successWithArray(['read' => [], 'unread' => 0]));
        $checks->method('listingsByIds')->willReturnCallback(static fn(array $ids): Result => Result::successWithArray(array_map(
            static function (mixed $id): NewSubtitleListing {
                $id = RowCast::int($id);

                return new NewSubtitleListing($id, $id, 3, 'E' . $id . '.mkv', '/media/Example/E' . $id . '.mkv', NewSubtitleSource::Scan, NewSubtitleReason::New, '', null, 1, 'Example', null, 'series', 1, $id, language: 'EN');
            },
            $ids,
        )));
        $facts = self::createStub(SubtitleContentFactsService::class);
        $facts->method('rulesKey')->willReturn('rules');
        $scans = self::createStub(ActiveLibraryScans::class);
        $scans->method('any')->willReturn(Result::successWithBool(false));

        return new ReadNewSubtitlesSystemTask(
            new NewSubtitleAlertRepository($mainDatabase, $logger, new SqliteRunnerFactory()),
            $checks,
            $reads,
            $facts,
            self::createStub(NewSubtitlesNotifier::class),
            $scans,
            $this->room,
            $this->clock,
            self::createStub(RunOptions::class),
            new ResultHandler($logger),
            function (int $seconds): void {
                $this->clock->advance($seconds);
            },
        );
    }

    private function context(): TaskExecutionContext
    {
        return new TaskExecutionContext(1, TaskKeys::of(ReadNewSubtitlesSystemTask::class), [], [], null);
    }

    private function reporter(): TaskProgressReporter
    {
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('isCancelRequested')->willReturn(false);

        return $reporter;
    }

    private function migratedDatabase(string $dir): SqliteConnection
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);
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

/**
 * Reads tracks whose extractions end at given seconds of the clock: a track whose extraction has
 * ended is kept with no kinds, and one still extracting is answered as waiting. A caller that
 * passes a second argument asking to keep the waiting rows too gets them kept with the mask -1,
 * which marks a row kept as Not Read, as the run did before it left such rows for the next run.
 */
final readonly class ExtractsOverTime implements NewSubtitleReads
{
    /** @param array<int, int> $settle the second each track's extraction ends, by row id */
    public function __construct(private SqliteConnection $db, private SettableMonotonicClock $clock, private array $settle) {}

    public function readRows(array $listings, bool $keepWaiting = false): array
    {
        $waiting = [];
        foreach ($listings as $listing) {
            $ended = $this->clock->now() >= ($this->settle[$listing->id] ?? 0);
            if (!$ended) {
                $waiting[] = $listing->id;
            }
            if ($ended || $keepWaiting) {
                $this->db->exec('INSERT OR REPLACE INTO runtime.cache_new_subtitle_alerts (new_subtitle_id, subtitle_hash, listed_at, rules_key, alert_kinds)
                    SELECT id, subtitle_hash, listed_at, \'rules\', ' . ($ended ? 0 : -1) . ' FROM media_new_subtitles WHERE id = ' . $listing->id);
            }
        }

        return $waiting;
    }
}
