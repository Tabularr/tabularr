<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Processors;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Exceptions\CommandException;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\FileUse\FileUseCause;
use App\Library\FileUse\FileUseInspector;
use App\Library\FileUse\FileUseProbe;
use App\Library\FileUse\FileUseVerdict;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\HardLinkGuard;
use App\Tasks\Batch\Contracts\RelocatesSourcesInterface;
use App\Tasks\Batch\Locking\FileMutationClaim;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Contracts\Task;
use App\Tasks\Jobs\TaskQueueRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TitleTagPolicyFixture;

/**
 * The per-file mutation lock is written only when a task has decided a change
 * will happen. The task calls {@see AbstractBatchProcessor::claimFileForMutation()}
 * right before its first mutating operation, and the framework releases in the
 * per-item finally. Checking whether a change is needed must never write a claim.
 *
 * These tests drive the real `processBatch()` with one item and observe a real
 * {@see FileMutationClaim} over a mocked {@see TaskQueueRepository}.
 *
 * A mutating task that decides to mutate claims once and releases once. A mutating
 * task that decides nothing is needed performs zero claim writes, so evaluation is
 * free. Dry runs never claim, even when the task calls the helper. A claim held
 * past the timeout resolves the item failed, with no release. A file that vanished
 * between decision and claim resolves evaluated and still releases through the finally.
 */
final class AbstractBatchProcessorMutatesFilesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testDecidedMutationClaimsOnceAndReleasesOnce(): void
    {
        $queueRepository = $this->createMock(TaskQueueRepository::class);
        $queueRepository->expects($this->once())
            ->method('tryClaimFileForProcessing')
            ->with(7, 42, __FILE__)
            ->willReturn(Result::successWithBool(true, 'claimed'));
        $queueRepository->expects($this->once())
            ->method('releaseFileClaim')
            ->with(7, 42, __FILE__)
            ->willReturn(Result::successWithInt(1, 'released'));

        $task = new ClaimingFixtureTask(...$this->deps());
        $task->decideToMutate = true;

        $outcome = $this->runSingleItemBatch($task, $queueRepository, itemPath: __FILE__);

        $this->assertNotNull($outcome);
        $this->assertTrue($outcome->changed, 'the mutation outcome must survive the claim path');
    }

    public function testARepeatedClaimReusesTheLockAndReleasesOnce(): void
    {
        $repo = $this->createMock(TaskQueueRepository::class);
        $repo->expects(self::once())->method('tryClaimFileForProcessing')->with(7, 42, __FILE__)
            ->willReturn(Result::successWithBool(true));
        $repo->expects(self::once())->method('releaseFileClaim')->with(7, 42, __FILE__)
            ->willReturn(Result::successWithInt(1));
        $task = new ClaimingFixtureTask(...$this->deps());
        $task->decideToMutate = true;
        $task->repeatClaim = true;
        $outcome = $this->runSingleItemBatch($task, $repo, __FILE__);
        self::assertSame(true, $outcome?->changed);
    }

    public function testADirectMutationHasNoJobBoundClaimBackend(): void
    {
        $task = new ClaimingFixtureTask(...$this->deps());
        $task->decideToMutate = true;
        $result = $task->processItem(new TaskRunFile(__FILE__));
        self::assertSame([true, true], [$result->isSuccess(), $result->getValue()->changed]);
    }

    /** The install compares the file with this, so a file replaced while the tool ran is never installed over. */
    public function testADecidedMutationNotesTheFileAsTheToolWillReadIt(): void
    {
        $file = $this->createTemporaryDirectory('claim-stamp') . '/Episode.mkv';
        file_put_contents($file, 'as read');
        $item = new TaskRunFile($file);
        $task = new ClaimingFixtureTask(...$this->deps());
        $task->decideToMutate = true;

        self::assertTrue($task->processItem($item)->isSuccess());
        self::assertTrue((bool) $item->originalAsRead()?->matches(\App\Core\Files\FileStamp::of($file)));
    }

    public function testAClaimTimeoutKeepsItsReasonAndNeverMutates(): void
    {
        $repo = $this->createMock(TaskQueueRepository::class);
        $repo->expects(self::once())->method('tryClaimFileForProcessing')->with(7, 42, __FILE__)
            ->willReturn(Result::successWithBool(false));
        $repo->expects(self::never())->method('releaseFileClaim');
        $task = new ClaimingFixtureTask(...$this->deps());
        $task->decideToMutate = true;
        $outcome = $this->runSingleItemBatch($task, $repo, __FILE__);
        self::assertSame(
            [true, false, 'Another task kept the file locked for 0 s', 'media_file_id 42'],
            [$outcome?->isFailed(), $outcome?->changed, $outcome?->report?->summary, $outcome?->report?->details[0]->text ?? ''],
            'the file id is output, so every file the lock held groups under one cause',
        );
    }

    public function testADeadlineFailureReleasesTheClaimAndTheNextFileRuns(): void
    {
        $clock = new \Tests\Support\Clock\SettableMonotonicClock();
        $deadline = new \App\Tasks\Execution\TaskDeadline($clock);
        $deadline->beginBatchRun(0, 5);
        $repo = $this->createMock(TaskQueueRepository::class);
        $repo->expects($this->exactly(2))->method('tryClaimFileForProcessing')->willReturn(Result::successWithBool(true));
        $repo->expects($this->exactly(2))->method('releaseFileClaim')->willReturn(Result::successWithInt(1));
        $task = new ClaimingFixtureTask(...$this->deps());
        $task->decideToMutate = true;
        $calls = 0;
        $task->afterClaim = static function () use ($clock, &$calls): Result {
            if (++$calls === 1) {
                $clock->advance(5);
                return Result::commandFailure('stopped')->withFailureReason(\App\Core\Models\FileStop::TimeLimit);
            }
            return Result::successWithObject(ProcessOutcome::evaluated());
        };
        $files = [new TaskRunFile(__FILE__), new TaskRunFile(__FILE__)];
        $batch = new BatchContext($files);
        $batch->setDeadline($deadline);
        $batch->setFileMutationClaim(new FileMutationClaim($repo, self::createStub(LoggerInterface::class), 7, $deadline));
        $task->processBatch($batch);
        self::assertSame(2, $calls);
        self::assertTrue($batch->getOutcome($files[0])?->isFailed());
        self::assertSame('Stopped after 5 seconds, the time limit per file.', $batch->getOutcome($files[0])->report?->summary);
        self::assertTrue($batch->getOutcome($files[1])?->isEvaluated());
    }

    /**
     * A title folder is renamed before its files are looked at one by one. A run that reaches its
     * time limit during the rename says what the rename did, and not that the files were not reached.
     */
    public function testAResultSetBeforeTheFilesOutlastsTheRunsTimeLimit(): void
    {
        $clock = new \Tests\Support\Clock\SettableMonotonicClock();
        $deadline = new \App\Tasks\Execution\TaskDeadline($clock);
        $deadline->beginBatchRun(5, 0);
        $task = new ClaimingFixtureTask(...$this->deps());
        $task->before = static function (BatchContext $batch) use ($clock): void {
            $batch->setOutcome($batch->getTaskRunFiles()[0], ProcessOutcome::changed());
            $clock->advance(5);
        };
        $files = [new TaskRunFile(__FILE__), new TaskRunFile(__FILE__)];
        $batch = new BatchContext($files);
        $batch->setDeadline($deadline);

        $task->processBatch($batch);

        self::assertTrue($batch->getOutcome($files[0])?->changed);
        self::assertSame(\App\Tasks\Batch\Results\FileReport::REASON_RUN_TIME_LIMIT, $batch->getOutcome($files[1])?->report?->summary);
    }

    public function testEvaluationOnlyPerformsZeroClaimWrites(): void
    {
        $queueRepository = $this->createMock(TaskQueueRepository::class);
        $queueRepository->expects($this->never())->method('tryClaimFileForProcessing');
        $queueRepository->expects($this->never())->method('releaseFileClaim');

        $task = new ClaimingFixtureTask(...$this->deps());
        $task->decideToMutate = false;

        $outcome = $this->runSingleItemBatch($task, $queueRepository, itemPath: __FILE__);

        $this->assertNotNull($outcome);
        $this->assertTrue($outcome->isEvaluated(), 'a no-change evaluation resolves evaluated with zero claim writes');
    }

    /**
     * A policy added after the run started refuses the change at its claim, with or without a
     * job, and the file is skipped with the policy's name.
     */
    public function testAProtectedFileIsRefusedBeforeTheClaim(): void
    {
        $queueRepository = $this->createMock(TaskQueueRepository::class);
        $queueRepository->expects($this->never())->method('tryClaimFileForProcessing');
        $fixture = new TitleTagPolicyFixture();
        $fixture->protect(__FILE__);

        foreach ([$queueRepository, null] as $backend) {
            $task = new ClaimingFixtureTask(...$this->deps());
            $task->decideToMutate = true;
            $mutated = false;
            $task->afterClaim = static function () use (&$mutated): Result {
                $mutated = true;

                return Result::successWithObject(ProcessOutcome::evaluated());
            };
            $file = new TaskRunFile(__FILE__);
            $batch = new BatchContext([$file]);
            $batch->setTitleTagPolicies($fixture->service);
            if ($backend !== null) {
                $batch->setFileMutationClaim(new FileMutationClaim($backend, self::createStub(LoggerInterface::class), 7, new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock())));
            }
            $task->processBatch($batch);

            $outcome = $batch->getOutcome($file);
            self::assertSame(['Keep it', 'Protected by the safety policy "Keep it"', false], [$outcome?->protectedBy, $outcome?->report?->summary, $mutated]);
            self::assertTrue($outcome?->isSkipped());
        }
    }

    /** A link's change lands in the file it leads to, so that file's policy decides too. */
    public function testALinkToAProtectedFileIsRefused(): void
    {
        $folder = str_replace('\\', '/', (string) realpath($this->createTemporaryDirectory('claim-protected')));
        mkdir($folder . '/real');
        file_put_contents($folder . '/real/Movie.mkv', 'bytes');
        if (!@symlink($folder . '/real', $folder . '/linked')) {
            self::markTestSkipped('This account cannot create a link.');
        }
        $fixture = new TitleTagPolicyFixture();
        $fixture->protect($folder . '/real/Movie.mkv');
        $task = new ClaimingFixtureTask(...$this->deps());
        $task->decideToMutate = true;
        $file = new TaskRunFile($folder . '/linked/Movie.mkv');
        $batch = new BatchContext([$file]);
        $batch->setTitleTagPolicies($fixture->service);

        $task->processBatch($batch);

        self::assertSame('Keep it', $batch->getOutcome($file)?->protectedBy);
    }

    public function testDryRunNeverClaimsEvenWhenTaskCallsTheHelper(): void
    {
        $queueRepository = $this->createMock(TaskQueueRepository::class);
        $queueRepository->expects($this->never())->method('tryClaimFileForProcessing');
        $queueRepository->expects($this->never())->method('releaseFileClaim');

        $task = new ClaimingFixtureTask(...$this->deps(dryRun: true));
        $task->decideToMutate = true;

        $this->runSingleItemBatch($task, $queueRepository, itemPath: __FILE__);
    }

    public function testClaimHeldPastTimeoutResolvesItemFailedWithoutRelease(): void
    {
        $queueRepository = $this->createMock(TaskQueueRepository::class);
        // Another live worker holds the file; the zero-second timeout expires
        // immediately, so acquire fails without ever planting our marker.
        $queueRepository->method('tryClaimFileForProcessing')
            ->willReturn(Result::successWithBool(false, 'held elsewhere'));
        $queueRepository->expects($this->never())->method('releaseFileClaim');

        $task = new ClaimingFixtureTask(...$this->deps());
        $task->decideToMutate = true;

        $outcome = $this->runSingleItemBatch($task, $queueRepository, itemPath: __FILE__);

        $this->assertNotNull($outcome);
        $this->assertTrue($outcome->isFailed(), 'a claim timeout must resolve the item failed, never silently dropped');
        // The failure's message rides along as the report, so the task monitor shows the
        // reason under the file without the per-file log.
        $this->assertNotNull($outcome->report);
        $this->assertNotSame('', $outcome->report->summary);
    }

    public function testFileVanishedAfterDecisionResolvesEvaluatedAndStillReleases(): void
    {
        $queueRepository = $this->createMock(TaskQueueRepository::class);
        $queueRepository->expects($this->once())
            ->method('tryClaimFileForProcessing')
            ->willReturn(Result::successWithBool(true, 'claimed'));
        // The stale-decision guard leaves the claim registered, so the per-item
        // finally must still release it.
        $queueRepository->expects($this->once())
            ->method('releaseFileClaim')
            ->willReturn(Result::successWithInt(1, 'released'));

        $task = new ClaimingFixtureTask(...$this->deps());
        $task->decideToMutate = true;

        $missingPath = __DIR__ . '/definitely-missing-' . uniqid('', true) . '.mkv';
        $outcome = $this->runSingleItemBatch($task, $queueRepository, itemPath: $missingPath);

        $this->assertNotNull($outcome);
        $this->assertTrue(
            $outcome->isEvaluated(),
            'a file mutated away between decision and claim resolves evaluated — the next run re-evaluates it',
        );
        $this->assertSame(FileReport::REASON_GONE_BEFORE_CHANGE, $outcome->report?->summary);
    }

    public function testALinkWhoseTargetMovedEarlierInTheRunIsStillClaimedAndMutated(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Creating a symbolic link needs a privilege the Windows development host does not hold.');
        }
        $link = $this->createTemporaryDirectory('claim-link') . '/E16.mkv';
        symlink('E01.mkv', $link);
        $repo = $this->createMock(TaskQueueRepository::class);
        $repo->expects(self::once())->method('tryClaimFileForProcessing')->willReturn(Result::successWithBool(true));
        $repo->expects(self::once())->method('releaseFileClaim')->willReturn(Result::successWithInt(1));
        $task = new ClaimingFixtureTask(...$this->deps());
        $task->decideToMutate = true;

        $outcome = $this->runSingleItemBatch($task, $repo, itemPath: $link);

        self::assertSame(true, $outcome?->changed);
    }

    /**
     * A file whose folder an earlier item renamed is claimed where it is now. It has moved
     * already, so its use is not asked, and a deferral would leave its row at the old path.
     */
    public function testAFileAnEarlierItemMovedIsClaimedWhereItIsNowWithoutAUseCheck(): void
    {
        $dir = $this->createTemporaryDirectory('claim-relocated');
        file_put_contents($dir . '/e2.mkv', 'video');
        $repo = $this->createMock(TaskQueueRepository::class);
        $repo->expects(self::once())->method('tryClaimFileForProcessing')->willReturn(Result::successWithBool(true));
        $repo->expects(self::once())->method('releaseFileClaim')->willReturn(Result::successWithInt(1));
        $task = new RelocatingFixtureTask(...$this->deps(checkUse: true));
        $task->relocations = [$dir . '/gone/e2.mkv' => $dir . '/e2.mkv'];
        $probe = new StubProbe(FileUseVerdict::inUse('mtime', 'modified 1s ago', FileUseCause::RecentModification));

        $outcome = $this->runSingleItemBatch($task, $repo, itemPath: $dir . '/gone/e2.mkv', inspector: new FileUseInspector([$probe]));

        self::assertSame(true, $outcome?->changed);
        self::assertSame([], $probe->paths);
    }

    /** A file the change moves with this one defers it when in use, and the report names it. */
    public function testAFileInUseThatMovesWithTheItemDefersIt(): void
    {
        $dir = $this->createTemporaryDirectory('claim-moves-with');
        file_put_contents($dir . '/e1.mkv', 'one');
        file_put_contents($dir . '/e2.mkv', 'two');
        $repo = self::createStub(TaskQueueRepository::class);
        $repo->method('tryClaimFileForProcessing')->willReturn(Result::successWithBool(true));
        $repo->method('releaseFileClaim')->willReturn(Result::successWithInt(1));
        $task = new RelocatingFixtureTask(...$this->deps(checkUse: true));
        $task->alsoChanges = [$dir . '/e2.mkv'];
        $probe = new PerPathProbe([$dir . '/e2.mkv' => FileUseVerdict::inUse('Plex', 'Plex is playing it', FileUseCause::Playback, 'plex')]);

        $outcome = $this->runSingleItemBatch($task, $repo, itemPath: $dir . '/e1.mkv', inspector: new FileUseInspector([$probe]));

        self::assertNotNull($outcome);
        self::assertFalse($outcome->changed);
        self::assertSame(FileUseCause::Playback, $outcome->deferredCause);
        self::assertSame('Deferred: "e2.mkv" changes with it: Plex is playing it', $outcome->report?->summary);
        self::assertSame([$dir . '/e1.mkv', $dir . '/e2.mkv'], $probe->paths);
    }

    // The write-time in-use recheck

    /**
 * checkItem() answers "is anyone writing this?" when the batch is admitted,
 * which in a season-sized batch is minutes before the last file is touched.
 * A writer that arrives inside that window would otherwise be discovered by
 * overwriting its work, so the question is re-asked at the last instruction
 * before the mutation. A positive answer aborts it.
 */
    public function testAWriterArrivingAfterAdmissionAbortsTheMutationAtClaimTime(): void
    {
        $queueRepository = $this->createMock(TaskQueueRepository::class);
        $queueRepository->expects($this->once())
            ->method('tryClaimFileForProcessing')
            ->willReturn(Result::successWithBool(true, 'claimed'));
        // The claim was planted before the recheck ran, so it must still release.
        $queueRepository->expects($this->once())
            ->method('releaseFileClaim')
            ->willReturn(Result::successWithInt(1, 'released'));

        $task = new ClaimingFixtureTask(...$this->deps(checkUse: true));
        $task->decideToMutate = true;

        $outcome = $this->runSingleItemBatch(
            $task,
            $queueRepository,
            itemPath: __FILE__,
            inspector: new FileUseInspector([
                new StubProbe(FileUseVerdict::inUse('mtime', 'modified 1s ago', FileUseCause::RecentModification)),
            ]),
        );

        $this->assertNotNull($outcome);
        $this->assertTrue(
            $outcome->isSkipped(),
            'a file left alone because someone else is writing it is SKIPPED — the next run must retry it, '
            . 'which an "evaluated" resolution would not convey',
        );
        $this->assertFalse($outcome->changed, 'the mutation must not have run');
        $this->assertSame(FileUseCause::RecentModification, $outcome->deferredCause);
        $this->assertSame('Deferred: modified 1s ago (mtime)', $outcome->report?->summary);
    }

    public function testAHardLinkSkipIsDeferredAsHardLinkedWithoutAFileUseCheck(): void
    {
        $queueRepository = self::createStub(TaskQueueRepository::class);
        $queueRepository->method('tryClaimFileForProcessing')->willReturn(Result::successWithBool(true, 'claimed'));
        $queueRepository->method('releaseFileClaim')->willReturn(Result::successWithInt(1, 'released'));

        $task = new ClaimingFixtureTask(...$this->deps());
        $task->decideToMutate = true;
        $task->afterClaim = static fn(): Result => HardLinkGuard::deferral(Result::fileInUseNoOp('it has 2 hard links'));

        $outcome = $this->runSingleItemBatch($task, $queueRepository, itemPath: __FILE__);

        $this->assertNotNull($outcome);
        $this->assertTrue($outcome->isSkipped());
        $this->assertTrue($outcome->isDeferred());
        $this->assertSame(FileUseCause::HardLink, $outcome->deferredCause);
        $this->assertSame('Deferred: hard-linked', $outcome->report?->summary);
    }

    public function testAFreeVerdictAtClaimTimeLetsTheMutationProceed(): void
    {
        $queueRepository = self::createStub(TaskQueueRepository::class);
        $queueRepository->method('tryClaimFileForProcessing')->willReturn(Result::successWithBool(true, 'claimed'));
        $queueRepository->method('releaseFileClaim')->willReturn(Result::successWithInt(1, 'released'));

        $task = new ClaimingFixtureTask(...$this->deps(checkUse: true));
        $task->decideToMutate = true;

        $outcome = $this->runSingleItemBatch(
            $task,
            $queueRepository,
            itemPath: __FILE__,
            inspector: new FileUseInspector([new StubProbe(FileUseVerdict::free('mtime'))]),
        );

        $this->assertNotNull($outcome);
        $this->assertTrue($outcome->changed);
    }

    /**
 * An Unknown at claim time proceeds, matching the admission-time policy: the
 * local probes still answered, and refusing to mutate anything because one
 * ancillary source is unreachable would be a worse failure than the risk.
 */
    public function testAnUnknownVerdictAtClaimTimeStillProceeds(): void
    {
        $queueRepository = self::createStub(TaskQueueRepository::class);
        $queueRepository->method('tryClaimFileForProcessing')->willReturn(Result::successWithBool(true, 'claimed'));
        $queueRepository->method('releaseFileClaim')->willReturn(Result::successWithInt(1, 'released'));

        $task = new ClaimingFixtureTask(...$this->deps(checkUse: true));
        $task->decideToMutate = true;

        $outcome = $this->runSingleItemBatch(
            $task,
            $queueRepository,
            itemPath: __FILE__,
            inspector: new FileUseInspector([new StubProbe(FileUseVerdict::unknown('Tdarr', 'no answer'))]),
        );

        $this->assertNotNull($outcome);
        $this->assertTrue($outcome->changed);
    }

    /**
 * The option is the user's escape hatch, so it must silence the recheck too.
 * Otherwise turning "check file in use" off would still pay for the probes at
 * write time, and be skipped by them.
 */
    public function testTheRecheckIsSkippedEntirelyWhenTheOptionIsOff(): void
    {
        $queueRepository = self::createStub(TaskQueueRepository::class);
        $queueRepository->method('tryClaimFileForProcessing')->willReturn(Result::successWithBool(true, 'claimed'));
        $queueRepository->method('releaseFileClaim')->willReturn(Result::successWithInt(1, 'released'));

        $task = new ClaimingFixtureTask(...$this->deps(checkUse: false));
        $task->decideToMutate = true;

        $probe = new StubProbe(FileUseVerdict::inUse('mtime', 'modified 1s ago'));
        $outcome = $this->runSingleItemBatch(
            $task,
            $queueRepository,
            itemPath: __FILE__,
            inspector: new FileUseInspector([$probe]),
        );

        $this->assertNotNull($outcome);
        $this->assertTrue($outcome->changed, 'with the option off the mutation runs regardless');
        $this->assertSame(0, $probe->calls, 'and costs nothing');
    }

    // The runtime half of MutatingTaskMustClaimRule

    /**
 * The PHPStan rule is the build-time fence. A mutating task's processItem()
 * must mention claimFileForMutation(). It cannot see which branch the call
 * sits on, so a task that claims inside an `if` it does not take still
 * passes the build and then mutates a file with no lock held. Two workers
 * on the same file, last writer wins, no symptom anywhere.
 *
 * This is the runtime half that catches that. A mutating task that reports a
 * durable change without a live claim is announced by name, and the item is
 * still resolved normally. The warning reports. It never fails a user's run
 * over a framework contract.
 */
    public function testAChangeReportedWithoutAClaimIsAnnouncedByName(): void
    {
        $logger = new SpyLogger();
        $queueRepository = $this->createMock(TaskQueueRepository::class);
        $queueRepository->expects($this->never())->method('tryClaimFileForProcessing');

        $task = new UnclaimingFixtureTask(...$this->deps(logger: $logger));

        $outcome = $this->runSingleItemBatch($task, $queueRepository, itemPath: __FILE__);

        $this->assertNotNull($outcome);
        $this->assertTrue($outcome->changed, 'the item still resolves normally - this warns, it does not fail');
        $this->assertSame(
            [UnclaimingFixtureTask::class . ' changed "' . __FILE__ . '" without claimFileForMutation(). The mutation runs unserialized.'],
            $this->warnings($logger),
        );
    }

    /**
 * The four gates that make the warning silent, each on its own. Every one of
 * them is a case where no claim is expected, so warning would train people to
 * ignore the line, which is the only failure mode a warning has.
 *
 * @param array{dryRun?: bool, safeTask?: bool, noBackend?: bool, noChange?: bool} $situation
 */
    #[DataProvider('situationsThatOweNoClaim')]
    public function testNoWarningWhereNoClaimIsOwed(string $why, array $situation): void
    {
        $logger = new SpyLogger();
        $queueRepository = self::createStub(TaskQueueRepository::class);
        $queueRepository->method('tryClaimFileForProcessing')->willReturn(Result::successWithBool(true, 'claimed'));
        $queueRepository->method('releaseFileClaim')->willReturn(Result::successWithInt(1, 'released'));

        $deps = $this->deps(dryRun: $situation['dryRun'] ?? false, logger: $logger);
        $task = ($situation['safeTask'] ?? false)
            ? new UnclaimingSafeFixtureTask(...$deps)
            : new UnclaimingFixtureTask(...$deps);
        if ($task instanceof UnclaimingFixtureTask && ($situation['noChange'] ?? false)) {
            $task->reportChanged = false;
        }

        $this->runSingleItemBatch(
            $task,
            $queueRepository,
            itemPath: __FILE__,
            withClaimBackend: !($situation['noBackend'] ?? false),
        );

        $this->assertSame([], $this->warnings($logger), $why);
    }

    /**
 * @return iterable<string, array{string, array{dryRun?: bool, safeTask?: bool, noBackend?: bool, noChange?: bool}}>
 */
    public static function situationsThatOweNoClaim(): iterable
    {
        yield 'dry run' => ['a dry run changes nothing, so it owes no claim', ['dryRun' => true]];
        yield 'file-safe task' => ['a task that declares it does not mutate files owes no claim', ['safeTask' => true]];
        yield 'no claim backend' => ['a job-less run has nothing to claim against', ['noBackend' => true]];
        yield 'nothing changed' => ['an evaluation that changed nothing owes no claim', ['noChange' => true]];
    }

    /** A task that did claim is silent. */
    public function testATaskThatClaimedProperlyIsNotWarnedAbout(): void
    {
        $logger = new SpyLogger();
        $queueRepository = self::createStub(TaskQueueRepository::class);
        $queueRepository->method('tryClaimFileForProcessing')->willReturn(Result::successWithBool(true, 'claimed'));
        $queueRepository->method('releaseFileClaim')->willReturn(Result::successWithInt(1, 'released'));

        $task = new ClaimingFixtureTask(...$this->deps(logger: $logger));
        $task->decideToMutate = true;

        $this->runSingleItemBatch($task, $queueRepository, itemPath: __FILE__);

        $this->assertSame([], $this->warnings($logger));
    }

    /**
 * The release is in the per-item `finally`, so it happens on every exit,
 * including the one nobody planned. A collaborator that raises after the
 * claim is planted must not leave the row 'processing'. It would stay that
 * way until the ghost-job sweep notices, and every later run of any task
 * defers that file in the meantime.
 *
 * The raise comes from a probe rather than the task, because the two exits
 * differ only in the exception type. The framework absorbs its own
 * exceptions and re-throws everything else, and both must release.
 */
    public function testAnExceptionTheFrameworkAbsorbsStillReleasesTheClaim(): void
    {
        $queueRepository = $this->createMock(TaskQueueRepository::class);
        $queueRepository->method('tryClaimFileForProcessing')->willReturn(Result::successWithBool(true, 'claimed'));
        $queueRepository->expects($this->once())
            ->method('releaseFileClaim')
            ->with(7, 42, __FILE__)
            ->willReturn(Result::successWithInt(1, 'released'));

        $task = new ClaimingFixtureTask(...$this->deps(checkUse: true));
        $task->decideToMutate = true;

        $outcome = $this->runSingleItemBatch(
            $task,
            $queueRepository,
            itemPath: __FILE__,
            inspector: new FileUseInspector([$this->throwingProbe(new CommandException('the muxer died'))]),
        );

        $this->assertNotNull($outcome);
        $this->assertTrue($outcome->isFailed(), 'the item resolves failed, and the lock is not left behind');
    }

    /**
 * The release is in the per-item `finally`, so it happens on every exit. The
 * one that is easy to get wrong is a task that throws. Without the release
 * the file's job_files row stays 'processing' until the ghost-job sweep
 * notices, and every later run of any task defers that file.
 */
    public function testAnExceptionTheFrameworkReThrowsStillReleasesTheClaim(): void
    {
        $queueRepository = $this->createMock(TaskQueueRepository::class);
        $queueRepository->method('tryClaimFileForProcessing')->willReturn(Result::successWithBool(true, 'claimed'));
        $queueRepository->expects($this->once())
            ->method('releaseFileClaim')
            ->with(7, 42, __FILE__)
            ->willReturn(Result::successWithInt(1, 'released'));

        $task = new ClaimingFixtureTask(...$this->deps(checkUse: true));
        $task->decideToMutate = true;

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('the muxer died');

        $this->runSingleItemBatch(
            $task,
            $queueRepository,
            itemPath: __FILE__,
            inspector: new FileUseInspector([$this->throwingProbe(new \RuntimeException('the muxer died'))]),
        );
    }

    /** A probe that raises when asked. The collaborator failure this cannot fake with a fixture task. */
    private function throwingProbe(\Throwable $failure): FileUseProbe
    {
        $probe = self::createStub(FileUseProbe::class);
        $probe->method('probe')->willThrowException($failure);
        return $probe;
    }

    /** @return list<string> */
    private function warnings(SpyLogger $logger): array
    {
        $lines = [];
        foreach ($logger->entries as $entry) {
            if ($entry['category'] === 'AbstractBatchProcessor' && is_string($entry['message'])
                && str_contains($entry['message'], 'claimFileForMutation')) {
                $lines[] = $entry['message'];
            }
        }
        return $lines;
    }

    /**
 * Drive the real processBatch() with one item whose batch context carries a
 * real FileMutationClaim over the given queue-repository mock. Returns the
 * outcome the batch recorded for the item.
 */
    /**
     * A file an earlier item's claim held, as the NFO that Move to Trash takes to the trash with its
     * video, was changed under that claim, so its own row reports the change with no warning.
     */
    public function testAChangeToAFileAnEarlierClaimHeldIsNoUnserializedChange(): void
    {
        $logger = new SpyLogger();
        $repo = self::createStub(TaskQueueRepository::class);
        $repo->method('tryClaimFileForProcessing')->willReturn(Result::successWithBool(true));
        $repo->method('releaseFileClaim')->willReturn(Result::successWithInt(1));
        $dir = $this->createTemporaryDirectory('claim-held-along');
        foreach (['Movie.mkv', 'Movie.nfo', 'Other.nfo'] as $name) {
            file_put_contents($dir . '/' . $name, $name);
        }
        $task = new TakingAlongFixtureTask(...$this->deps(logger: $logger));
        $task->takesAlong = [$dir . '/Movie.mkv' => $dir . '/Movie.nfo'];

        $outcomes = $this->runBatch($task, $repo, [$dir . '/Movie.mkv', $dir . '/Movie.nfo', $dir . '/Other.nfo']);

        self::assertSame([true, true, true], array_map(static fn(?ProcessOutcome $outcome): bool => $outcome?->changed === true, $outcomes));
        self::assertSame(
            [TakingAlongFixtureTask::class . ' changed "' . LogText::path($dir . '/Other.nfo') . '" without claimFileForMutation(). The mutation runs unserialized.'],
            array_values(array_filter(array_map(static fn(array $entry): string => is_string($entry['message']) ? $entry['message'] : '', $logger->entries), static fn(string $line): bool => str_contains($line, 'without claimFileForMutation'))),
        );
    }

    /**
     * Runs one batch of the files at `$paths`, each with its own media file ID, and gives each
     * file's outcome in order.
     *
     * @param list<string> $paths
     * @return list<?ProcessOutcome>
     */
    private function runBatch(AbstractBatchProcessor $task, TaskQueueRepository $queueRepository, array $paths): array
    {
        $claim = new FileMutationClaim($queueRepository, self::createStub(LoggerInterface::class), 7, new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock()));
        $files = [];
        foreach ($paths as $index => $path) {
            $file = self::createStub(TaskRunFile::class);
            $file->method('getMediaFileId')->willReturn(40 + $index);
            $file->method('getRealPath')->willReturn($path);
            $files[] = $file;
        }
        $outcomes = [];
        $batch = self::createStub(BatchContext::class);
        $batch->method('getTaskRunFiles')->willReturn($files);
        $batch->method('shouldContinueBatch')->willReturn(true);
        $batch->method('getFileMutationClaim')->willReturn($claim);
        $batch->method('setOutcome')->willReturnCallback(
            static function (TaskRunFile $item, ProcessOutcome $outcome) use (&$outcomes): void {
                $outcomes[spl_object_id($item)] = $outcome;
            },
        );
        $batch->method('getOutcome')->willReturnCallback(
            static fn(TaskRunFile $item): ?ProcessOutcome => $outcomes[spl_object_id($item)] ?? null,
        );

        $task->processBatch($batch);

        return array_map(static fn(TaskRunFile $file): ?ProcessOutcome => $outcomes[spl_object_id($file)] ?? null, $files);
    }

    private function runSingleItemBatch(
        AbstractBatchProcessor $task,
        TaskQueueRepository $queueRepository,
        string $itemPath,
        ?FileUseInspector $inspector = null,
        bool $withClaimBackend = true,
    ): ?ProcessOutcome {
        $claim = $withClaimBackend
            ? new FileMutationClaim($queueRepository, self::createStub(LoggerInterface::class), 7, new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock()))
            : null;

        $taskRunFile = self::createStub(TaskRunFile::class);
        $taskRunFile->method('getMediaFileId')->willReturn(42);
        $taskRunFile->method('getRealPath')->willReturn($itemPath);

        $outcomes = [];
        $batch = self::createStub(BatchContext::class);
        $batch->method('getTaskRunFiles')->willReturn([$taskRunFile]);
        $batch->method('shouldContinueBatch')->willReturn(true);
        $batch->method('getFileMutationClaim')->willReturn($claim);
        $batch->method('getFileUseInspector')->willReturn($inspector);
        $batch->method('setOutcome')->willReturnCallback(
            static function (TaskRunFile $item, ProcessOutcome $outcome) use (&$outcomes): void {
                $outcomes[spl_object_id($item)] = $outcome;
            },
        );
        $batch->method('getOutcome')->willReturnCallback(
            static fn(TaskRunFile $item): ?ProcessOutcome => $outcomes[spl_object_id($item)] ?? null,
        );

        $task->processBatch($batch);

        return $outcomes[spl_object_id($taskRunFile)] ?? null;
    }

    /**
 * @return array{Config, LoggerInterface, ResultHandler}
 */
    private function deps(bool $dryRun = false, bool $checkUse = false, ?LoggerInterface $logger = null): array
    {
        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $runOptions->method('getFileTimeLimitSeconds')->willReturn(0);
        $runOptions->method('isRemoveTempTracks')->willReturn(false);
        $runOptions->method('isDryRun')->willReturn($dryRun);
        $runOptions->method('isCheckFileUse')->willReturn($checkUse);
        $config->method('settingInt')->willReturn(0);

        return [
            $config,
            $logger ?? self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
        ];
    }
}

