<?php

declare(strict_types=1);

namespace Tests\Unit\Library\FileUse;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\FileUse\FileUseInspector;
use App\Library\FileUse\FileUseState;
use App\Library\FileUse\Probes\DotSiblingProbe;
use App\Library\FileUse\Probes\MtimeRecencyProbe;
use App\Library\FileUse\WriterHandoverRegistry;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileUse\CompletenessInspectors;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The production defect, over the real probe stack: real {@see FileUseInspector},
 * real {@see MtimeRecencyProbe}, real {@see DotSiblingProbe}, real
 * {@see WriterHandoverRegistry}, real files on disk.
 *
 * The observed run (2026-08-23, job #2029, launched by Bazarr's Custom
 * Post-Processing hook through `POST /api/v1/tasks`):
 *
 * ```
 * 04:58:02.874  Starting File(s) Scan:  …/Mother (2025) … -GROUPA.en.srt
 * 04:58:02.883  [MediaFileRepository] No produced row for path.
 * 04:58:02.883  [BatchItemProcessor] Deferred. Modified 0s ago, so it may still
 *               be open for writing (mtime). It will be retried on the next run.
 * 04:58:02.886  Results: (1 Total Files) (0 Checked) (1 Skipped)
 * ```
 *
 * Every tier of the stack declined, correctly, except the one that should have
 * answered:
 *
 *  - self-write custody cannot help. Bazarr wrote the subtitle, not us;
 *  - the completeness inspector abstains. A `.srt` is deliberately not a probeable
 *    container, so there is no tail to decode;
 *  - the handover was not consulted, because it keyed off a hardcoded list of
 *    Servarr `trigger_source` labels and Bazarr's launches carry `bazarr`.
 *
 * Unlike the Servarr case this was not intermittent. Bazarr fires its hook the
 * instant it finishes writing, so the file is ~0s old on every single run: 100%
 * deferral, finalizing as `Completed` with `1 skipped`, which reads like a filter
 * matched nothing.
 *
 * The counterweights below are what stop the fix from degenerating into "exempt
 * any file an API caller mentioned".
 */
final class BazarrLaunchHandoverRegressionTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /**
     * The unchanged skip line for a file nobody vouched for. Anchored, so every
     * word of it is still pinned verbatim.
     *
     * The second count is the one part that cannot be, for the same reason
     * {@see MtimeRecencyProbeTest} pins it this way: the probe reads its own
     * `time()`, so the age it formats is real elapsed wall-clock between this
     * test stamping the fixture's mtime and the probe running. Asserting the
     * literal `0s` made the test a function of which side of a second boundary
     * the run happened to land on. A fixture touched at `X.999` is already
     * `1s` old by the time the probe subtracts, and the run went red for a
     * reason that has nothing to do with the probe (one failure in four
     * consecutive full-suite runs on 2026-09-01; green in isolation). The probe
     * takes no clock dependency to freeze, so the wording is pinned and the
     * digits are left to say whatever the clock said.
     */
    private const string UNVOUCHED_REASON = '/^modified \d+ seconds? ago, so it may still be open for writing$/';

    private string $tempDir = '';

    private WriterHandoverRegistry $handover;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('bazarr');
        $this->handover = new WriterHandoverRegistry();
    }

    /**
     *  The defect. The subtitle Bazarr just wrote, on the run its own hook
     * launched, with the zero-second lag that made this fail every time.
     */
    public function testTheSubtitleTheHookLaunchedThisRunForIsNotReportedInUse(): void
    {
        $path = $this->writtenSubtitle(
            'Mother (2025) {tmdb-9002123} {imdb-tt90046200} [AMZN][CMv1 WEBDL-1080p][EAC3 5.1][8bit][h264] -GROUPA.en.srt',
            writtenSecondsAgo: 0,
        );
        $this->launchedByHook([$path], queuedSecondsAgo: 0);

        $verdict = $this->inspector()->inspect($path);

        self::assertSame(
            FileUseState::Free,
            $verdict->state,
            'Bazarr had finished writing the subtitle before it fired the hook that started this run; '
            . 'verdict was: ' . $verdict->describe(),
        );
    }

    /**
     * The counterweight. An identical-looking hot file in the same directory that
     * the launch did not name, another subtitle still being written, must still
     * read InUse. A declaration covers the paths it names, not the folder.
     */
    public function testAHotSubtitleTheLaunchDidNotNameIsStillReportedInUse(): void
    {
        $named = $this->writtenSubtitle('Mother (2025).en.srt', writtenSecondsAgo: 0);
        $unnamed = $this->writtenSubtitle('Mother (2025).es.srt', writtenSecondsAgo: 0);
        $this->launchedByHook([$named], queuedSecondsAgo: 0);

        $verdict = $this->inspector()->inspect($unnamed);

        self::assertSame(FileUseState::InUse, $verdict->state);
        self::assertStringContainsString('open for writing', $verdict->reason);
    }

    /**
     * The belt, which is what actually makes this safe. Not the trigger label it
     * replaced. A job can wait minutes in the queue behind other work; a write that
     * lands after the launch was recorded is the unaccounted-for writer the probe
     * exists to catch, and a file that is genuinely still being written moves its
     * mtime continuously, so it revokes itself.
     */
    public function testAWriteThatLandedAfterTheLaunchIsStillReportedInUse(): void
    {
        $path = $this->writtenSubtitle('Mother (2025).en.srt', writtenSecondsAgo: 0);
        $this->launchedByHook([$path], queuedSecondsAgo: 600);

        $verdict = $this->inspector()->inspect($path);

        self::assertSame(FileUseState::InUse, $verdict->state);
        // And it says WHY. "Nobody vouched for this" and "someone vouched for it,
        // then something wrote it again" are opposite diagnoses.
        self::assertStringContainsString('after the launch that vouched for it', $verdict->reason);
    }

    /**
     * A launch that named no paths, the whole-library API call, declares nothing,
     * so a hot file it happens to discover is still deferred.
     */
    public function testALaunchThatNamedNoPathsVouchesForNothing(): void
    {
        $path = $this->writtenSubtitle('Mother (2025).en.srt', writtenSecondsAgo: 0);
        $this->handover->initializeFromJob(true, [], DbClock::fromTimestamp(time()));

        self::assertSame(FileUseState::InUse, $this->inspector()->inspect($path)->state);
    }

    /**
     * The pre-fix behavior, pinned: the identical run with nothing declared is
     * exactly the log line this investigation started from. This is what every
     * internal launch (manual, watch, schedule, CLI) still does.
     */
    public function testWithoutTheDeclarationTheFileIsDeferredExactlyAsBefore(): void
    {
        $path = $this->writtenSubtitle('Mother (2025).en.srt', writtenSecondsAgo: 0);
        $this->handover->initializeFromJob(false, [$path], DbClock::fromTimestamp(time()));

        $verdict = $this->inspector()->inspect($path);

        self::assertSame(FileUseState::InUse, $verdict->state);
        self::assertMatchesRegularExpression(self::UNVOUCHED_REASON, $verdict->reason);
    }

    /**
     * A handover vetoes only the mtime probe's recency inference. It is never a
     * blanket "this file is free". Something actively writing beside it still wins.
     */
    public function testAHandoverDoesNotMuteTheOtherProbes(): void
    {
        $path = $this->writtenSubtitle('Mother (2025).en.srt', writtenSecondsAgo: 0);
        $this->launchedByHook([$path], queuedSecondsAgo: 0);

        touch(dirname($path) . DIRECTORY_SEPARATOR . '.' . basename($path));

        $verdict = $this->inspector()->inspect($path);

        self::assertSame(FileUseState::InUse, $verdict->state);
        self::assertStringContainsString('encoder', $verdict->describe());
    }

    /**
     * The directory webhook's half of the same defect.
     *
     * Bazarr's external webhook names the parent folder, not the file, so the launch
     * declares nothing and the subtitle it fired for is 0 s old. A run that starts at
     * once therefore skips the one file the notification was about and finishes
     * `1 skipped`, which is why
     * {@see \App\Web\Controllers\TriggerHookController::bazarrWebhook()} holds its job
     * for {@see SettingsRegistry::WEBHOOK_DIRECTORY_SETTLE_SECONDS} instead.
     */
    public function testAFreshSubtitleUnderTheNotifiedDirectoryIsDeferredWhenTheRunStartsAtOnce(): void
    {
        $subtitle = $this->writtenSubtitle('Mother (2025).en.srt', writtenSecondsAgo: 0);
        $this->launchedByDirectoryWebhook(queuedSecondsAgo: 0);

        $verdict = $this->inspector()->inspect($subtitle);

        self::assertSame(FileUseState::InUse, $verdict->state);
        self::assertMatchesRegularExpression(self::UNVOUCHED_REASON, $verdict->reason);
    }

    /**
     * The same run, started after the wait. The subtitle has settled past the hot window,
     * so the probe releases it with no declaration involved. This is what the wait buys,
     * and it is why the endpoint does not widen the handover to a whole folder.
     */
    public function testTheSameSubtitleIsFreeOnceTheWaitHasPassed(): void
    {
        $subtitle = $this->writtenSubtitle(
            'Mother (2025).en.srt',
            writtenSecondsAgo: SettingsRegistry::WEBHOOK_DIRECTORY_SETTLE_SECONDS,
        );
        $this->launchedByDirectoryWebhook(queuedSecondsAgo: SettingsRegistry::WEBHOOK_DIRECTORY_SETTLE_SECONDS);

        self::assertSame(FileUseState::Free, $this->inspector()->inspect($subtitle)->state);
    }

    /**
     * The counterweight to the wait. A file that is still being written when the delayed
     * run finally starts is hot again, and nothing about the folder having been notified
     * changes that, because the launch vouched for nothing.
     */
    public function testAChildStillBeingWrittenIsProtectedAfterTheWait(): void
    {
        $settled = $this->writtenSubtitle(
            'Mother (2025).en.srt',
            writtenSecondsAgo: SettingsRegistry::WEBHOOK_DIRECTORY_SETTLE_SECONDS,
        );
        $inFlight = $this->writtenSubtitle('Mother (2025).es.srt', writtenSecondsAgo: 0);
        $this->launchedByDirectoryWebhook(queuedSecondsAgo: SettingsRegistry::WEBHOOK_DIRECTORY_SETTLE_SECONDS);

        $inspector = $this->inspector();

        self::assertSame(FileUseState::Free, $inspector->inspect($settled)->state);
        self::assertSame(FileUseState::InUse, $inspector->inspect($inFlight)->state);
    }

    /**
     * The wait is long enough to clear the window it exists to outlast. A margin below
     * the hot window would leave the fresh subtitle deferred on the delayed run too.
     */
    public function testTheWaitOutlastsTheHotWindow(): void
    {
        self::assertGreaterThan(
            SettingsRegistry::FILE_USE_HOT_WINDOW_SECONDS,
            SettingsRegistry::WEBHOOK_DIRECTORY_SETTLE_SECONDS,
        );
    }

    // Harness

    /**
     * The real cost-ordered probe stack, minus the Tdarr probe (no HTTP in a unit
     * test). The repository answers "we never produced this" for every path. The
     * truth for a subtitle Bazarr wrote. So nothing here rides on self-write
     * custody, and a `.srt` is not a probeable container, so the completeness
     * inspector abstains exactly as it does in production.
     */
    private function inspector(): FileUseInspector
    {
        $repository = self::createStub(MediaFileRepository::class);
        $repository->method('findProducedFingerprintByPath')
            ->willReturn(Result::successWithArray([], 'not ours', LogLevel::Debug)->withCategory('test'));

        return new FileUseInspector([
            new MtimeRecencyProbe(
                $repository,
                self::createStub(ResultHandler::class),
                $this->handover,
                self::createStub(LoggerInterface::class),
                CompletenessInspectors::silent(),
                $this->fileUseConfig(),
            ),
            new DotSiblingProbe($this->fileUseConfig()),
        ]);
    }

    private function fileUseConfig(): Config
    {
        $config = self::createStub(Config::class);
        $config->method('settingBool')->willReturn(true);
        $config->method('settingString')->willReturn('.');

        return $config;
    }

    /** Write a real subtitle and stamp the mtime Bazarr's write would have left. */
    private function writtenSubtitle(string $filename, int $writtenSecondsAgo): string
    {
        $path = $this->tempDir . '/' . $filename;
        file_put_contents($path, "1\n00:00:01,000 --> 00:00:02,000\nSubtitle.\n");
        touch($path, time() - $writtenSecondsAgo);
        clearstatcache(true, $path);

        return $path;
    }

    /**
     * The `jobs` row a Bazarr post-processing launch leaves behind, as the task
     * worker reads it back: the handover the endpoint stamped because the call
     * named explicit target paths, those paths, and when the launch was recorded.
     *
     * @param list<string> $targetPaths
     */
    private function launchedByHook(array $targetPaths, int $queuedSecondsAgo): void
    {
        $this->handover->initializeFromJob(
            true,
            $targetPaths,
            DbClock::fromTimestamp(time() - $queuedSecondsAgo),
        );
    }

    /**
     * The `jobs` row a Bazarr external-webhook launch leaves behind: the parent directory
     * as the only target path, and no handover, because a folder cannot certify the files
     * under it.
     */
    private function launchedByDirectoryWebhook(int $queuedSecondsAgo): void
    {
        $this->handover->initializeFromJob(
            false,
            [$this->tempDir],
            DbClock::fromTimestamp(time() - $queuedSecondsAgo),
        );
    }
}
