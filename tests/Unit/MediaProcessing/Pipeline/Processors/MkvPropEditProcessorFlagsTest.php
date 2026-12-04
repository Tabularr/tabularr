<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Pipeline\Processors;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;
use App\Library\FileUse\FileUseCause;
use App\MediaProcessing\Pipeline\Models\FileReplacement;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\MkvPropEditProcessor;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\MediaProcessing\Pipeline\Services\HardLinkGuard;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\ToolPaths;

/**
 * The run flags on {@see MkvPropEditProcessor}, and the accumulated-argument state that
 * outlives a job.
 *
 * {@see MkvPropEditProcessorTest} builds commands with `finalize` off and never varies
 * `isDryRun`, so an Infection baseline showed the install tail and the
 * `addTrackStatistics` guards ungraded. This object is a container singleton: its
 * flags and its per-track argument map are instance state that the next job inherits.
 */
#[AllowMockObjectsWithoutExpectations]
final class MkvPropEditProcessorFlagsTest extends TestCase
{
    /** @var Result<never>|null */
    private ?Result $namePlanRefusal = null;

    /** @var Result<never>|null What the hard link guard answers, success when null. */
    private ?Result $guardAnswer = null;

    private const string PATH = '/media/movies/Some Movie (2020).mkv';

    /** @var list<list<string>> */
    private array $argvs = [];

    /** @var FileInstaller&MockObject */ private FileInstaller $fileInstaller;
    /** @var CommandRunner&Stub */ private CommandRunner $execCommand;

    private MkvPropEditProcessor $processor;
    private TaskRunFile $taskRunFile;
    private bool $execSucceeds = true;
    private bool $execTimesOut = false;
    private bool $execStops = false;

    protected function setUp(): void
    {
        $this->argvs = [];

        $this->execCommand = self::createStub(CommandRunner::class);
        $this->execCommand->method('run')->willReturnCallback(function (CommandLine $c): Result {
            $this->argvs[] = $c->argv();
            if ($this->execTimesOut) {
                return Result::commandFailure('Timed out.');
            }
            if ($this->execStops) {
                return Result::noOp('Command stopped by its caller.');
            }
            return $this->execSucceeds ? Result::success() : Result::commandFailure('boom');
        });
        $this->execCommand->method('returnCode')->willReturn(2);
        $this->execCommand->method('timedOut')->willReturnCallback(fn(): bool => $this->execTimesOut);
        $this->execCommand->method('output')->willReturn('err');

        $this->fileInstaller = $this->createMock(FileInstaller::class);
        $this->fileInstaller->method('planNewVersionPath')->willReturnCallback(fn(): Result => $this->namePlanRefusal ?? Result::success());

        $this->processor = new MkvPropEditProcessor(
            self::createStub(LoggerInterface::class),
            $this->fileInstaller,
            $this->execCommand,
            new ResultHandler(self::createStub(LoggerInterface::class)),
            ToolPaths::offPath(),
            $this->guard(),
        );

        $this->taskRunFile = new TaskRunFile(self::PATH);
    }

    /** @return iterable<string, array{bool}> */
    public static function namePreflightOperations(): iterable
    {
        yield 'properties' => [false];
        yield 'statistics' => [true];
    }

    #[DataProvider('namePreflightOperations')]
    public function testNameRefusalPreventsInPlaceEditsAndClearsQueuedArguments(bool $statistics): void
    {
        $message = 'The new version cannot be installed';
        $this->namePlanRefusal = Result::fileSystemFailure($message);
        $this->fileInstaller->expects(self::once())->method('planNewVersionPath')
            ->with($this->taskRunFile)->willReturn(Result::fileSystemFailure($message));
        $this->processor->setFinalize(false);
        $this->processor->setTrackTitle('42', 'Title');
        $result = $statistics
            ? $this->processor->addTrackStatistics($this->taskRunFile)
            : $this->processor->applyTrackProperties($this->taskRunFile);

        self::assertTrue($result->isFileSystemFailure());
        self::assertSame($message, $result->getMessage());
        self::assertSame([], $this->argvs);
        self::assertTrue($this->processor->applyTrackProperties($this->taskRunFile)->isNoOp());
    }

