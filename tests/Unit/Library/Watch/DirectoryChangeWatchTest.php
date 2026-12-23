<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Watch;

use App\Core\Lifecycle\InstallShape;
use App\Core\Logging\LogChannel;
use App\Library\Watch\DirectoryChangeBinding;
use App\Library\Watch\DirectoryChangeWatch;
use App\Library\Watch\DirectoryHandleOpener;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;
use Tests\Support\Watch\FakeDirectoryChangeBinding;
use Tests\Support\Watch\FakeDirectoryHandleOpener;

/** Drives the Windows backend through a fake binding and opener, so it runs on every host. */
final class DirectoryChangeWatchTest extends TestCase
{
    private const string LOCAL = 'C:/Media/Shows';
    private const string SHARE = '//nas/media/Shows';

    private const int ADDED = 1;
    private const int REMOVED = 2;
    private const int MODIFIED = 3;
    private const int RENAMED_OLD = 4;
    private const int RENAMED_NEW = 5;
    private const int DIRECTORY = 0x10;

    private FakeDirectoryChangeBinding $binding;

    private string|false $shape;

    protected function setUp(): void
    {
        $this->binding = new FakeDirectoryChangeBinding();
        $this->shape = getenv(InstallShape::ENV);
    }

    protected function tearDown(): void
    {
        putenv($this->shape === false ? InstallShape::ENV : InstallShape::ENV . '=' . $this->shape);
    }

    public function testTheBackendDescribesItselfToTheDuty(): void
    {
        $watch = new DirectoryChangeWatch([self::LOCAL], $this->binding, new FakeDirectoryHandleOpener());

        self::assertSame(LogChannel::READ_DIRECTORY_CHANGES, $watch->name());
        self::assertTrue($watch->watchesNewDirectories(), 'A subtree read covers folders created later.');
        self::assertFalse($watch->hasWatchLimit(), 'Windows has no per-user watch limit to count against.');
        self::assertFalse($watch->isRunning(), 'Nothing runs before the start.');
    }

    public function testAStartHandsEveryRootToTheOpenerAndReturnsAtOnce(): void
    {
        $opener = FakeDirectoryHandleOpener::answering();
        $watch = new DirectoryChangeWatch([self::LOCAL, self::SHARE], $this->binding, $opener);

        self::assertTrue($watch->start()->isSuccess());
        self::assertSame([[self::LOCAL, self::SHARE]], $opener->started);
        self::assertTrue($watch->isRunning());
        self::assertSame([], $this->binding->arms, 'A start arms nothing until the opener answers.');
    }

    public function testAStartFailsWithNoPathsWithoutABindingAndWhenTheOpenerCannotStart(): void
    {
        self::assertTrue((new DirectoryChangeWatch([], $this->binding, new FakeDirectoryHandleOpener()))->start()->isFailure());

        $unbound = new DirectoryChangeWatch([self::LOCAL], null, new FakeDirectoryHandleOpener());
        $start = $unbound->start();
        self::assertTrue($start->isFailure());
        self::assertStringContainsString('FFI', $start->getMessage());

        $opener = new FakeDirectoryHandleOpener();
        $opener->starts = false;
        $stalled = new DirectoryChangeWatch([self::LOCAL], $this->binding, $opener);
        self::assertTrue($stalled->start()->isFailure());
        self::assertFalse($stalled->isRunning());
    }

    /** @return iterable<string, array{int, int, string|null}> */
    public static function localRows(): iterable
    {
        yield 'added file' => [self::ADDED, 0, 'CREATE|C:/Media/Shows/Show/ep.mkv'];
        yield 'added folder' => [self::ADDED, self::DIRECTORY, 'CREATE,ISDIR|C:/Media/Shows/Show/ep.mkv'];
        yield 'modified file' => [self::MODIFIED, 0, 'CLOSE_WRITE|C:/Media/Shows/Show/ep.mkv'];
        yield 'modified folder' => [self::MODIFIED, self::DIRECTORY, null];
        yield 'new name of a file' => [self::RENAMED_NEW, 0, 'MOVED_TO|C:/Media/Shows/Show/ep.mkv'];
        yield 'new name of a folder' => [self::RENAMED_NEW, self::DIRECTORY, 'MOVED_TO,ISDIR|C:/Media/Shows/Show/ep.mkv'];
        yield 'old name of a file' => [self::RENAMED_OLD, 0, 'MOVED_FROM|C:/Media/Shows/Show/ep.mkv'];
        yield 'old name of a folder' => [self::RENAMED_OLD, self::DIRECTORY, 'MOVED_FROM,ISDIR|C:/Media/Shows/Show/ep.mkv'];
        yield 'removed file' => [self::REMOVED, 0, 'DELETE|C:/Media/Shows/Show/ep.mkv'];
        yield 'removed folder' => [self::REMOVED, self::DIRECTORY, 'DELETE,ISDIR|C:/Media/Shows/Show/ep.mkv'];
        yield 'an action Windows may add later' => [9, 0, null];
    }