/**
 * A mutating task shaped like the real ones: it evaluates, and only when the
 * evaluation says a change is needed does it claim and mutate.
 */
#[Task(key: 'fixture-claiming', label: 'Claiming', writesFiles: true, mutatesFiles: true)]
final class ClaimingFixtureTask extends AbstractBatchProcessor
{
    public bool $decideToMutate = false;
    public bool $repeatClaim = false;
    /** @var \Closure(): Result<ProcessOutcome>|null */
    public ?\Closure $afterClaim = null;
    /** @var \Closure(BatchContext): void|null */
    public ?\Closure $before = null;

    protected function beforeBatch(BatchContext $batch): void
    {
        if ($this->before !== null) {
            ($this->before)($batch);
        }
    }

    public function processItem(TaskRunFile $taskRunFile): Result
    {
        if (!$this->decideToMutate) {
            return Result::noOp('nothing to change');
        }

        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }

        if ($this->repeatClaim) {
            $repeated = $this->claimFileForMutation($taskRunFile);
            if ($repeated->isFailureOrNoOp()) {
                return $repeated;
            }
        }

        if ($this->afterClaim !== null) {
            return ($this->afterClaim)();
        }

        return Result::successWithObject((new ProcessOutcomeBuilder())->markChanged()->build());
    }
}