    #[DataProvider('namePreflightOperations')]
    public function testAHardLinkDeferralStopsTheEditAndClearsQueuedArguments(bool $statistics): void
    {
        $this->guardAnswer = Result::fileInUseNoOp('it has 2 hard links')->withFailureReason(FileUseCause::HardLink);
        $this->processor->setTrackTitle('42', 'Title');
        $result = $statistics
            ? $this->processor->addTrackStatistics($this->taskRunFile)
            : $this->processor->applyTrackProperties($this->taskRunFile);

        self::assertTrue($result->isFileInUseNoOp());
        self::assertSame(FileUseCause::HardLink, $result->getFailureReason());
        self::assertSame([], $this->argvs);
        $this->guardAnswer = null;
        self::assertTrue($this->processor->applyTrackProperties($this->taskRunFile)->isNoOp());
    }

    private function guard(): HardLinkGuard
    {
        $guard = self::createStub(HardLinkGuard::class);
        $guard->method('beforeInPlaceEdit')->willReturnCallback(fn(): Result => $this->guardAnswer ?? Result::success());

        return $guard;
    }

    private function renameInPlaceSucceeds(): void
    {
        $this->fileInstaller->method('renameInPlace')->willReturn(
            Result::successWithObject(FileReplacement::make(self::PATH, '/media/movies/Some Movie (2020) [CMv1].mkv', null)),
        );
    }

    // isDryRun stops every write path

    public function testADryRunStopsATrackPropertyEditBeforeMkvpropeditRuns(): void
    {
        $this->processor->setIsDryRun(true);
        $this->processor->setTrackTitle('42', 'English');

        $result = $this->processor->applyTrackProperties($this->taskRunFile);

        self::assertTrue($result->isNoOp());
        self::assertTrue($result->isDryRunNoOp());
        self::assertSame([], $this->argvs);
    }

    public function testADryRunStopsTheTrackStatisticsPassBeforeMkvpropeditRuns(): void
    {
        // `--add-track-statistics-tags` rewrites the file in place, so it is a write
        // path like any other. It read the flag nowhere before round 9: RebuildTrackSizeMetadata
        // hands it `setIsDryRun($this->runOptions->isDryRun())` and then returns before
        // reaching it, so the omission was invisible from the one caller there is.
        $this->processor->setIsDryRun(true);

        $result = $this->processor->addTrackStatistics($this->taskRunFile);

        self::assertTrue($result->isNoOp());
        self::assertTrue($result->isDryRunNoOp());
        self::assertSame([], $this->argvs);
    }

    public function testADryRunNeverReachesTheInstaller(): void
    {
        $this->processor->setIsDryRun(true);
        $this->processor->setContainerTitle('X');
        $this->fileInstaller->expects($this->never())->method('renameInPlace');

        self::assertTrue($this->processor->applyTrackProperties($this->taskRunFile)->isNoOp());
        self::assertTrue($this->processor->addTrackStatistics($this->taskRunFile)->isNoOp());

        self::assertSame([], $this->argvs);
    }

    // finalize routes through the single install choke point

    public function testAFinalizedEditRenamesInPlaceRatherThanInstallingANewVersion(): void
    {
        // mkvpropedit edited the file where it stands; there is no temp output to
        // install and no trash to take. The transition is still recorded, so the
        // reconciler can follow the [CMvN] rename into old-to-new lineage.
        $this->processor->setContainerTitle('X');
        $this->fileInstaller->expects($this->once())->method('renameInPlace')->with($this->taskRunFile)
            ->willReturn(Result::successWithObject(FileReplacement::make(self::PATH, self::PATH . '.new', null)));
        $this->fileInstaller->expects($this->never())->method('installNewVersion');

        self::assertTrue($this->processor->applyTrackProperties($this->taskRunFile)->isSuccess());
    }

    public function testFinalizeOffLeavesTheFileWhereItIsWithNoTransitionRecorded(): void
    {
        $this->processor->setFinalize(false);
        $this->processor->setContainerTitle('X');
        $this->fileInstaller->expects($this->never())->method('renameInPlace');

        self::assertTrue($this->processor->applyTrackProperties($this->taskRunFile)->isSuccess());
        self::assertCount(1, $this->argvs);
    }

    public function testAFailedRenameFailsTheEdit(): void
    {
        $this->processor->setContainerTitle('X');
        $this->fileInstaller->method('renameInPlace')->willReturn(Result::fileSystemFailure('rename refused'));

        $result = $this->processor->applyTrackProperties($this->taskRunFile);

        self::assertTrue($result->isFailure());
    }

