<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Models\RunStop;
use App\Core\Models\WorkStops;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleReads;
use App\MediaProcessing\Subtitles\Checks\NewSubtitlesNotifier;
use App\MediaProcessing\Subtitles\Checks\SubtitleChecks;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextCache;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextExtractionLauncher;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextKey;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextManifest;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextStore;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextTrack;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextTrackKind;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparisonRepository;
use App\MediaProcessing\Subtitles\Speech\SpeechAudioTrack;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckKind;
use App\MediaProcessing\Subtitles\Speech\SpeechChecks;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckStore;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckSubject;
use App\MediaProcessing\Subtitles\Speech\SpeechOriginalLanguage;
use App\MediaProcessing\Subtitles\Speech\SpeechProfile;
use App\MediaProcessing\Subtitles\Speech\SpeechProfileAsks;
use App\MediaProcessing\Subtitles\Speech\SpeechProfileFileRead;
use App\MediaProcessing\Subtitles\Speech\SpeechProfileReader;
use App\MediaProcessing\Subtitles\Speech\SpeechProfileRefusal;
use App\MediaProcessing\Subtitles\Speech\SpeechProfiles;
use App\MediaProcessing\Subtitles\Speech\SpeechProfileStore;
use App\MediaProcessing\Subtitles\Timing\SpeechAligner;
use App\Realtime\Mercure\Events\SpeechCheckedEvent;
use App\Realtime\Mercure\Events\SpeechReadProgressEvent;
use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\ActiveLibraryScans;
use App\Tasks\SubtitleChecks\BazarrSpeechSync;
use App\Tasks\SubtitleChecks\SpeechCheckFollowUp;
use App\Tasks\System\ReadSpeechProfilesSystemTask;
use Closure;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Subtitles\CueListLoaderFactory;
use Tests\Support\SystemTaskLines;
use Tests\Support\Tasks\FixedBackgroundRoom;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Read Audio for Subtitle Checks reads the asked videos one at a time, the latest ask first, keeps each
 * profile with its read time, and reads nothing while a library scan runs: a scan that starts
 * between two videos ends the run there, and one that starts during a read ends FFmpeg, and the
 * asks it did not read wait for the next run. FFmpeg is a stand-in here, and the files are real
 * files of a temp folder, so the check that each is the file the scan recorded runs as it does.
 */
final class ReadSpeechProfilesSystemTaskTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private SqliteConnection $db;
    private string $folder;
    private SettableMonotonicClock $clock;
    private SpeechProfileAsks $asks;
    private ?SpeechChecks $checks = null;
    /** @var list<array{string, MercureEvent}> */
    private array $published = [];
    private bool $scanning = false;
    /** @var list<string> the files the stand-in read, in order */
    private array $read = [];
    /** @var (Closure(string): void)|null what the stand-in does in the middle of a read */
    private ?Closure $duringRead = null;
    /** @var array<int, list<array<string, mixed>>> each file's ffprobe streams, by media file id */
    private array $streams = [];
    /** @var list<array{float, float}> what the stand-in reports while it reads: the seconds the clock moves on, then the seconds read */
    private array $readSteps = [];
    /** @var (Closure(int): void)|null what happens while the run waits for an extraction */
    private ?Closure $whilePaused = null;

    private FixedBackgroundRoom $room;

    /** @var array<string, Result<never>> What the reader answers instead for a step a time limit ended. */
    private array $stopped = [];

    protected function setUp(): void
    {
        $this->room = new FixedBackgroundRoom();
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec("ATTACH DATABASE ':memory:' AS runtime");
        (new RuntimeSchema())->ensure($this->db);
        \Tests\Support\RuntimeOwedWorkViews::createWithLedger($this->db);
        $this->db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, media_item_id INTEGER, file_path TEXT NOT NULL, file_size INTEGER NOT NULL, file_mtime INTEGER NOT NULL, deleted_at TEXT)');
        $this->db->exec('CREATE TABLE media_items (id INTEGER PRIMARY KEY, media_title_id INTEGER NOT NULL)');
        $this->db->exec('CREATE TABLE metadataprovider_titles (id INTEGER PRIMARY KEY, media_title_id INTEGER NOT NULL, original_language TEXT, original_language_code TEXT)');
        $this->db->exec('CREATE TABLE media_title_details (media_title_id INTEGER PRIMARY KEY, original_language TEXT)');
        $this->folder = $this->createTemporaryDirectory('speech-profiles');
        $this->clock = new SettableMonotonicClock();
        foreach ([1, 2, 3] as $id) {
            $this->video($id, [['codec_name' => 'eac3', 'channels' => 6, 'channel_layout' => '5.1(side)', 'tags' => ['language' => 'eng']]]);
        }
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** The subtitle a person looked at last is read first, so it never waits behind a backlog. */
    public function testTheLatestAskIsReadFirstAndEachProfileIsKept(): void
    {
        $this->askAt(1, '2026-12-09 10:00:00');
        $this->askAt(3, '2026-12-09 10:05:00');
        $this->askAt(2, '2026-12-09 10:02:00');

        $message = $this->runTask();

        self::assertSame('', $message);
        self::assertSame(['3.mkv', '2.mkv', '1.mkv'], $this->read);
        self::assertSame(3, (int) $this->db->querySingle('SELECT COUNT(*) FROM runtime.cache_speech_profiles'));
        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM owed_speech_profiles'));
        self::assertSame(1_500, (int) $this->db->querySingle('SELECT read_ms FROM runtime.cache_speech_profiles WHERE media_file_id = 3'), 'The read time is kept.');
        self::assertSame('center', $this->db->querySingle('SELECT channel FROM runtime.cache_speech_profiles WHERE media_file_id = 3'));
    }

    /** A check that waits for its video's profile runs as soon as the profile is read, and its step hears that it ended. */
    public function testAWaitingCheckRunsOnceItsProfileIsRead(): void
    {
        $subtitle = $this->folder . '/1.en.srt';
        file_put_contents($subtitle, "1\n00:00:01,000 --> 00:00:02,000\nHello.\n");
        clearstatcache();
        $subject = new SpeechCheckSubject(1, '100:1', 'en', $subtitle, filesize($subtitle) . ':' . filemtime($subtitle));
        $task = $this->task(self::createStub(RunOptions::class), null);
        self::assertNotNull($this->checks);
        self::assertTrue($this->checks->ask($subject)->isSuccess());

        $result = $task->execute($this->context(), $this->reporter());
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame('Checked 1 subtitle against the audio.', $outcome->message);
        self::assertSame(SpeechCheckKind::TooFewLines, $this->checks->known([$subject])[$subject->key()]->check->kind(), 'One line is too few to line up.');
        self::assertSame([['/subtitles/speech/1', SpeechCheckedEvent::class]], array_map(static fn(array $sent): array => [$sent[0], $sent[1]::class], $this->published));
    }

    /**
     * A run keeps taking the waiting checks while it finds a full batch to settle, so a backlog of
     * more checks than one batch holds, as the update to the rule for parts that cross leaves, is
     * settled in one run rather than one batch for each start of the task.
     */
    public function testARunSettlesEveryWaitingCheckWhenMoreWaitThanOneBatchHolds(): void
    {
        $task = $this->task(self::createStub(RunOptions::class), null);
        self::assertNotNull($this->checks);
        $subjects = [];
        for ($n = 0; $n <= SpeechChecks::RUN_BATCH; $n++) {
            $subtitle = $this->folder . '/1.' . $n . '.en.srt';
            file_put_contents($subtitle, "1\n00:00:01,000 --> 00:00:02,000\nHello.\n");
            clearstatcache();
            $subjects[] = $subject = new SpeechCheckSubject(1, '100:1', 'en', $subtitle, filesize($subtitle) . ':' . filemtime($subtitle));
            self::assertTrue($this->checks->ask($subject)->isSuccess());
        }

        $result = $task->execute($this->context(), $this->reporter());
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame('Checked 201 subtitles against the audio.', $outcome->message);
        self::assertSame('', $this->checks->owedState()->getValue(), 'No check waits for the next run.');
        self::assertCount(SpeechChecks::RUN_BATCH + 1, $this->checks->known($subjects));
    }

    public function testALibraryScanThatStartsBetweenTwoVideosEndsTheRun(): void
    {
        $this->askAt(1, '2026-12-09 10:00:00');
        $this->askAt(2, '2026-12-09 10:02:00');
        $this->duringRead = function (): void {
            $this->scanning = true;
        };

        $message = $this->runTask();

        self::assertSame('Paused for a library scan. The next run goes on after the scan.', $message);
        self::assertSame(['2.mkv'], $this->read);
        self::assertSame(1, $this->asks->next()->getValue()?->mediaFileId, 'The other ask waits for the next run.');
    }

    /** On a server whose memory holds one run, a run ends for another task and keeps the profiles it read. */
    public function testAnotherTaskThatNeedsTheMemoryEndsTheRunAndTheAskWaits(): void
    {
        $this->askAt(1, '2026-12-09 10:00:00');
        $this->askAt(2, '2026-12-09 10:02:00');
        $this->duringRead = function (): void {
            $this->room->endsAfter = 0;
        };

        self::assertSame('Paused to leave memory for another task. The next run goes on by itself once there is room.', $this->runTask());
        self::assertSame(['2.mkv'], $this->read);
        self::assertSame(1, $this->asks->next()->getValue()?->mediaFileId, 'The other ask waits for the next run.');

        $this->room->endsAfter = -1;
        $this->duringRead = null;
        $this->runTask();
        self::assertSame(['2.mkv', '1.mkv'], $this->read, 'The next run goes on with the ask the first one left.');
    }

    /** A read takes minutes on a film, so a scan that starts during one ends FFmpeg rather than wait for it. */
    public function testALibraryScanThatStartsDuringAReadEndsItAndTheAskWaits(): void
    {
        $this->askAt(1, '2026-12-09 10:00:00');
        $this->duringRead = function (): void {
            $this->scanning = true;
        };
        $stopsAsked = 0;

        $message = $this->runTask(function (Closure $shouldStop) use (&$stopsAsked): bool {
            for ($i = 0; $i < 10; $i++) {
                $this->clock->advance(1);
                $stopsAsked++;
                if ($shouldStop()) {
                    return true;
                }
            }

            return false;
        });

        self::assertSame('Paused for a library scan. The next run goes on after the scan.', $message);
        self::assertLessThanOrEqual(3, $stopsAsked, 'The scan is noticed within two seconds of the read.');
        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM runtime.cache_speech_profiles'));
        self::assertSame(1, $this->asks->next()->getValue()?->mediaFileId, 'The ask waits for the next run.');
    }

    /** A read of a film goes on to its end for another task, because ending it costs the minutes it took. */
    public function testAReadUnderWayEndsForAnotherTaskOnlyWhenTheMemoryIsNearlyGone(): void
    {
        $this->askAt(1, '2026-12-09 10:00:00');
        $read = function (Closure $shouldStop): bool {
            $this->room->endsAfter = 0;
            $this->clock->advance(10);

            return $shouldStop() === true;
        };

        $this->room->endsMidFile = true;
        self::assertSame('Paused to leave memory for another task. The next run goes on by itself once there is room.', $this->runTask($read));
        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM runtime.cache_speech_profiles'));

        $this->room->endsAfter = -1;
        $this->room->endsMidFile = false;
        $this->runTask($read);
        self::assertSame(1, (int) $this->db->querySingle('SELECT COUNT(*) FROM runtime.cache_speech_profiles'));
    }

    public function testNothingIsReadWhileAScanRuns(): void
    {
        $this->askAt(1, '2026-12-09 10:00:00');
        $this->scanning = true;

        self::assertSame('Paused for a library scan. The next run goes on after the scan.', $this->runTask());
        self::assertSame([], $this->read);
    }

    /** A Japanese film with only its English dub is refused once, with the reason kept, and not read again. */
    public function testAVideoWithOnlyDubsIsRefusedAndNotReadAgain(): void
    {
        $this->video(1, [['codec_name' => 'aac', 'channels' => 2, 'channel_layout' => 'stereo', 'tags' => ['language' => 'eng']]]);
        $this->db->exec("INSERT INTO media_items (id, media_title_id) VALUES (1, 1)");
        $this->db->exec("UPDATE media_files SET media_item_id = 1 WHERE id = 1");
        $this->db->exec("INSERT INTO metadataprovider_titles (media_title_id, original_language, original_language_code) VALUES (1, 'Japanese', 'ja')");
        $this->askAt(1, '2026-12-09 10:00:00');

        self::assertSame('Tabularr could not read the audio of 1 video whose audio is only dubbed.', $this->runTask());
        self::assertSame([], $this->read);
        self::assertSame(SpeechProfileRefusal::OnlyDubs->value, $this->db->querySingle('SELECT refused_kind FROM owed_speech_profiles'));
        self::assertSame('', $this->runTask());
    }

    /** A read a time limit ended says nothing about the video, so no refusal is kept and the ask waits. */
    public function testAReadATimeLimitEndedLeavesTheAskWaiting(): void
    {
        $this->askAt(1, '2026-12-09 10:00:00');
        foreach (['tracks', 'read'] as $step) {
            $this->stopped = [$step => Result::commandFailure('Not started')->withFailureReason(RunStop::TimeLimit)];

            $result = $this->task(self::createStub(RunOptions::class), null)->execute($this->context(), $this->reporter());

            self::assertSame(RunStop::TimeLimit, WorkStops::in($result), $step);
            self::assertSame(1, (int) $this->db->querySingle('SELECT COUNT(*) FROM owed_speech_profiles WHERE refused_kind IS NULL'), $step);
        }
    }

    /** A file that changed on its drive since the last scan is left for the scan, so no profile is kept for the wrong file. */
    public function testAFileThatChangedSinceTheScanIsNotRead(): void
    {
        $this->askAt(1, '2026-12-09 10:00:00');
        file_put_contents($this->folder . '/1.mkv', 'a longer video than the scan saw');

        self::assertSame('Tabularr could not read the audio of 1 video whose file changed since the last library scan.', $this->runTask());
        self::assertSame([], $this->read);
        self::assertSame(SpeechProfileRefusal::FileChanged->value, $this->db->querySingle('SELECT refused_kind FROM owed_speech_profiles'));
    }

    /** A file that is not there is no changed file, so the reason kept and the closing line both say it was not found. */
    public function testAFileThatIsNotThereIsSaidSo(): void
    {
        $this->askAt(1, '2026-12-09 10:00:00');
        $this->askAt(2, '2026-12-09 10:01:00');
        unlink($this->folder . '/1.mkv');
        unlink($this->folder . '/2.mkv');

        self::assertSame('Tabularr could not read the audio of 2 videos whose files were not found.', $this->runTask());
        self::assertSame([], $this->read);
        self::assertSame(2, (int) $this->db->querySingle("SELECT COUNT(*) FROM owed_speech_profiles WHERE refused_kind = '" . SpeechProfileRefusal::FileMissing->value . "'"));
    }

    /** A run that could not read videos for different reasons counts each reason. */
    public function testTheClosingLineCountsEachReason(): void
    {
        $this->video(1, [['codec_name' => 'aac', 'channels' => 2, 'channel_layout' => 'stereo', 'tags' => ['language' => 'eng']]]);
        $this->db->exec("INSERT INTO media_items (id, media_title_id) VALUES (1, 1)");
        $this->db->exec("UPDATE media_files SET media_item_id = 1 WHERE id = 1");
        $this->db->exec("INSERT INTO metadataprovider_titles (media_title_id, original_language, original_language_code) VALUES (1, 'Japanese', 'ja')");
        foreach ([1, 2, 3] as $id) {
            $this->askAt($id, '2026-12-09 10:0' . $id . ':00');
        }
        unlink($this->folder . '/2.mkv');

        self::assertSame('Tabularr could not read the audio of 2 videos: 1 whose audio is only dubbed and 1 whose file was not found.', $this->runTask());
    }

    /**
     * A file replaced while FFmpeg reads it keeps no profile, because the speech read may hold the
     * old file, the new one, or a mix of both, and the next scan records the new file.
     */
    public function testAFileReplacedDuringItsReadKeepsNoProfile(): void
    {
        $this->askAt(1, '2026-12-09 10:00:00');
        $this->duringRead = function (string $path): void {
            file_put_contents($path, 'the video that replaced the one the scan saw, longer');
            clearstatcache();
        };

        $this->runTask();

        self::assertSame(['1.mkv'], $this->read);
        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM runtime.cache_speech_profiles'));
        self::assertSame(SpeechProfileRefusal::FileChanged->value, $this->db->querySingle('SELECT refused_kind FROM owed_speech_profiles'));
    }

    /**
     * An ask made again from another audio track in the second the read of the first ask began
     * stays when that read ends, so the track a person chose is read in its turn.
     */
    public function testAnAskFromAnotherTrackMadeInTheSecondOfAReadStays(): void
    {
        $this->video(1, [
            ['codec_name' => 'eac3', 'channels' => 6, 'channel_layout' => '5.1(side)', 'tags' => ['language' => 'eng']],
            ['codec_name' => 'aac', 'channels' => 2, 'channel_layout' => 'stereo', 'tags' => ['language' => 'eng', 'title' => 'Second']],
        ]);
        $this->askAt(1, '2026-12-09 10:00:00');
        $this->duringRead = function (): void {
            if ($this->read !== []) {
                return;
            }
            self::assertTrue($this->asks->ask(1, 'en', 1)->isSuccess());
            $this->db->exec("UPDATE owed_speech_profiles SET asked_at = '2026-12-09 10:00:00'");
        };

        $this->runTask();

        self::assertSame(1, (int) $this->db->querySingle('SELECT audio_stream FROM runtime.cache_speech_profiles WHERE media_file_id = 1'), 'The ask that stayed is read in the same run.');
    }

    /**
     * A run that found nothing to do is not notable, as a quiet run of Get Recent Changes from
     * Managers and Servers is not, so it adds no row to the Events page, and a run that read a
     * video is.
     */
    public function testARunThatFoundNothingToDoIsNotNotable(): void
    {
        $quiet = $this->task(self::createStub(RunOptions::class), null)->execute($this->context(), $this->reporter());
        SystemTaskLines::assertLeavesTheCountToTheBar($quiet);

        self::assertTrue($quiet->isSuccess(), $quiet->getMessage());
        $outcome = $quiet->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame('', $outcome->message);
        self::assertFalse($outcome->notable());
        self::assertSame(LogLevel::Debug, $quiet->getLogLevel());

        $this->askAt(1, '2026-12-09 10:00:00');
        $read = $this->task(self::createStub(RunOptions::class), null)->execute($this->context(), $this->reporter());
        SystemTaskLines::assertLeavesTheCountToTheBar($read);
        self::assertTrue($read->isSuccess(), $read->getMessage());
        $readOutcome = $read->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $readOutcome);
        self::assertTrue($readOutcome->notable());
    }

    /**
     * While FFmpeg reads a long film, the video's topic hears how many whole minutes of how many
     * are read: the first at once, then only when a whole minute more is read and five seconds
     * have passed, so a Sync to Audio step that waits says how far the read got.
     */
    public function testAReadTellsTheMinutesReadOfTheMinutesTheTrackPlays(): void
    {
        $this->video(1, [['codec_name' => 'eac3', 'channels' => 6, 'channel_layout' => '5.1(side)', 'tags' => ['language' => 'eng', 'DURATION' => '00:43:00.000000000']]]);
        $this->askAt(1, '2026-12-09 10:00:00');
        $this->readSteps = [[0, 10.0], [1, 70.0], [5, 130.0], [5, 135.0], [5, 200.0]];

        self::assertSame('', $this->runTask());

        $progress = array_values(array_filter($this->published, static fn(array $sent): bool => $sent[1] instanceof SpeechReadProgressEvent));
        self::assertSame(
            [['/subtitles/speech/1', 0, 43], ['/subtitles/speech/1', 2, 43], ['/subtitles/speech/1', 3, 43]],
            array_map(static fn(array $sent): array => [$sent[0], $sent[1]->toArray()['read_minutes'], $sent[1]->toArray()['total_minutes']], $progress),
        );
    }

    /**
     * A check of a track inside a video starts the extraction of the video's tracks, and the run
     * waits for it and runs the check when it ends, so no later run is started only to look at
     * the check again, which left a row on the Task Dashboard each time.
     */
    public function testACheckOfATrackWaitsForItsExtractionInTheSameRun(): void
    {
        $subject = new SpeechCheckSubject(1, '100:1', 'en', null, '', 2, 'u2');
        $task = $this->task(self::createStub(RunOptions::class), null);
        self::assertNotNull($this->checks);
        self::assertTrue($this->checks->ask($subject)->isSuccess());
        $pauses = 0;
        $this->whilePaused = function (int $seconds) use (&$pauses): void {
            $this->clock->advance($seconds);
            if (++$pauses === 2) {
                $this->extract(1, 2, "1\n00:00:01,000 --> 00:00:02,000\nHello.\n");
            }
        };

        $result = $task->execute($this->context(), $this->reporter());
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame('Checked 1 subtitle against the audio.', $outcome->message);
        self::assertSame(2, $pauses, 'The run looked again until the extraction ended.');
        self::assertSame('', $this->checks->owedState()->getValue(), 'No check waits for a later run.');
    }

    public function testADryRunReadsNothing(): void
    {
        $this->askAt(1, '2026-12-09 10:00:00');
        $options = self::createStub(RunOptions::class);
        $options->method('isDryRun')->willReturn(true);

        $result = $this->task($options, null)->execute($this->context(), $this->reporter());
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isNoOp());
        self::assertSame([], $this->read);
    }

    /**
     * Runs the task and answers its closing line.
     *
     * @param (Closure(Closure(): bool): bool)|null $whileReading What the stand-in FFmpeg does with the stop question; true ends the read.
     */
    private function runTask(?Closure $whileReading = null): string
    {
        $result = $this->task(self::createStub(RunOptions::class), $whileReading)->execute($this->context(), $this->reporter());
        SystemTaskLines::assertLeavesTheCountToTheBar($result);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);

        return $outcome->message;
    }

    /** @param (Closure(Closure(): bool): bool)|null $whileReading */
    private function task(RunOptions $options, ?Closure $whileReading): ReadSpeechProfilesSystemTask
    {
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);
        $handler = new ResultHandler($logger);
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturnMap([['speech_profiles.keep_days', 90], ['speech_profiles.max_mb', 1024]]);
        $this->asks = new SpeechProfileAsks($main, $logger, new SqliteRunnerFactory(), new \App\Library\Owed\OwedWorkLedger($main, $logger, new SqliteRunnerFactory()));
        $store = new SpeechProfileStore($main, $logger, new SqliteRunnerFactory(), $config);
        $languages = new LanguageUtils();

        $reader = $this->createStub(SpeechProfileReader::class);
        $reader->method('tracks')->willReturnCallback(function (string $path) use ($languages): Result {
            if (isset($this->stopped['tracks'])) {
                return $this->stopped['tracks'];
            }
            $streams = $this->streams[(int) basename($path, '.mkv')];
            $tracks = [];
            foreach ($streams as $index => $stream) {
                $tracks[] = SpeechAudioTrack::fromFfprobeStream($stream, $index, $languages);
            }

            return Result::successWithArray($tracks);
        });
        $reader->method('read')->willReturnCallback(function (string $path, SpeechAudioTrack $track, Closure $shouldStop, ?Closure $onRead = null) use ($whileReading): Result {
            if (isset($this->stopped['read'])) {
                return $this->stopped['read'];
            }
            foreach ($this->readSteps as [$advance, $seconds]) {
                $this->clock->advance($advance);
                if ($onRead !== null) {
                    $onRead($seconds);
                }
            }
            if ($this->duringRead !== null) {
                ($this->duringRead)($path);
            }
            if ($whileReading !== null && $whileReading($shouldStop)) {
                return Result::noOp('Stopped.', LogLevel::Info);
            }
            $this->read[] = basename($path);
            $this->clock->advance(1.5);

            return Result::successWithObject(new SpeechProfile(str_repeat("\x80", 6_000), -10.0, $track, $track->channel()));
        });
        $fileRead = new SpeechProfileFileRead($reader, new SpeechOriginalLanguage($main, $logger, new SqliteRunnerFactory(), $languages), $store, $this->asks, $this->clock, $logger, $handler);
        $scans = self::createStub(ActiveLibraryScans::class);
        $scans->method('any')->willReturnCallback(fn(): Result => Result::successWithBool($this->scanning));

        $profiles = new SpeechProfiles($store, $this->asks, $languages, $config, $handler);
        $launcher = self::createStub(EmbeddedTextExtractionLauncher::class);
        $launcher->method('launch')->willReturn(Result::success('Queued.'));
        $this->checks = new SpeechChecks(
            new SpeechCheckStore($main, $logger, new SqliteRunnerFactory()),
            $profiles,
            CueListLoaderFactory::real(),
            new EmbeddedTextCache(new EmbeddedTextStore($this->folder), $launcher, $handler, $logger),
            new SpeechAligner(),
            $languages,
            $config,
            $handler,
            $logger,
        );
        $publisher = $this->createStub(MercurePublisher::class);
        $publisher->method('publishEvent')->willReturnCallback(function (string $topic, MercureEvent $event): Result {
            $this->published[] = [$topic, $event];

            return Result::success();
        });
        $comparisons = self::createStub(SubtitleComparisonRepository::class);
        $comparisons->method('deleteOfVideo')->willReturn(Result::success());
        $subtitleChecks = self::createStub(SubtitleChecks::class);
        $subtitleChecks->method('listingsOfVideos')->willReturn(Result::successWithArray([]));
        $followUp = new SpeechCheckFollowUp(
            $subtitleChecks,
            self::createStub(NewSubtitleReads::class),
            self::createStub(NewSubtitlesNotifier::class),
            $comparisons,
            $publisher,
            $handler,
            new BazarrSpeechSync($config, self::createStub(TaskHandler::class), new TaskRegistry(), $handler, $logger),
        );

        return new ReadSpeechProfilesSystemTask($this->asks, $fileRead, $profiles, $this->checks, $followUp, $scans, $this->room, $this->clock, $options, $handler, $publisher, function (int $seconds): void {
            self::assertNotNull($this->whilePaused, 'The run waits only for an extraction it started.');
            ($this->whilePaused)($seconds);
        });
    }

    /** @param list<array<string, mixed>> $streams */
    private function video(int $id, array $streams): void
    {
        $path = $this->folder . '/' . $id . '.mkv';
        if (!is_file($path)) {
            file_put_contents($path, str_repeat('v', 100 * $id));
        }
        clearstatcache();
        $this->db->exec(sprintf(
            "INSERT OR REPLACE INTO media_files (id, file_path, file_size, file_mtime) VALUES (%d, '%s', %d, %d)",
            $id,
            str_replace("'", "''", $path),
            filesize($path),
            filemtime($path),
        ));
        $this->streams[$id] = $streams;
    }

    /** Writes a finished extraction of the video with one text track at the stream order given. */
    private function extract(int $id, int $order, string $text): void
    {
        $store = new EmbeddedTextStore($this->folder);
        $key = EmbeddedTextKey::forFile($id, $this->folder . '/' . $id . '.mkv');
        self::assertNotNull($key);
        self::assertTrue($store->ensureEntryDirectory($key));
        $track = new EmbeddedTextTrack($order, 'u' . $order, 'S_TEXT/UTF8', EmbeddedTextTrackKind::Text, 't' . $order . '.srt', 'srt');
        file_put_contents($store->trackPath($key, $track), $text);
        self::assertTrue($store->writeManifest(EmbeddedTextManifest::fromExtraction($key, [$track], 1))->isSuccess());
    }

    private function askAt(int $id, string $at): void
    {
        $asked = (new SpeechProfileAsks($this->mainOf(), self::createStub(LoggerInterface::class), new SqliteRunnerFactory(), new \App\Library\Owed\OwedWorkLedger($this->mainOf(), self::createStub(LoggerInterface::class), new SqliteRunnerFactory())))->ask($id, 'en', null);
        self::assertTrue($asked->isSuccess());
        $this->db->exec("UPDATE owed_speech_profiles SET asked_at = '" . $at . "' WHERE media_file_id = " . $id);
    }

    private function mainOf(): MainDatabase
    {
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);

        return $main;
    }

    private function context(): TaskExecutionContext
    {
        return new TaskExecutionContext(1, TaskKeys::of(ReadSpeechProfilesSystemTask::class), [], [], null);
    }

    private function reporter(): TaskProgressReporter
    {
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('isCancelRequested')->willReturn(false);

        return $reporter;
    }
}
