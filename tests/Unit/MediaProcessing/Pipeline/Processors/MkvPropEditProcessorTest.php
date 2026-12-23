<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Pipeline\Processors;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\MkvPropEditProcessor;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\MediaProcessing\Pipeline\Services\HardLinkGuard;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\MatroskaBytes;
use Tests\Support\MatroskaHeaderKeeperFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolPaths;

/**
 * MkvPropEditProcessor builds the mkvpropedit command string that CleanTrackTitles' in-place
 * edit path runs. The binary is never invoked here: CommandRunner is mocked, the constructed
 * command is captured, and intent is asserted on its arguments.
 *
 * Quoting differs between Windows ("...") and Linux ('...'), so expected fragments are
 * built by calling CommandLine::quote() in the test. Never a hardcoded escaped literal.
 * (Arguments reach mkvpropedit as an argv list; the rendered string asserted here is the
 * loggable form of that list, and is what makes token boundaries visible in a diff.)
 */
#[AllowMockObjectsWithoutExpectations]
final class MkvPropEditProcessorTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string PATH = '/media/movies/Some Movie (2020).mkv';

    /** @var LoggerInterface&Stub */
    private LoggerInterface $logger;
    /** @var FileInstaller&Stub */
    private FileInstaller $fileInstaller;
    /** @var CommandRunner&MockObject */
    private CommandRunner $execCommand;
    /** @var ResultHandler&Stub */
    private ResultHandler $resultHandler;

    private MkvPropEditProcessor $processor;
    private TaskRunFile $taskRunFile;

    protected function setUp(): void
    {
        $this->logger = self::createStub(LoggerInterface::class);
        $this->fileInstaller = self::createStub(FileInstaller::class);
        $this->fileInstaller->method('planNewVersionPath')->willReturn(Result::success());
        $this->execCommand = $this->createMock(CommandRunner::class);
        $this->resultHandler = self::createStub(ResultHandler::class);

        $guard = self::createStub(HardLinkGuard::class);
        $guard->method('beforeInPlaceEdit')->willReturn(Result::success());
        $this->processor = new MkvPropEditProcessor(
            $this->logger,
            $this->fileInstaller,
            $this->execCommand,
            $this->resultHandler,
            ToolPaths::offPath(),
            $guard,
            MatroskaHeaderKeeperFactory::create(),
        );
        // Skip the install/rename tail: we only care about command construction.
        $this->processor->setFinalize(false);

        $this->taskRunFile = new TaskRunFile(self::PATH);
    }

    // Guards

    public function testApplyReturnsNoOpWhenNothingIsSet(): void
    {
        $this->execCommand->expects($this->never())->method('run');

        $result = $this->processor->applyTrackProperties($this->taskRunFile);

        $this->assertTrue($result->isNoOp());
    }

    public function testApplyReturnsNoOpDryRunWithoutRunningTheBinary(): void
    {
        $this->processor->setIsDryRun(true);
        $this->processor->setContainerTitle('Anything');
        $this->execCommand->expects($this->never())->method('run');

        $result = $this->processor->applyTrackProperties($this->taskRunFile);

        $this->assertTrue($result->isNoOp());
    }

    // Command construction

    public function testCommandSetsContainerTitleUnderEditInfo(): void
    {
        $this->processor->setContainerTitle('My Show');

        $command = $this->captureApplyCommand();

        $this->assertSame(
            // `title=<value>` is ONE argument, so quoting (when it is needed at all)
            // goes around the whole token rather than around the value inside it.
            'mkvpropedit ' . CommandLine::quote(self::PATH)
            . ' --edit info --set ' . CommandLine::quote('title=My Show'),
            $command,
        );
    }

    public function testEmptyContainerTitleDeletesRatherThanSetsBlank(): void
    {
        $this->processor->setContainerTitle('');

        $command = $this->captureApplyCommand();

        $this->assertSame(
            'mkvpropedit ' . CommandLine::quote(self::PATH) . ' --edit info --delete title',
            $command,
        );
    }

    public function testCommandAddressesTrackByUidWithNameAndFlag(): void
    {
        $this->processor->setTrackTitle('42', 'Director Commentary');
        $this->processor->setTrackDefault('42', true);

        $command = $this->captureApplyCommand();

        $this->assertSame(
            'mkvpropedit ' . CommandLine::quote(self::PATH)
            . ' --edit track:=42'
            . ' --set ' . CommandLine::quote('name=Director Commentary')
            . ' --set flag-default=1',
            $command,
        );
    }

    /**
     * A track with no UID is named by its position, so mkvpropedit still edits it in place. One
     * mkvpropedit command tells its tracks apart by their UIDs and applies the edits of two tracks
     * without one to the same track, so while an edited track has none, each track's edits run in
     * a command of their own, with the segment's title in the first.
     */
    public function testEachTrackWithNoUidIsEditedByItsPositionInACommandOfItsOwn(): void
    {
        $this->processor->setContainerTitle('Show');
        $this->processor->setTrackDefault(MkvPropEditProcessor::trackKey(null, 2), false);
        $this->processor->setTrackDefault(MkvPropEditProcessor::trackKey(null, 3), true);
        $this->processor->setTrackHearingImpaired(MkvPropEditProcessor::trackKey(null, 3), true);

        self::assertSame('#3', MkvPropEditProcessor::trackKey(null, 3));
        self::assertSame('42', MkvPropEditProcessor::trackKey('42', 1));
        self::assertSame('#1', MkvPropEditProcessor::trackKey('', 1));
        $file = 'mkvpropedit ' . CommandLine::quote(self::PATH);
        self::assertSame([
            $file . ' --edit info --set title=Show --edit track:2 --set flag-default=0',
            $file . ' --edit track:3 --set flag-default=1 --set flag-hearing-impaired=1',
        ], $this->captureApplyCommands());
    }

    /** Edits of tracks that all have a UID stay in one command. */
    public function testTracksWithUidsAreEditedInOneCommand(): void
    {
        $this->processor->setTrackDefault('41', false);
        $this->processor->setTrackTitle('42', 'Main');

        self::assertSame(
            ['mkvpropedit ' . CommandLine::quote(self::PATH) . ' --edit track:=41 --set flag-default=0 --edit track:=42 --set name=Main'],
            $this->captureApplyCommands(),
        );
    }

    public function testATrackNameAndBcp47LanguageAreDeletedRatherThanSetBlank(): void
    {
        $this->processor->deleteTrackTitle('42');
        $this->processor->deleteTrackLanguageIetf('42');

        self::assertSame(
            'mkvpropedit ' . CommandLine::quote(self::PATH) . ' --edit track:=42 --delete name --delete language-ietf',
            $this->captureApplyCommand(),
        );
    }

    public function testBooleanFlagRendersZeroWhenFalse(): void
    {
        $this->processor->setTrackForced('7', false);

        $command = $this->captureApplyCommand();

        $this->assertStringContainsString('--edit track:=7 --set flag-forced=0', $command);
    }

    public function testAddTrackStatisticsBuildsTagCommand(): void
    {
        $command = null;
        $this->execCommand->method('run')->willReturnCallback(function (CommandLine $c) use (&$command): Result {
            $command = $c->render();
            return Result::success();
        });

        $result = $this->processor->addTrackStatistics($this->taskRunFile);
        $this->assertTrue($result->isSuccess());

        $this->assertSame(
            'mkvpropedit --add-track-statistics-tags ' . CommandLine::quote(self::PATH),
            $command,
        );
    }

    // Failure handling

    public function testFailingCommandReturnsCommandFailure(): void
    {
        $this->processor->setContainerTitle('X');
        $this->execCommand->method('run')->willReturn(Result::commandFailure('boom'));
        $this->execCommand->method('returnCode')->willReturn(2);
        $this->execCommand->method('output')->willReturn('err');

        $result = $this->processor->applyTrackProperties($this->taskRunFile);

        $this->assertTrue($result->isFailure());
        $this->assertSame('Applying track properties failed: boom', $result->getMessage());
    }

    /**
     * mkvpropedit takes the old list of tracks out before it writes the new one, so a full disk left a
     * file with none. Each kind of edit gives the file back as it was.
     */
    public function testAnEditThatFailsPartWayLeavesThePersonsFileAsItWas(): void
    {
        $path = $this->createTemporaryDirectory('mkvpropedit') . '/Movie.mkv';
        $bytes = MatroskaBytes::file(MatroskaBytes::element(MatroskaBytes::TRACKS, MatroskaBytes::track(1, 1)), MatroskaBytes::cluster(0, 'picture'));
        $this->execCommand->method('run')->willReturnCallback(static function () use ($path, $bytes): Result {
            file_put_contents($path, str_replace(MatroskaBytes::TRACKS, "\0\0\0\0", $bytes));

            return Result::commandFailure('exited with code 2');
        });

        foreach (['flag', 'title', 'statistics'] as $kind) {
            file_put_contents($path, $bytes);
            $this->processor->setTrackDefault('1', $kind === 'flag');
            $this->processor->setContainerTitle($kind);
            $result = $kind === 'statistics'
                ? $this->processor->addTrackStatistics(new TaskRunFile($path))
                : $this->processor->applyTrackProperties(new TaskRunFile($path));

            self::assertTrue($result->isFailure(), $kind);
            self::assertSame(bin2hex($bytes), bin2hex((string) file_get_contents($path)), $kind);
        }
    }

    // Helpers

    private function captureApplyCommand(): string
    {
        $command = null;
        $this->execCommand->method('run')->willReturnCallback(function (CommandLine $c) use (&$command): Result {
            $command = $c->render();
            return Result::success();
        });

        $result = $this->processor->applyTrackProperties($this->taskRunFile);
        $this->assertTrue($result->isSuccess());

        $this->assertIsString($command, 'CommandRunner::run was never called');
        return $command;
    }

    /** @return list<string> Every command the processor ran, in order. */
    private function captureApplyCommands(): array
    {
        $commands = [];
        $this->execCommand->method('run')->willReturnCallback(static function (CommandLine $c) use (&$commands): Result {
            $commands[] = $c->render();
            return Result::success();
        });

        self::assertTrue($this->processor->applyTrackProperties($this->taskRunFile)->isSuccess());

        return $commands;
    }

    /** Restore reads the two settings to put them back, so each reads what was last set. */
    public function testTheSettingsReadBackAsSet(): void
    {
        // setUp turned finalize off, so a run of the tests never reaches the install.
        self::assertSame([false, false], [$this->processor->isDryRun(), $this->processor->isFinalize()]);

        $this->processor->setIsDryRun(true);
        $this->processor->setFinalize(true);

        self::assertSame([true, true], [$this->processor->isDryRun(), $this->processor->isFinalize()]);
    }
}