    public function testTrackStatisticsFinalizeOffSkipsTheRename(): void
    {
        $this->processor->setFinalize(false);
        $this->fileInstaller->expects($this->never())->method('renameInPlace');

        self::assertTrue($this->processor->addTrackStatistics($this->taskRunFile)->isSuccess());
    }

    public function testTrackStatisticsFinalizeOnRenamesInPlace(): void
    {
        $this->fileInstaller->expects($this->once())->method('renameInPlace')
            ->willReturn(Result::successWithObject(FileReplacement::make(self::PATH, self::PATH, null)));

        self::assertTrue($this->processor->addTrackStatistics($this->taskRunFile)->isSuccess());
    }

    public function testAFailedRenameFailsTheTrackStatisticsPass(): void
    {
        $this->fileInstaller->method('renameInPlace')->willReturn(Result::fileSystemFailure('rename refused'));

        self::assertTrue($this->processor->addTrackStatistics($this->taskRunFile)->isFailure());
    }

    // ignoreErrors

    public function testAFailingTrackStatisticsPassIsACommandFailureCarryingTheRunnersMessage(): void
    {
        $this->execSucceeds = false;

        $result = $this->processor->addTrackStatistics($this->taskRunFile);

        self::assertTrue($result->isFailure());
        self::assertSame('Adding track statistics failed: boom', $result->getMessage());
    }

    public function testIgnoreErrorsLetsAFailingTrackStatisticsPassProceedToFinalize(): void
    {
        $this->execSucceeds = false;
        $this->processor->setIsIgnoreErrors(true);
        $this->fileInstaller->expects($this->once())->method('renameInPlace')
            ->willReturn(Result::successWithObject(FileReplacement::make(self::PATH, self::PATH, null)));

        self::assertTrue($this->processor->addTrackStatistics($this->taskRunFile)->isSuccess());
    }

    // the argument map does not outlive the file it was built for

    public function testTheArgumentsAreSpentByTheEditAndDoNotReachTheNextFile(): void
    {
        // A container singleton: without this, the [CMv1] title set for file A is
        // applied again to file B, whose own edit set only a track name.
        $this->renameInPlaceSucceeds();
        $this->processor->setContainerTitle('First Movie');
        self::assertTrue($this->processor->applyTrackProperties($this->taskRunFile)->isSuccess());

        $second = $this->processor->applyTrackProperties(new TaskRunFile('/media/movies/Second.mkv'));

        self::assertTrue($second->isNoOp());
        self::assertCount(1, $this->argvs);
    }

    public function testTheArgumentsAreSpentEvenWhenFinalizeIsOff(): void
    {
        // `finalize=false` is the shape both TrackEdit tasks use, and it was the exit
        // that left one file's edits standing for the next one.
        $this->processor->setFinalize(false);
        $this->processor->setTrackTitle('7', 'Commentary');
        self::assertTrue($this->processor->applyTrackProperties($this->taskRunFile)->isSuccess());

        $second = $this->processor->applyTrackProperties(new TaskRunFile('/media/movies/Second.mkv'));

        self::assertTrue($second->isNoOp());
        self::assertCount(1, $this->argvs);
    }

    public function testTheArgumentsAreSpentEvenWhenMkvpropeditFailed(): void
    {
        $this->execSucceeds = false;
        $this->processor->setTrackTitle('7', 'Commentary');
        self::assertTrue($this->processor->applyTrackProperties($this->taskRunFile)->isFailure());

        $second = $this->processor->applyTrackProperties(new TaskRunFile('/media/movies/Second.mkv'));

        self::assertTrue($second->isNoOp());
        self::assertCount(1, $this->argvs);
    }

    public function testClearTrackArgumentsDropsTheContainerTitleToo(): void
    {
        $this->processor->setContainerTitle('X');
        $this->processor->setTrackTitle('7', 'Commentary');

        $this->processor->clearTrackArguments();

        self::assertTrue($this->processor->applyTrackProperties($this->taskRunFile)->isNoOp());
        self::assertSame([], $this->argvs);
    }

    // the argv, as an argument vector