    /**
     * Every local row of FILESYSTEM_WATCHING.md "The line vocabulary", where extended
     * information gives each entry its kind.
     */
    #[DataProvider('localRows')]
    #[RequiresOperatingSystemFamily('Windows')]
    public function testALocalRootMapsEachActionToItsInotifyLine(int $action, int $attributes, ?string $expected): void
    {
        $watch = $this->watching([self::LOCAL]);
        $this->binding->complete(101, ['bytes' => FakeDirectoryChangeBinding::buffer([['action' => $action, 'name' => 'Show\\ep.mkv', 'attributes' => $attributes]], true), 'error' => 0]);

        self::assertSame($expected === null ? [] : [$expected], $watch->readLines(0.0)['events']);
    }

    /** @return iterable<string, array{int, string}> */
    public static function shareRows(): iterable
    {
        yield 'added' => [self::ADDED, 'CREATE,KIND_UNKNOWN'];
        yield 'modified' => [self::MODIFIED, 'CLOSE_WRITE,KIND_UNKNOWN'];
        yield 'new name' => [self::RENAMED_NEW, 'MOVED_TO,KIND_UNKNOWN'];
        yield 'old name' => [self::RENAMED_OLD, 'MOVED_FROM,KIND_UNKNOWN'];
        yield 'removed' => [self::REMOVED, 'DELETE,KIND_UNKNOWN'];
    }

    /**
     * Every share row of the vocabulary. A share refuses the extended class, so its root reads
     * plainly.
     */
    #[DataProvider('shareRows')]
    #[RequiresOperatingSystemFamily('Windows')]
    public function testAShareRootFallsBackToPlainReadsAndMarksEveryKindUnknown(int $action, string $events): void
    {
        $this->binding->armResults[101] = [DirectoryChangeBinding::ERROR_INVALID_FUNCTION];
        $watch = $this->watching([self::SHARE]);
        $this->binding->complete(101, ['bytes' => FakeDirectoryChangeBinding::buffer([['action' => $action, 'name' => 'Show\\Season 01']], false), 'error' => 0]);

        self::assertSame([$events . '|//nas/media/Shows/Show/Season 01'], $watch->readLines(0.0)['events']);
        self::assertSame([[101, true], [101, false], [101, false]], $this->binding->arms, 'The plain read is armed again after it completes.');
    }

    #[RequiresOperatingSystemFamily('Windows')]
    public function testOneBufferWithSeveralEntriesAndAUnicodeNameDecodesInOrder(): void
    {
        $watch = $this->watching([self::LOCAL]);
        $this->binding->complete(101, ['bytes' => FakeDirectoryChangeBinding::buffer([
            ['action' => self::RENAMED_OLD, 'name' => 'Shōgun', 'attributes' => self::DIRECTORY],
            ['action' => self::RENAMED_NEW, 'name' => 'Shōgun (2024)', 'attributes' => self::DIRECTORY],
            ['action' => self::ADDED, 'name' => 'Shōgun (2024)\\日本語.ass'],
        ], true), 'error' => 0]);

        self::assertSame([
            'MOVED_FROM,ISDIR|C:/Media/Shows/Shōgun',
            'MOVED_TO,ISDIR|C:/Media/Shows/Shōgun (2024)',
            'CREATE|C:/Media/Shows/Shōgun (2024)/日本語.ass',
        ], $watch->readLines(0.0)['events']);
    }

    /** An empty read and ERROR_NOTIFY_ENUM_DIR each mean an overflow, and reading goes on. */
    public function testAnOverflowNamesItsRootAndKeepsReading(): void
    {
        $watch = $this->watching([self::LOCAL, self::SHARE], [['handle' => 101, 'error' => 0], ['handle' => 102, 'error' => 0]]);
        $this->binding->complete(101, ['bytes' => '', 'error' => 0]);
        $this->binding->complete(102, ['bytes' => '', 'error' => 1022]);

        self::assertSame(['OVERFLOW|' . self::LOCAL, 'OVERFLOW|' . self::SHARE], $watch->readLines(0.0)['events']);
        self::assertTrue($watch->isRunning());
        self::assertCount(4, $this->binding->arms, 'Each root is armed again after its overflow.');
    }