/**
 * A mutating task that reports a durable change and never claims - the shape the
 * PHPStan rule cannot see, because a call on an untaken branch satisfies it.
 */
#[Task(key: 'fixture-unclaiming', label: 'Unclaiming', writesFiles: true, mutatesFiles: true)]
final class UnclaimingFixtureTask extends AbstractBatchProcessor
{
    public bool $reportChanged = true;
    public bool $claimOnThisBranch = false;

    public function processItem(TaskRunFile $taskRunFile): Result
    {
        // The call MutatingTaskMustClaimRule looks for, on a branch this run
        // does not take, which is what the static rule cannot see.
        if ($this->claimOnThisBranch) {
            $claim = $this->claimFileForMutation($taskRunFile);
            if ($claim->isFailureOrNoOp()) {
                return $claim;
            }
        }

        $builder = new ProcessOutcomeBuilder();
        if ($this->reportChanged) {
            $builder->markChanged();
        }
        return Result::successWithObject($builder->build());
    }
}

/** The same shape, declared file-safe: it owes no claim and must not be warned about. */
#[Task(key: 'fixture-unclaiming-safe', label: 'Unclaiming safe', writesFiles: true, mutatesFiles: false)]
final class UnclaimingSafeFixtureTask extends AbstractBatchProcessor
{
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        return Result::successWithObject((new ProcessOutcomeBuilder())->markChanged()->build());
    }
}