    public function testSegmentInfoIsEditedBeforeAnyTrackSoItsScopeIsNotSwallowed(): void
    {
        // `--edit info` applies to everything up to the NEXT --edit, so it has to come
        // first; emitted after a track selector it would set nothing.
        $this->processor->setFinalize(false);
        $this->processor->setTrackTitle('7', 'Commentary');
        $this->processor->setContainerTitle('The Film');

        self::assertTrue($this->processor->applyTrackProperties($this->taskRunFile)->isSuccess());

        self::assertSame([
            'mkvpropedit',
            self::PATH,
            '--edit', 'info',
            '--set', 'title=The Film',
            '--edit', 'track:=7',
            '--set', 'name=Commentary',
        ], $this->argvs[0]);
    }

    public function testSettingOnePropertyTwiceReplacesItRatherThanEmittingItTwice(): void
    {
        $this->processor->setFinalize(false);
        $this->processor->setTrackTitle('7', 'First');
        $this->processor->setTrackTitle('7', 'Second');

        self::assertTrue($this->processor->applyTrackProperties($this->taskRunFile)->isSuccess());

        self::assertSame([
            'mkvpropedit',
            self::PATH,
            '--edit', 'track:=7',
            '--set', 'name=Second',
        ], $this->argvs[0]);
    }

    public function testATrackNameCarryingShellSyntaxArrivesAsOneLiteralArgvElement(): void
    {
        // Track names come out of a file's own metadata and are as arbitrary as a
        // filename: `$(…)`, `%`, `!` and quotes have all turned up. As argv elements
        // none of them are syntax to anybody.
        $this->processor->setFinalize(false);
        $this->processor->setTrackTitle('1', '$(whoami) 100% "quoted" & !bang!');

        self::assertTrue($this->processor->applyTrackProperties($this->taskRunFile)->isSuccess());

        self::assertContains('name=$(whoami) 100% "quoted" & !bang!', $this->argvs[0]);
    }

    public function testBcp47AndLegacyLanguageAreBothEmittedWhenBothAreSet(): void
    {
        // The legacy `language` element can only hold an ISO-639-2 code, so a player
        // that does not read language-ietf still needs it.
        $this->processor->setFinalize(false);
        $this->processor->setTrackLanguage('3', 'eng');
        $this->processor->setTrackLanguageIetf('3', 'en-US');

        self::assertTrue($this->processor->applyTrackProperties($this->taskRunFile)->isSuccess());

        self::assertContains('language=eng', $this->argvs[0]);
        self::assertContains('language-ietf=en-US', $this->argvs[0]);
    }

    public function testEveryPropertySetterEmitsItsOwnSetPairInDeclarationOrder(): void
    {
        // The whole vector, `--set` tokens included. Each property is a two-element
        // argv fragment, and a fragment that loses its `--set` leaves mkvpropedit
        // reading the value as the next command. A different edit, silently.
        $this->processor->setFinalize(false);
        $this->processor->setTrackLanguage('1', 'eng');
        $this->processor->setTrackLanguageIetf('1', 'en-US');
        $this->processor->setTrackDefault('1', true);
        $this->processor->setTrackForced('1', true);
        $this->processor->setTrackEnabled('1', false);
        $this->processor->setTrackHearingImpaired('1', true);
        $this->processor->setTrackVisualImpaired('1', false);
        $this->processor->setTrackCommentary('1', true);
        $this->processor->setTrackOriginal('1', false);

        self::assertTrue($this->processor->applyTrackProperties($this->taskRunFile)->isSuccess());

        self::assertSame([
            'mkvpropedit',
            self::PATH,
            '--edit', 'track:=1',
            '--set', 'language=eng',
            '--set', 'language-ietf=en-US',
            '--set', 'flag-default=1',
            '--set', 'flag-forced=1',
            '--set', 'flag-enabled=0',
            '--set', 'flag-hearing-impaired=1',
            '--set', 'flag-visual-impaired=0',
            '--set', 'flag-commentary=1',
            '--set', 'flag-original=0',
        ], $this->argvs[0]);
    }

    public function testAnEmptyContainerTitleDeletesThePropertyInsteadOfSettingItBlank(): void
    {
        // A cleaned title that reduces to nothing means the file should have NO title,
        // not a title of "". `--delete title` is a one-element-plus-name fragment of
        // its own shape, not a `--set` with an empty value.
        $this->processor->setFinalize(false);
        $this->processor->setContainerTitle('');

        self::assertTrue($this->processor->applyTrackProperties($this->taskRunFile)->isSuccess());

        self::assertSame([
            'mkvpropedit',
            self::PATH,
            '--edit', 'info',
            '--delete', 'title',
        ], $this->argvs[0]);
    }