    /** A drive root's recycle bin and a NAS snapshot raise no event, as the walk never reads them. */
    #[RequiresOperatingSystemFamily('Windows')]
    public function testASystemFolderBelowTheRootIsDropped(): void
    {
        $watch = $this->watching([self::LOCAL]);
        $this->binding->complete(101, ['bytes' => FakeDirectoryChangeBinding::buffer([
            ['action' => self::ADDED, 'name' => '$RECYCLE.BIN\\S-1-5-21\\$R1A2B3.mkv'],
            ['action' => self::ADDED, 'name' => '#snapshot', 'attributes' => self::DIRECTORY],
            ['action' => self::ADDED, 'name' => 'Show\\@eaDir\\ep.mkv'],
            ['action' => self::ADDED, 'name' => 'Show\\ep.mkv'],
        ], true), 'error' => 0]);

        self::assertSame(['CREATE|C:/Media/Shows/Show/ep.mkv'], $watch->readLines(0.0)['events']);
    }

    /** The app's own temporary output, its trash, a write probe and Samba's temporary names. */
    #[RequiresOperatingSystemFamily('Windows')]
    public function testTheAppsOwnPathsAndSambasTemporaryNamesAreDropped(): void
    {
        $watch = $this->watching([self::LOCAL]);
        $this->binding->complete(101, ['bytes' => FakeDirectoryChangeBinding::buffer([
            ['action' => self::ADDED, 'name' => 'Show\\.tmp', 'attributes' => self::DIRECTORY],
            ['action' => self::ADDED, 'name' => 'Show\\.tmp\\ep.mkv'],
            ['action' => self::RENAMED_NEW, 'name' => '.trash\\Show\\ep.mkv'],
            ['action' => self::ADDED, 'name' => '.write-probe-5f2c'],
            ['action' => self::ADDED, 'name' => '.::TMPNAME:D:12%34:Show', 'attributes' => self::DIRECTORY],
            ['action' => self::RENAMED_OLD, 'name' => '.::TMPNAME:D:12%34:Show', 'attributes' => self::DIRECTORY],
            ['action' => self::RENAMED_NEW, 'name' => 'Show', 'attributes' => self::DIRECTORY],
            ['action' => self::ADDED, 'name' => '.tmpfoo\\ep.mkv'],
        ], true), 'error' => 0]);

        self::assertSame([
            'MOVED_TO,ISDIR|C:/Media/Shows/Show',
            'CREATE|C:/Media/Shows/.tmpfoo/ep.mkv',
        ], $watch->readLines(0.0)['events']);
    }

    /** A read that completes with an error ends the backend with one line naming the root. */
    public function testAFailedReadEndsTheBackendAndNamesTheRoot(): void
    {
        $watch = $this->watching([self::SHARE]);
        $this->binding->complete(101, ['bytes' => '', 'error' => 64]);

        $output = $watch->readLines(0.0);

        self::assertSame([], $output['events']);
        self::assertSame(['Stopped watching //nas/media/Shows, because Windows ended its change reports (error 64, network name no longer available).'], $output['errors']);
        self::assertFalse($watch->isRunning());
        self::assertSame([101], $this->binding->closed);
        self::assertSame(['events' => [], 'errors' => []], $watch->readLines(0.0), 'A failed backend reads nothing more.');
    }

    public function testARootThatCannotBeArmedAgainEndsTheBackend(): void
    {
        $this->binding->armResults[101] = [0, 6];
        $watch = $this->watching([self::LOCAL]);
        $this->binding->complete(101, ['bytes' => FakeDirectoryChangeBinding::buffer([['action' => self::ADDED, 'name' => 'a.mkv']], true), 'error' => 0]);

        $output = $watch->readLines(0.0);

        self::assertSame(['CREATE|C:/Media/Shows/a.mkv'], $output['events'], 'The read that completed is still reported.');
        self::assertSame(['Stopped watching C:/Media/Shows, because Windows refused to report its changes again (error 6).'], $output['errors']);
        self::assertFalse($watch->isRunning());
    }