#[Task(key: 'fixture-safe', label: 'Safe', writesFiles: false, mutatesFiles: false)]
final class SafeFixtureTask extends AbstractBatchProcessor {}

#[Task(key: 'fixture-default', label: 'Default', writesFiles: true)]
final class DefaultFixtureTask extends AbstractBatchProcessor {}

/** A probe that returns a fixed verdict and counts how often it was asked. */
final class StubProbe implements FileUseProbe
{
    public int $calls = 0;

    /** @var list<string> */
    public array $paths = [];

    public function __construct(private readonly FileUseVerdict $verdict) {}

    #[\Override]
    public function probe(string $path): FileUseVerdict
    {
        $this->calls++;
        $this->paths[] = $path;
        return $this->verdict;
    }
}

/** A probe that answers free for every path but the ones it is given. */
final class PerPathProbe implements FileUseProbe
{
    /** @var list<string> */
    public array $paths = [];

    /** @param array<string, FileUseVerdict> $verdicts */
    public function __construct(private readonly array $verdicts) {}

    #[\Override]
    public function probe(string $path): FileUseVerdict
    {
        $this->paths[] = $path;
        return $this->verdicts[$path] ?? FileUseVerdict::free('test');
    }
}

/** A claiming task whose earlier items moved the files named in its relocations. */
#[Task(key: 'fixture-relocating', label: 'Relocating', writesFiles: true, mutatesFiles: true)]
final class RelocatingFixtureTask extends AbstractBatchProcessor implements RelocatesSourcesInterface
{
    /** @var array<string, string> */
    public array $relocations = [];

    /** @var list<string> */
    public array $alsoChanges = [];

    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $claim = $this->claimFileForMutation($taskRunFile, $this->alsoChanges);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }

        return Result::successWithObject((new ProcessOutcomeBuilder())->markChanged()->build());
    }

    #[\Override]
    public function relocatedSource(string $path): ?string
    {
        return $this->relocations[$path] ?? null;
    }
}

/** A task that claims a file with the file it takes along, and reports the change of a file it took along without claiming it again. */
#[Task(key: 'fixture-taking-along', label: 'Taking along', writesFiles: true, mutatesFiles: true)]
final class TakingAlongFixtureTask extends AbstractBatchProcessor
{
    /** @var array<string, string> The file each claimed file takes along, by the claimed file's path. */
    public array $takesAlong = [];

    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $along = $this->takesAlong[$taskRunFile->getRealPath()] ?? null;
        if ($along !== null) {
            $claim = $this->claimFileForMutation($taskRunFile, [$along]);
            if ($claim->isFailureOrNoOp()) {
                return $claim;
            }
        }

        return Result::successWithObject((new ProcessOutcomeBuilder())->markChanged()->build());
    }
}