    public function testTheFailureMessageCarriesTheRunnersMessage(): void
    {
        // The runner's message holds the exit code and mkvpropedit's own complaint, which
        // is the actionable half, so it is the one message a task reports.
        $this->execSucceeds = false;
        $this->processor->setContainerTitle('X');

        $result = $this->processor->applyTrackProperties($this->taskRunFile);

        self::assertTrue($result->isFailure());
        self::assertSame('Applying track properties failed: boom', $result->getMessage());
    }

    // finalize() as its own step

    public function testFinalizeCanBeCalledOnItsOwnAfterAnEditWithFinalizeOff(): void
    {
        // RebuildTrackSizeMetadata does exactly this: it turns finalize off, runs the edit, checks
        // the result itself, and only then asks for the [CMvN] bump.
        $this->processor->setFinalize(false);
        $this->processor->setContainerTitle('X');
        self::assertTrue($this->processor->applyTrackProperties($this->taskRunFile)->isSuccess());

        $this->fileInstaller->expects($this->once())->method('renameInPlace')->with($this->taskRunFile)
            ->willReturn(Result::successWithObject(FileReplacement::make(self::PATH, self::PATH . '.new', null)));

        self::assertTrue($this->processor->finalize($this->taskRunFile)->isSuccess());
    }

    public function testFinalizeLeavesPacingToTheEngine(): void
    {
        $this->renameInPlaceSucceeds();

        ob_start();
        $started = microtime(true);
        self::assertTrue($this->processor->finalize($this->taskRunFile)->isSuccess());
        $elapsed = microtime(true) - $started;
        $output = (string) ob_get_clean();

        self::assertStringNotContainsString('Waiting', $output);
        self::assertLessThan(0.9, $elapsed);
    }

    public function testNoDelayMeansNoWaitAndNothingPrinted(): void
    {
        $this->renameInPlaceSucceeds();

        ob_start();
        self::assertTrue($this->processor->finalize($this->taskRunFile)->isSuccess());
        $output = (string) ob_get_clean();

        self::assertStringNotContainsString('Waiting', $output);
    }

    /**
     * Covers interrupted edits with each Ignore errors and finalization setting.
     * @return iterable<string, array{bool, bool, bool, bool}>
     */
    public static function interruptedOperations(): iterable
    {
        foreach ([false, true] as $statistics) {
            foreach ([false, true] as $timeout) {
                foreach ([false, true] as $ignoreErrors) {
                    foreach ([false, true] as $finalize) {
                        yield 'statistics=' . (int) $statistics . ' timeout=' . (int) $timeout . ' ignore=' . (int) $ignoreErrors . ' finalize=' . (int) $finalize
                            => [$statistics, $timeout, $ignoreErrors, $finalize];
                    }
                }
            }
        }
    }

    /** An interrupted edit fails before the version rename and clears spent arguments. */
    #[DataProvider('interruptedOperations')]
    public function testInterruptedEditFailsBeforeTheVersionRename(bool $statistics, bool $timeout, bool $ignoreErrors, bool $finalize): void
    {
        $this->execTimesOut = $timeout;
        $this->execStops = !$timeout;
        $this->processor->setIsIgnoreErrors($ignoreErrors);
        $this->processor->setFinalize($finalize);
        $this->processor->setContainerTitle('Title');
        $this->processor->setTrackTitle('42', 'English');
        $this->fileInstaller->expects(self::never())->method('renameInPlace');

        $result = $statistics
            ? $this->processor->addTrackStatistics($this->taskRunFile)
            : $this->processor->applyTrackProperties($this->taskRunFile);

        self::assertTrue($result->isCommandFailure());
        self::assertSame(
            ($statistics ? 'Adding track statistics failed: ' : 'Applying track properties failed: ')
            . ($timeout ? 'Timed out.' : 'Command stopped by its caller.'),
            $result->getMessage(),
        );
        self::assertNull($this->taskRunFile->getReplacement());
        if (!$statistics) {
            self::assertTrue($this->processor->applyTrackProperties($this->taskRunFile)->isNoOp());
            self::assertCount(1, $this->argvs);
        }
    }
}