    public function testARootNeitherReadCanArmFailsTheBackend(): void
    {
        $this->binding->armResults[101] = [DirectoryChangeBinding::ERROR_INVALID_FUNCTION, 87];
        $watch = $this->watching([self::LOCAL]);

        self::assertSame(['Could not watch C:/Media/Shows, because Windows refused to report its changes (error 87).'], $watch->readLines(0.0)['errors']);
        self::assertFalse($watch->isRunning());
        self::assertSame([101], $this->binding->closed);
    }

    /** @return iterable<string, array{string, int, string, ?string}> */
    public static function openFailures(): iterable
    {
        yield 'missing folder' => [self::LOCAL, 3, 'Could not watch C:/Media/Shows, because Windows could not open it (error 3, path not found).', null];
        yield 'local access denied' => [self::LOCAL, 5, 'Could not watch C:/Media/Shows, because Windows could not open it (error 5, access denied).', null];
        yield 'share refusing the service account' => [
            self::SHARE,
            5,
            'Could not watch //nas/media/Shows, because Windows could not open it (error 5, access denied). The Windows service'
            . ' runs as a built-in Windows account unless it was told otherwise, and that account has no credentials for'
            . ' a share. Reinstall the service under an account that can open it, with install-service.ps1 -ServiceAccount.',
            'service',
        ];
        yield 'share refusing the Desktop account' => [
            self::SHARE,
            5,
            'Could not watch //nas/media/Shows, because Windows could not open it (error 5, access denied). Tabularr runs'
            . ' under your Windows account here. Check that the share is online and that your account can open it in File Explorer.',
            'desktop',
        ];
        yield 'share refusing a process with no install shape' => [
            self::SHARE,
            5,
            'Could not watch //nas/media/Shows, because Windows could not open it (error 5, access denied). Check that the'
            . ' share is online and that the account running Tabularr can open it.',
            null,
        ];
        yield 'opener that did not answer' => [self::SHARE, DirectoryHandleOpener::NOT_ANSWERED, 'Could not watch //nas/media/Shows, because opening it did not finish within 10 s.', null];
        yield 'opener that ended' => [self::LOCAL, DirectoryHandleOpener::ENDED, 'Could not watch C:/Media/Shows, because the PHP process that opens it ended without an answer.', null];
    }

    #[DataProvider('openFailures')]
    public function testARootThatDidNotOpenFailsTheBackendWithItsReason(string $root, int $error, string $line, ?string $shape): void
    {
        putenv($shape === null ? InstallShape::ENV : InstallShape::ENV . '=' . $shape);
        $watch = $this->watching([$root], [['handle' => -1, 'error' => $error]]);

        self::assertSame([$line], $watch->readLines(0.0)['errors']);
        self::assertFalse($watch->isRunning());
    }

    /**
     * An opener that never started fails every root, and the backend says once that the start
     * failed rather than blaming each root.
     */
    public function testAnOpenerThatDidNotStartIsOneLineThatBlamesNoRoot(): void
    {
        $watch = $this->watching([self::LOCAL, self::SHARE], [
            ['handle' => -1, 'error' => DirectoryHandleOpener::NOT_STARTED],
            ['handle' => -1, 'error' => DirectoryHandleOpener::NOT_STARTED],
        ]);

        self::assertSame(
            ['Could not watch the library folders, because the PHP process that opens them did not start within 30 s.'],
            $watch->readLines(0.0)['errors'],
        );
        self::assertFalse($watch->isRunning());
    }

    /** The opener answers across passes, and each root is armed in the pass its answer arrives. */
    public function testRootsAreAdoptedAsTheirAnswersArrive(): void
    {
        $opener = FakeDirectoryHandleOpener::answering([], [['handle' => 101, 'error' => 0]], [['handle' => 102, 'error' => 0]]);
        $watch = new DirectoryChangeWatch([self::LOCAL, self::SHARE], $this->binding, $opener);
        self::assertTrue($watch->start()->isSuccess());

        $watch->readLines(0.0);
        self::assertSame([], $this->binding->arms);
        $watch->readLines(0.0);
        self::assertSame([[101, true]], $this->binding->arms);
        $this->binding->complete(101, ['bytes' => FakeDirectoryChangeBinding::buffer([['action' => self::ADDED, 'name' => 'a.mkv']], true), 'error' => 0]);
        self::assertSame(['CREATE|C:/Media/Shows/a.mkv'], $watch->readLines(0.0)['events'], 'A watched root reports while the next one is still opening.');
        self::assertSame([[101, true], [102, true], [101, true]], $this->binding->arms);
    }

