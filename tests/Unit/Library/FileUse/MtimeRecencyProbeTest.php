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
use App\Library\FileUse\FileUseCause;
use App\Library\FileUse\FileUseState;
use App\Library\FileUse\MediaCompletenessInspector;
use App\Library\FileUse\Probes\MtimeRecencyProbe;
use App\Library\FileUse\WriterHandoverRegistry;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileUse\CompletenessInspectors;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Temp\ReachesLongSharePaths;

/**
 * The backbone writer probe. Driven over REAL files with a stamped mtime rather
 * than a virtual filesystem, because the thing under test is exactly what the
 * OS reports through stat(). A vfs would be asserting the mock.
 *
 * Pins the behaviors the option's honesty depends on: a freshly written file
 * reads busy, a settled file reads free, a modified time up to an hour ahead of
 * the clock, from a share whose clock runs ahead, reads busy, and one farther ahead
 * reads free rather than being frozen out for years. Plus the two
 * custody exceptions, without which a webhook chain's later steps skip the file
 * its earlier step just produced, and an arr's import webhook skips the very file
 * that import handed over.
 */
final class MtimeRecencyProbeTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use ReachesLongSharePaths;

    /**
     * The unchanged skip line for a file nobody vouched for. Anchored, so every
     * word of it is still pinned verbatim.
     *
     * The second count is the one part that cannot be: the probe reads its own
     * `time()`, so the age it formats is real elapsed wall-clock between this
     * test stamping the fixture's mtime and the probe running. Asserting the
     * literal `30s` made the test a function of how busy the machine is. A
     * scheduling delay over a second flips it to `31s` and the run goes red for
     * a reason that has nothing to do with the probe (seen in a full-suite run
     * with other CPU work in flight; green in isolation every time). The probe
     * takes no clock dependency to freeze, so the wording is pinned and the
     * digits are left to say whatever the clock said.
     */
    private const string UNVOUCHED_REASON = '/^modified \d+ seconds? ago, so it may still be open for writing$/';

    private string $file = '';

    private WriterHandoverRegistry $handover;

    protected function setUp(): void
    {
        // A real media EXTENSION, not just a real file: the completeness inspector
        // declines to spawn ffmpeg for anything that is not a container, so a bare
        // tempnam() fixture would silently never reach it and the probe's newest
        // branch would test nothing. Built by hand rather than tempnam()+rename(),
        // which fails on Windows. Tempnam() still holds the file it just made.
        $this->file = $this->createTemporaryDirectory('fuse') . '/fuse.mkv';
        file_put_contents($this->file, 'MEDIA');

        $this->handover = new WriterHandoverRegistry();
    }

    /** Stamp the file's mtime this many seconds into the past (negative = future). */
    private function ageFileBy(int $seconds): void
    {
        touch($this->file, time() - $seconds);
        clearstatcache(true, $this->file);
    }

    /**
     * A probe whose custody lookup returns `$fingerprint`. An empty array meaning
     * "we never produced this file".
     *
     * @param array{file_size: int, file_mtime: int}|array{} $fingerprint
     */
    private function probeWithCustody(array $fingerprint, ?Config $config = null): MtimeRecencyProbe
    {
        /** @var MediaFileRepository&MockObject $repository */
        $repository = self::createStub(MediaFileRepository::class);
        $repository->method('findProducedFingerprintByPath')
            ->willReturn(Result::successWithArray($fingerprint, 'fingerprint', LogLevel::Debug)->withCategory('test'));

        return new MtimeRecencyProbe(
            $repository,
            self::createStub(ResultHandler::class),
            $this->handover,
            self::createStub(LoggerInterface::class),
            CompletenessInspectors::silent(),
            $config,
        );
    }

    /** The probe with no custody record for any path. The pre-custody behavior. */
    private function probeWithoutCustody(): MtimeRecencyProbe
    {
        return $this->probeWithCustody([]);
    }

    /**
     * A settled file on a share path past MAX_PATH reads free, because its modification time
     * is read in the device spelling. Before it, the check said it could not read the time.
     */
    #[Group('long-share-path')]
    public function testASettledFileOnALongSharePathReadsFree(): void
    {
        $local = dirname($this->file);
        $long = self::longFolderName('m') . '/' . self::longFolderName('t');
        $this->requireLongShareSpelling($local);
        $folder = $this->longShareFolder($local, $long);
        file_put_contents($local . '/' . $long . '/fuse.mkv', 'MEDIA');
        touch($local . '/' . $long . '/fuse.mkv', time() - 3600);

        $verdict = $this->probeWithoutCustody()->probe($folder . '/fuse.mkv');

        self::assertFalse($verdict->isInUse() || $verdict->isUnknown(), $verdict->describe());
    }

    public function testAFileModifiedInsideTheHotWindowReadsAsInUse(): void
    {
        $this->ageFileBy(1);

        $verdict = $this->probeWithoutCustody()->probe($this->file);

        self::assertSame(FileUseState::InUse, $verdict->state);
        self::assertStringContainsString('open for writing', $verdict->reason);
        self::assertSame(FileUseCause::RecentModification, $verdict->cause);
    }

    public function testAFileModifiedJustOutsideTheHotWindowReadsAsFree(): void
    {
        $this->ageFileBy(SettingsRegistry::FILE_USE_HOT_WINDOW_SECONDS + 5);

        $verdict = $this->probeWithoutCustody()->probe($this->file);

        self::assertSame(FileUseState::Free, $verdict->state);
    }

    /**
     * A share whose clock runs ahead of the server's stamps a copy in flight with a modified time
     * in the future, so the file counts as still being written until the server's clock passes
     * that time, at 30 seconds ahead and at 10 minutes ahead alike, and its end is not read.
     */
    public function testAModifiedTimeAheadOfTheServersClockCountsAsStillBeingWritten(): void
    {
        foreach ([30, 600] as $ahead) {
            $this->ageFileBy(-$ahead);

            $verdict = $this->probeWithoutCustody()->probe($this->file);

            self::assertSame(FileUseState::InUse, $verdict->state, $ahead . ' s ahead');
            self::assertSame(FileUseCause::RecentModification, $verdict->cause);
            self::assertMatchesRegularExpression('/^modified \d+ seconds ahead of this server\'s clock, so it is taken as still being written$/', $verdict->reason);
        }
    }

    /**
     * A modified time more than {@see MtimeRecencyProbe::FARTHEST_AHEAD_SECONDS} ahead is a wrong
     * time rather than a clock that runs ahead, so the file reads as settled and never waits for
     * a time that may be years away.
     */
    public function testAModifiedTimeFartherAheadThanTheLimitReadsAsSettled(): void
    {
        $this->ageFileBy(-(MtimeRecencyProbe::FARTHEST_AHEAD_SECONDS + 60));

        $verdict = $this->probeWithoutCustody()->probe($this->file);

        self::assertSame(FileUseState::Free, $verdict->state);
    }

    /** A file ahead of the clock that Tabularr itself wrote, and has not changed since, is free. */
    public function testTabularrsOwnFinishedWriteAheadOfTheClockIsFree(): void
    {
        $this->ageFileBy(-30);
        $stat = ['file_size' => (int) filesize($this->file), 'file_mtime' => (int) filemtime($this->file)];

        $verdict = $this->probeWithCustody($stat)->probe($this->file);

        self::assertSame(FileUseState::Free, $verdict->state);
    }

    /**
     * A file ahead of the clock is settled once the server's clock has passed its time and the hot
     * window after it, and not before.
     */
    public function testAFileAheadOfTheClockSettlesTheHotWindowAfterItsTime(): void
    {
        $now = 1_000_000;

        self::assertSame(600 + SettingsRegistry::FILE_USE_HOT_WINDOW_SECONDS, MtimeRecencyProbe::secondsUntilSettled($now + 600, $now));
        self::assertSame(0, MtimeRecencyProbe::secondsUntilSettled($now + MtimeRecencyProbe::FARTHEST_AHEAD_SECONDS + 1, $now));
        self::assertSame(SettingsRegistry::FILE_USE_HOT_WINDOW_SECONDS - 30, MtimeRecencyProbe::secondsUntilSettled($now - 30, $now));
    }

    /**
     * A vanished file is not this probe's call. The caller's own missing-file
     * handling owns that outcome, so claiming "free" (or inventing a skip) would
     * both be wrong.
     */
    public function testAnUnreadableFileReportsUnknownRatherThanGuessing(): void
    {
        $missing = $this->createTemporaryDirectory('fuse-missing') . '/fuse-missing';

        $verdict = $this->probeWithoutCustody()->probe($missing);

        self::assertSame(FileUseState::Unknown, $verdict->state);
    }

    public function testTheModificationTimeCheckCanBeDisabled(): void
    {
        $this->ageFileBy(1);

        $verdict = $this->probeWithCustody([], $this->config([
            'tasks.file_use.mtime_enabled' => false,
        ]))->probe($this->file);

        self::assertSame(FileUseState::Free, $verdict->state);
    }

    // Self-write custody. The app must not skip its own finished output

    /**
     * The production defect this exception exists for: a webhook chain's step N
     * installs a new version, and step N+1, starting milliseconds later, read
     * the fresh mtime as "someone is writing this" and skipped, silently, for the
     * whole 120s window. The write was ours and it had finished.
     */
    public function testAHotFileWeProducedOurselvesReadsAsFree(): void
    {
        $this->ageFileBy(0);
        $mtime = (int) filemtime($this->file);
        $size = (int) filesize($this->file);

        $verdict = $this->probeWithCustody(['file_size' => $size, 'file_mtime' => $mtime])->probe($this->file);

        self::assertSame(
            FileUseState::Free,
            $verdict->state,
            'a file whose recent write was our own completed install is not in use',
        );
    }

    /**
     * Provenance alone is never enough. A file we produced at some point, whose
     * bytes have since changed, is exactly the case where somebody ELSE is
     * writing. The fingerprint mismatch must put the recency rule back in force.
     */
    public function testCustodyIsRevokedWhenTheSizeNoLongerMatches(): void
    {
        $this->ageFileBy(0);
        $mtime = (int) filemtime($this->file);
        $staleSize = (int) filesize($this->file) + 4096;

        $verdict = $this->probeWithCustody(['file_size' => $staleSize, 'file_mtime' => $mtime])->probe($this->file);

        self::assertSame(FileUseState::InUse, $verdict->state);
    }

    public function testCustodyIsRevokedWhenTheMtimeNoLongerMatches(): void
    {
        $this->ageFileBy(0);
        $size = (int) filesize($this->file);
        $staleMtime = (int) filemtime($this->file) - 60;

        $verdict = $this->probeWithCustody(['file_size' => $size, 'file_mtime' => $staleMtime])->probe($this->file);

        self::assertSame(FileUseState::InUse, $verdict->state);
    }

    /**
     * Fail-safe: a broken custody lookup must degrade to the pre-custody answer
     * (defer the file), never to "free".
     */
    public function testAFailedCustodyLookupLeavesTheFileDeferredRatherThanExempt(): void
    {
        $this->ageFileBy(1);

        /** @var MediaFileRepository&MockObject $repository */
        $repository = self::createStub(MediaFileRepository::class);
        $repository->method('findProducedFingerprintByPath')
            ->willReturn(Result::databaseFailure('custody lookup exploded')->withCategory('test'));

        $probe = new MtimeRecencyProbe(
            $repository,
            self::createStub(ResultHandler::class),
            $this->handover,
            self::createStub(LoggerInterface::class),
            CompletenessInspectors::silent(),
        );

        self::assertSame(FileUseState::InUse, $probe->probe($this->file)->state);
    }

    /**
     * The cost fence: custody is asked ONLY on the hot branch. A settled library
     *, the overwhelmingly common case, must stay a pure stat with no database
     * work, which is what lets this check stay on by default.
     */
    public function testASettledFileNeverPaysForACustodyLookup(): void
    {
        $this->ageFileBy(SettingsRegistry::FILE_USE_HOT_WINDOW_SECONDS + 5);

        /** @var MediaFileRepository&MockObject $repository */
        $repository = $this->createMock(MediaFileRepository::class);
        $repository->expects($this->never())->method('findProducedFingerprintByPath');

        $probe = new MtimeRecencyProbe(
            $repository,
            self::createStub(ResultHandler::class),
            $this->handover,
            self::createStub(LoggerInterface::class),
            CompletenessInspectors::silent(),
        );

        self::assertSame(FileUseState::Free, $probe->probe($this->file)->state);
    }

    // Writer handover. The arr import that fired the run had already finished

    /** Declare this run's file as handed over by the launch, recorded `$queuedAgo` seconds ago. */
    private function declareHandover(int $queuedAgo): void
    {
        $this->handover->initializeFromJob(
            true,
            [$this->file],
            DbClock::fromTimestamp(time() - $queuedAgo),
        );
    }

    /**
     * The production defect: a Sonarr import fires the webhook, the webhook
     * launches this task against the file it just imported, and the probe reads
     * the import as a live writer. The lag straddles the window (102s and 117s
     * observed against 120s), so it skipped intermittently and finalized as
     * `Completed: 1 skipped`.
     */
    public function testAHotFileAServarrWebhookHandedOverReadsAsFree(): void
    {
        $this->ageFileBy(117);
        $this->declareHandover(0);

        $verdict = $this->probeWithoutCustody()->probe($this->file);

        self::assertSame(
            FileUseState::Free,
            $verdict->state,
            'the import that launched this run had already finished writing the file',
        );
    }

    /**
     * The cost fence for the case this exception exists for: a handover is
     * run-scoped state, so the fresh file a webhook chain is about to process must
     * be answered without the custody query at all.
     */
    public function testAHandoverAnswersWithoutPayingForTheCustodyQuery(): void
    {
        $this->ageFileBy(117);
        $this->declareHandover(0);

        /** @var MediaFileRepository&MockObject $repository */
        $repository = $this->createMock(MediaFileRepository::class);
        $repository->expects($this->never())->method('findProducedFingerprintByPath');

        $probe = new MtimeRecencyProbe(
            $repository,
            self::createStub(ResultHandler::class),
            $this->handover,
            self::createStub(LoggerInterface::class),
            CompletenessInspectors::silent(),
        );

        self::assertSame(FileUseState::Free, $probe->probe($this->file)->state);
    }

    /**
     * The equality belt inside the probe: a job can wait minutes in the queue, and
     * a write that lands after the arr said it was done is exactly the writer this
     * probe exists to catch.
     */
    public function testAFileWrittenAfterTheHandoverWasDeclaredIsStillInUse(): void
    {
        $this->ageFileBy(0);
        $this->declareHandover(600);

        self::assertSame(FileUseState::InUse, $this->probeWithoutCustody()->probe($this->file)->state);
    }

    /**
     * …and it says so. A revoked handover and a file nobody vouched for are
     * opposite diagnoses. The first means the belt caught a real writer, the
     * second means no declaration reached this run at all, yet both used to
     * produce the same generic line, sending the reader after a wiring bug.
     */
    public function testARevokedHandoverSaysTheWriteLandedAfterTheLaunch(): void
    {
        $this->ageFileBy(0);
        $this->declareHandover(600);

        $verdict = $this->probeWithoutCustody()->probe($this->file);

        self::assertMatchesRegularExpression('/^modified \d+ seconds? ago, after the launch that vouched for it/', $verdict->reason);
    }

    /**
     * The counterpart fence: for a file no launch named, the reason is unchanged,
     * verbatim. It is the line in every existing production log and the one this
     * whole investigation started from.
     */
    public function testTheReasonForAFileNobodyVouchedForIsUnchanged(): void
    {
        $this->ageFileBy(30);

        $verdict = $this->probeWithoutCustody()->probe($this->file);

        self::assertMatchesRegularExpression(self::UNVOUCHED_REASON, $verdict->reason);
    }

    /**
     * The post-deploy proof signal. An admitted file is otherwise indistinguishable
     * from one that was simply outside the window, so a handover that silently
     * stopped working, a re-labeled webhook, two DI instances, would look
     * exactly like a quiet afternoon.
     */
    public function testAnAdmittedHandoverLeavesABreadcrumb(): void
    {
        $this->ageFileBy(117);
        $this->declareHandover(0);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('debug')
            ->with($this->stringContains('Handover admits'));

        /** @var MediaFileRepository&MockObject $repository */
        $repository = self::createStub(MediaFileRepository::class);

        $probe = new MtimeRecencyProbe(
            $repository,
            self::createStub(ResultHandler::class),
            $this->handover,
            $logger,
            CompletenessInspectors::silent(),
        );

        self::assertSame(FileUseState::Free, $probe->probe($this->file)->state);
    }

    // Completeness, when neither writer can be accounted for, ask the FILE

    /**
     * A probe whose custody knows nothing, so the completeness inspector decides.
     */
    private function probeWithCompleteness(
        MediaCompletenessInspector $inspector,
        ?Config $config = null,
        ?\Closure $pause = null,
    ): MtimeRecencyProbe {
        /** @var MediaFileRepository&MockObject $repository */
        $repository = self::createStub(MediaFileRepository::class);
        $repository->method('findProducedFingerprintByPath')
            ->willReturn(Result::successWithArray([], 'not ours', LogLevel::Debug)->withCategory('test'));

        return new MtimeRecencyProbe(
            $repository,
            self::createStub(ResultHandler::class),
            $this->handover,
            self::createStub(LoggerInterface::class),
            $inspector,
            $config,
            $pause ?? static function (float $seconds): void {},
        );
    }

    /**
     * The case recency could never answer: a file nobody vouched for, modified 30
     * seconds ago, whose tail decodes. Somebody finished writing it. A human with
     * an editor, an rsync that completed, and the timestamp cannot tell that from
     * a copy in flight. The file can.
     */
    public function testAHotFileWhoseTailDecodesIsReleased(): void
    {
        $this->ageFileBy(30);

        $verdict = $this->probeWithCompleteness(CompletenessInspectors::reportingComplete())->probe($this->file);

        self::assertSame(
            FileUseState::Free,
            $verdict->state,
            'the file decodes to its declared end, so nothing is still writing it',
        );
    }

    /**
     * And the other direction is now PROOF rather than suspicion. The reason says
     * what was established, not what might be true.
     */
    public function testAHotFileWhoseTailIsMissingIsInUseWithAReasonThatSaysWhy(): void
    {
        $this->ageFileBy(30);

        $verdict = $this->probeWithCompleteness(CompletenessInspectors::reportingIncomplete())->probe($this->file);

        self::assertSame(FileUseState::InUse, $verdict->state);
        self::assertMatchesRegularExpression('/^modified \d+ seconds ago and the end of the file will not decode/', $verdict->reason);
        self::assertStringContainsString('still being written', $verdict->reason);
        self::assertSame(FileUseCause::IncompleteTail, $verdict->cause);
    }

    /**
     * A file whose end decodes is still being written when it grew while the end was decoded,
     * as a transport stream still being copied does, whose header names no length, so the end
     * that is there decodes as an end.
     */
    public function testAHotFileThatGrowsWhileItsEndIsDecodedIsStillBeingWritten(): void
    {
        $this->ageFileBy(30);

        $verdict = $this->probeWithCompleteness(CompletenessInspectors::decodingWhileTheFileGrows($this->file))->probe($this->file);

        self::assertSame(FileUseState::InUse, $verdict->state);
        self::assertSame(FileUseCause::IncompleteTail, $verdict->cause);
        self::assertMatchesRegularExpression('/^modified \d+ seconds ago, and the file grew while it was read, so it is still being written$/', $verdict->reason);
    }

    /**
     * A copy that writes less often than its end takes to decode, as a slow one over a network
     * does, is seen by a second look once the file has been quiet for the look's seconds.
     */
    public function testAFileWrittenJustNowThatGrowsBeforeTheSecondLookIsStillBeingWritten(): void
    {
        $this->ageFileBy(0);
        $waited = [];
        $pause = function (float $seconds) use (&$waited): void {
            $waited[] = $seconds;
            file_put_contents($this->file, 'MORE', FILE_APPEND);
        };

        $verdict = $this->probeWithCompleteness(CompletenessInspectors::reportingComplete(), null, $pause)->probe($this->file);

        self::assertSame(FileUseState::InUse, $verdict->state);
        self::assertSame(FileUseCause::IncompleteTail, $verdict->cause);
        self::assertCount(1, $waited);
        self::assertGreaterThan(0.0, $waited[0]);
        self::assertLessThanOrEqual(MtimeRecencyProbe::QUIET_SECONDS + 1.0, $waited[0]);
    }

    /** A file whose last write was just now and that stays as it was through the look is complete. */
    public function testAFileWrittenJustNowThatStaysQuietIsReleased(): void
    {
        $this->ageFileBy(0);
        $looks = 0;
        $pause = static function (float $seconds) use (&$looks): void {
            $looks++;
        };

        $verdict = $this->probeWithCompleteness(CompletenessInspectors::reportingComplete(), null, $pause)->probe($this->file);

        self::assertSame(FileUseState::Free, $verdict->state);
        self::assertSame(1, $looks);
    }

    /** A file quiet for longer than the look's seconds is not looked at again. */
    public function testAFileQuietForLongerThanTheLookIsNotLookedAtAgain(): void
    {
        $this->ageFileBy(MtimeRecencyProbe::QUIET_SECONDS + 1);
        $pause = static function (float $seconds): void {
            self::fail('A file quiet for longer than the look waits for nothing.');
        };

        self::assertSame(FileUseState::Free, $this->probeWithCompleteness(CompletenessInspectors::reportingComplete(), null, $pause)->probe($this->file)->state);
    }

    /**
     * The fail-safe that keeps every other install working: no ffmpeg, an exotic
     * codec, a timeout, or a spent per-run budget must all leave the pre-probe
     * answer, and its exact wording, untouched.
     */
    public function testAnUnanswerableProbeLeavesTheRecencyAnswerExactlyAsItWas(): void
    {
        $this->ageFileBy(30);

        $verdict = $this->probeWithCompleteness(CompletenessInspectors::silent())->probe($this->file);

        self::assertSame(FileUseState::InUse, $verdict->state);
        self::assertMatchesRegularExpression(self::UNVOUCHED_REASON, $verdict->reason);
    }

    public function testTheCompletenessCheckCanBeDisabled(): void
    {
        $this->ageFileBy(30);

        $verdict = $this->probeWithCompleteness(
            CompletenessInspectors::reportingComplete(),
            $this->config(['tasks.file_use.completeness_enabled' => false]),
        )->probe($this->file);

        self::assertSame(FileUseState::InUse, $verdict->state);
        self::assertMatchesRegularExpression(self::UNVOUCHED_REASON, $verdict->reason);
    }

    /**
     * The cost fence. A settled file is the overwhelmingly common case and must
     * never spawn a process, that is what lets the whole check stay on by default.
     */
    public function testASettledFileNeverPaysForACompletenessProbe(): void
    {
        $this->ageFileBy(SettingsRegistry::FILE_USE_HOT_WINDOW_SECONDS + 5);

        // An inspector that would answer "incomplete" if it were ever consulted:
        // a Free verdict here proves the settled branch returned before reaching it.
        $verdict = $this->probeWithCompleteness(CompletenessInspectors::reportingIncomplete())->probe($this->file);

        self::assertSame(FileUseState::Free, $verdict->state);
    }

    /**
     * Order matters for cost: a handover is an in-memory hash lookup and must win
     * before anything spawns ffmpeg. If the inspector were consulted first, the
     * webhook case, the common one, would pay for a probe it never needed.
     */
    public function testAHandoverIsAnsweredWithoutSpawningACompletenessProbe(): void
    {
        $this->ageFileBy(117);
        $this->declareHandover(0);

        $verdict = $this->probeWithCompleteness(CompletenessInspectors::reportingIncomplete())->probe($this->file);

        self::assertSame(
            FileUseState::Free,
            $verdict->state,
            'the handover settles it; the inspector must not have been reached',
        );
    }

    /**
     * A job whose row carries no declaration vouches for nothing. A manual launch
     * from the UI, a schedule, the CLI, the watcher. Nobody told us a writer had
     * finished with this file, so recency stands.
     */
    public function testAHotFileOnARunThatDeclaredNothingIsStillInUse(): void
    {
        $this->ageFileBy(117);
        $this->handover->initializeFromJob(false, [$this->file], DbClock::fromTimestamp(time()));

        self::assertSame(FileUseState::InUse, $this->probeWithoutCustody()->probe($this->file)->state);
    }

    /** @param array<string, bool> $overrides */
    private function config(array $overrides): Config
    {
        $config = self::createStub(Config::class);
        $config->method('settingBool')->willReturnCallback(
            static fn(string $key): bool => $overrides[$key] ?? SettingsRegistry::defaultBool($key),
        );

        return $config;
    }

    /**
     * A file a run from Edit Subtitles names was written a moment ago, often by the save before,
     * and its task writes it only while its size and modified time are what the dialog read. That
     * comparison takes the place of the wait, so the file reads free without the custody query.
     */
    public function testAHotFileAPlanFromEditSubtitlesNamesReadsFree(): void
    {
        $this->ageFileBy(5);
        $this->handover->admitPlannedFiles([$this->file]);

        /** @var MediaFileRepository&MockObject $repository */
        $repository = $this->createMock(MediaFileRepository::class);
        $repository->expects($this->never())->method('findProducedFingerprintByPath');
        $probe = new MtimeRecencyProbe(
            $repository,
            self::createStub(ResultHandler::class),
            $this->handover,
            self::createStub(LoggerInterface::class),
            CompletenessInspectors::silent(),
        );

        self::assertSame(FileUseState::Free, $probe->probe($this->file)->state);
    }

    /** Every other file of the run, and every run without such a plan, still waits. */
    public function testAHotFileThePlanDoesNotNameStillWaits(): void
    {
        $this->ageFileBy(5);
        $this->handover->admitPlannedFiles([dirname($this->file) . '/other.srt']);

        self::assertSame(FileUseState::InUse, $this->probeWithoutCustody()->probe($this->file)->state);
    }
}