    /** With no root armed yet, the pass waits on the opener rather than on a read. */
    public function testAPassWithNothingArmedWaitsOnTheOpener(): void
    {
        $opener = FakeDirectoryHandleOpener::answering([], []);
        $watch = new DirectoryChangeWatch([self::LOCAL], $this->binding, $opener);
        self::assertTrue($watch->start()->isSuccess());

        $watch->readLines(0.2);

        self::assertSame(0.0, $opener->timeouts[0]);
        self::assertGreaterThan(0.0, $opener->timeouts[1]);
        self::assertSame([], $this->binding->waits);
    }

    /** The wait takes the first 64 roots, and every root is still collected on each pass. */
    public function testMoreThan64RootsWaitOnTheFirst64AndPollTheRest(): void
    {
        $paths = [];
        $answers = [];
        for ($i = 0; $i < 70; $i++) {
            $paths[] = 'C:/Media/Root' . $i;
            $answers[] = ['handle' => 1000 + $i, 'error' => 0];
        }
        $watch = $this->watching($paths, $answers);
        $watch->readLines(0.01);

        self::assertNotSame([], $this->binding->waits);
        self::assertSame(range(1000, 1063), $this->binding->waits[0]);

        $this->binding->complete(1069, ['bytes' => FakeDirectoryChangeBinding::buffer([['action' => self::ADDED, 'name' => 'a.mkv']], true), 'error' => 0]);
        self::assertSame(['CREATE|C:/Media/Root69/a.mkv'], $watch->readLines(0.0)['events']);
    }

    public function testAStopClosesEveryRootAndTheOpenerAndIsSafeTwice(): void
    {
        $opener = FakeDirectoryHandleOpener::answering([['handle' => 101, 'error' => 0], ['handle' => 102, 'error' => 0]]);
        $watch = new DirectoryChangeWatch([self::LOCAL, self::SHARE], $this->binding, $opener);
        self::assertTrue($watch->start()->isSuccess());
        $watch->readLines(0.0);

        $watch->stop();
        $watch->stop();

        self::assertSame([101, 102], $this->binding->closed);
        self::assertSame(2, $opener->stops);
        self::assertFalse($watch->isRunning());
    }

    /** A handle that arrives after a failed root is closed at once, so nothing leaks. */
    public function testAHandleAnsweredAfterAFailureIsClosed(): void
    {
        $watch = $this->watching([self::LOCAL, self::SHARE], [['handle' => -1, 'error' => 3], ['handle' => 102, 'error' => 0]]);

        $watch->readLines(0.0);

        self::assertSame([102], $this->binding->closed);
        self::assertSame([], $this->binding->arms);
    }

    /** A failed backend reads no further answers, so the stop closes the handles they carry. */
    public function testAStopClosesTheHandlesOfAnswersNoPassAdopted(): void
    {
        $opener = FakeDirectoryHandleOpener::answering([['handle' => -1, 'error' => 3]], [['handle' => 102, 'error' => 0], ['handle' => -1, 'error' => 5]]);
        $watch = new DirectoryChangeWatch([self::LOCAL, self::SHARE, 'C:/Media/Movies'], $this->binding, $opener);
        self::assertTrue($watch->start()->isSuccess());
        self::assertNotSame([], $watch->readLines(0.0)['errors']);
        self::assertSame(['events' => [], 'errors' => []], $watch->readLines(0.0));

        $watch->stop();

        self::assertSame([102], $this->binding->closed);
        self::assertSame([0.0, 0.0], $opener->timeouts, 'The stop reads what has arrived and waits for nothing more.');
        self::assertSame(1, $opener->stops);
    }

    public function testAStopBeforeAStartTouchesNothing(): void
    {
        $opener = new FakeDirectoryHandleOpener();
        $watch = new DirectoryChangeWatch([self::LOCAL], $this->binding, $opener);

        $watch->stop();

        self::assertSame([], $this->binding->closed);
        self::assertSame(['events' => [], 'errors' => []], $watch->readLines(0.0));
    }

    /**
     * A started backend whose opener answers with handle 101 for the first root and the
     * given answers otherwise, read once so every answered root is armed.
     *
     * @param list<string> $paths
     * @param list<array{handle: int, error: int}>|null $answers
     */
    private function watching(array $paths, ?array $answers = null): DirectoryChangeWatch
    {
        $opener = FakeDirectoryHandleOpener::answering($answers ?? [['handle' => 101, 'error' => 0]]);
        $watch = new DirectoryChangeWatch($paths, $this->binding, $opener);
        self::assertTrue($watch->start()->isSuccess());

        return $watch;
    }
}
