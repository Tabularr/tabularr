<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Access;

use App\Config\Model\Library;
use App\Config\Model\LibraryKind;
use App\Config\Model\LibraryPath;
use App\Core\Files\DirectoryWriteProbe;
use App\Core\Files\DirectoryWriteProbeRecord;
use App\Core\Files\DirectoryWriteProbeRepository;
use App\Core\Files\WritePolicy;
use App\Core\Files\WriteProbeKind;
use App\Core\Files\WriteProbeResult;
use App\Core\Files\WriteProbeStatus;
use App\Core\Lifecycle\InstallShape;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Access\LibraryRootWriteVerifier;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Files\FixedDirectoryWriteProbe;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Files\ProbeGuardFactory;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * What the scan writes down about each library root, which is the only thing
 * {@see \App\Library\Access\LibraryWriteAccess}, the health row and the Libraries page
 * chip ever read.
 *
 * Two of these cases are about what it does not do. A root it probes once per run is the
 * difference between a scan that costs one small write and one that costs a write per touched
 * folder forever, and a read-only library it leaves alone is the difference between a health
 * row that names a real fault and one that reports a choice the user made.
 */
#[AllowMockObjectsWithoutExpectations]
final class LibraryRootWriteVerifierTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string LIBRARY = '/data/media';
    private const string ARCHIVE = '/data/archive';
    private const string WORK_FOLDER = '/downloads';

    /** @var array<string, array{kind: WriteProbeKind, result: WriteProbeResult}> */
    private array $recorded = [];

    /** @var list<string> */
    private array $forgotten = [];

    /** @var array<string, DirectoryWriteProbeRecord> What the repository holds before the call. */
    private array $existing = [];

    /** The install shape before a test set one, false when none was set, null when untouched. */
    private string|false|null $previousShape = null;

    protected function tearDown(): void
    {
        if ($this->previousShape !== null) {
            putenv($this->previousShape === false ? InstallShape::ENV : InstallShape::ENV . '=' . $this->previousShape);
            $this->previousShape = null;
        }
        parent::tearDown();
    }

    public function testSkippedAndReadOnlyRootsDoNotStopLaterWritableRoots(): void
    {
        $probe = new FixedDirectoryWriteProbe();
        $this->verifier(probe: $probe)->verify(['', '/unowned', ' ' . self::ARCHIVE . ' ', ' ' . self::LIBRARY . ' ']);
        self::assertSame([self::LIBRARY], $probe->probed);
        self::assertSame([self::ARCHIVE, self::LIBRARY], array_keys($this->recorded));
        self::assertSame(0, $this->recorded[self::ARCHIVE]['result']->durationMs);
    }

    public function testRecheckFiltersHealthyRootsAndContinuesAfterReadOnlyAndSilentRoots(): void
    {
        $this->existing = [
            self::ARCHIVE => $this->stored(self::ARCHIVE, WriteProbeStatus::NotWritable),
            self::LIBRARY => $this->stored(self::LIBRARY, WriteProbeStatus::NotWritable),
        ];
        $poller = new \Tests\Support\Files\HeldPathAnswerPoller();
        $probe = new FixedDirectoryWriteProbe();
        $this->verifier(probe: $probe, poller: $poller)->recheckRefused();
        self::assertSame([self::LIBRARY], $poller->calls[0]['paths']);
        self::assertSame([self::ARCHIVE], $this->forgotten);
        self::assertSame([self::LIBRARY], $probe->probed);

        $this->recorded = [];
        $this->existing = [self::LIBRARY => $this->stored(self::LIBRARY, WriteProbeStatus::Writable)];
        $this->verifier(probe: $probe)->recheckRefused();
        self::assertSame([], $this->recorded);
    }

    public function testAWalkedRootIsRecordedAgainstItsLibraryPath(): void
    {
        $this->verifier()->verify([self::LIBRARY . '/Movies/Dune (2021)']);

        self::assertSame(
            [self::LIBRARY],
            array_keys($this->recorded),
            'The row is keyed on the library path, not on the folder the walk happened to visit.',
        );
        self::assertSame(WriteProbeKind::Library, $this->recorded[self::LIBRARY]['kind']);
        self::assertSame(WriteProbeStatus::Writable, $this->recorded[self::LIBRARY]['result']->status);
    }

    /**
     * The bound that keeps the table the size of the configuration.
     *
     * The watcher enqueues a scan per touched folder, so recording the walked folder would add
     * a row per folder and never remove one.
     */
    public function testSeveralWalkedRootsInOneLibraryProbeItOnce(): void
    {
        $probe = new FixedDirectoryWriteProbe();

        $this->verifier(probe: $probe)->verify([
            self::LIBRARY . '/Movies',
            self::LIBRARY . '/Series',
            self::LIBRARY,
        ]);

        self::assertSame([self::LIBRARY], $probe->probed);
        self::assertSame([self::LIBRARY], array_keys($this->recorded));
    }

    /** A refusal is recorded with the filesystem's own reason, which is the useful half. */
    public function testARefusedRootIsRecordedWithItsReason(): void
    {
        $probe = new FixedDirectoryWriteProbe([
            self::LIBRARY => WriteProbeResult::notWritable('Permission denied', 3),
        ]);

        $this->verifier(probe: $probe)->verify([self::LIBRARY]);

        $result = $this->recorded[self::LIBRARY]['result'];
        self::assertSame(WriteProbeStatus::NotWritable, $result->status);
        self::assertSame('Permission denied', $result->detail);
    }

    /**
     * A library the user set to read only is never probed and never keeps a row.
     *
     * Probing it would write into storage the app was told to leave alone, and a row would
     * report a fault about a choice the user made deliberately.
     */
    public function testAReadOnlyLibraryIsNotProbedAndItsRowIsDropped(): void
    {
        $probe = new FixedDirectoryWriteProbe();
        $archive = $this->createTemporaryDirectory('verifier-archive');

        $this->verifier(probe: $probe, archive: $archive)->verify([$archive . '/Old']);

        self::assertSame([], $probe->probed);
        self::assertSame([], $this->recorded);
        self::assertSame([$archive], $this->forgotten);
    }

    /** A read-only root that is not there is still a fault, so it keeps a Missing row without a probe. */
    public function testAReadOnlyRootThatDoesNotExistKeepsAMissingRow(): void
    {
        $probe = new FixedDirectoryWriteProbe();

        $this->verifier(probe: $probe)->verify([self::ARCHIVE . '/Old']);

        self::assertSame([], $probe->probed);
        self::assertSame([], $this->forgotten);
        self::assertArrayHasKey(self::ARCHIVE, $this->recorded);
        self::assertSame(WriteProbeStatus::Missing, $this->recorded[self::ARCHIVE]['result']->status);
    }

    /**
     * While Library Access is read only, a save treats every root as marked read only. An
     * existing root is not probed and loses its row, and a missing one is still recorded.
     */
    public function testWhileTheAppIsReadOnlyASaveProbesNothing(): void
    {
        $probe = new FixedDirectoryWriteProbe();
        $library = $this->createTemporaryDirectory('verifier-library');
        $policy = FixedWritePolicy::globallyReadOnly();

        $this->verifier(probe: $probe, library: $library, policy: $policy)->verify([$library]);
        $this->verifier(probe: $probe, policy: $policy)->verify([self::LIBRARY]);

        self::assertSame(
            [[], [$library], [self::LIBRARY => WriteProbeStatus::Missing]],
            [$probe->probed, $this->forgotten, array_map(static fn(array $row): WriteProbeStatus => $row['result']->status, $this->recorded)],
        );
    }

    /** The recheck writes nothing and records nothing while Library Access is read only. */
    public function testTheRecheckIdlesWhileTheAppIsReadOnly(): void
    {
        $this->existing = [self::LIBRARY => $this->stored(self::LIBRARY, WriteProbeStatus::NotWritable)];
        $poller = new \Tests\Support\Files\HeldPathAnswerPoller();
        $probe = new FixedDirectoryWriteProbe();

        $this->verifier(probe: $probe, poller: $poller, policy: FixedWritePolicy::globallyReadOnly())->recheckRefused();

        self::assertSame([[], [], [], []], [$probe->probed, $poller->calls, $this->recorded, $this->forgotten]);
    }

    /**
     * Turning Library Access to Read and Write probes each writable root once. The policy still
     * says read only, as this request's Config does, and is not asked. A read-only root is only
     * checked for presence, and a work folder is not a library root.
     */
    public function testEveryRootIsProbedOnceWhenTheAppTurnsToReadAndWrite(): void
    {
        $probe = new FixedDirectoryWriteProbe();

        $this->verifier(probe: $probe, policy: FixedWritePolicy::globallyReadOnly())->verifyEveryRoot();

        self::assertSame(
            [[self::LIBRARY], [self::LIBRARY => WriteProbeStatus::Writable, self::ARCHIVE => WriteProbeStatus::Missing]],
            [$probe->probed, array_map(static fn(array $row): WriteProbeStatus => $row['result']->status, $this->recorded)],
        );
    }

    /**
     * Every configured root that is not there is recorded Missing, read-only ones included, with
     * one notice each, and a second pass records it again without another notice.
     */
    public function testAPresenceRecheckRecordsEveryMissingRootOnce(): void
    {
        $logger = new SpyLogger();
        $probe = new FixedDirectoryWriteProbe();

        $this->verifier(probe: $probe, logger: $logger)->recheckPresence();

        self::assertSame([self::LIBRARY, self::ARCHIVE], array_keys($this->recorded), 'A work folder is not a library root.');
        foreach ($this->recorded as $record) {
            self::assertSame([WriteProbeKind::Library, WriteProbeStatus::Missing], [$record['kind'], $record['result']->status]);
        }
        self::assertSame([], $probe->probed, 'Presence is a stat, never a write.');
        self::assertCount(2, $logger->messagesAt(LogLevel::Notice));
        self::assertSame([], $logger->messagesAt(LogLevel::Warning));

        $this->existing = [
            self::LIBRARY => $this->stored(self::LIBRARY, WriteProbeStatus::Missing),
            self::ARCHIVE => $this->stored(self::ARCHIVE, WriteProbeStatus::Missing),
        ];
        $this->verifier(probe: $probe, logger: $logger)->recheckPresence();

        self::assertCount(2, $logger->messagesAt(LogLevel::Notice), 'A root still missing is not announced again.');
    }

    /**
     * A missing root whose whole drive does not open says so, which is how Status tells a
     * service's invisible drive letter from a missing folder without a stat of its own.
     */
    public function testAPresenceRecheckSaysWhenTheWholeDriveIsInvisible(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('A drive letter is a drive only on Windows.');
        }
        $absent = null;
        foreach (range('Q', 'Z') as $letter) {
            if (!is_dir($letter . ':/')) {
                $absent = $letter;
                break;
            }
        }
        if ($absent === null) {
            self::markTestSkipped('Every letter from Q: to Z: is in use on this host.');
        }
        $library = $absent . ':/Movies';
        $archive = $this->createTemporaryDirectory('verifier-archive-parent') . '/gone';

        $this->verifier(library: $library, archive: $archive)->recheckPresence();

        self::assertSame(LibraryRootWriteVerifier::DRIVE_INVISIBLE_DETAIL, $this->recorded[$library]['result']->detail);
        self::assertSame('The folder does not exist.', $this->recorded[$archive]['result']->detail);
    }

    /** A root recorded Missing that exists again loses its row, which clears the Status item. */
    public function testAPresenceRecheckForgetsARootThatExistsAgain(): void
    {
        $library = $this->createTemporaryDirectory('verifier-library');
        $this->existing = [$library => $this->stored($library, WriteProbeStatus::Missing)];
        $logger = new SpyLogger();

        $this->verifier(logger: $logger, library: $library)->recheckPresence();

        self::assertSame([$library], $this->forgotten);
        self::assertArrayNotHasKey($library, $this->recorded);
        self::assertCount(1, array_filter(
            $logger->messagesAt(LogLevel::Info),
            static fn(string $message): bool => str_contains($message, 'exists again'),
        ));
    }

    /**
     * A root Windows keeps the service's account out of reads as missing to PHP. It is recorded
     * as refused instead, with one warning that names Setup's fix, read only or not.
     */
    public function testAPresenceRecheckRecordsARefusedRootOnceWithSetupsFix(): void
    {
        $library = 'C:/Users/owner/Videos/Movies';
        $archive = 'C:/Users/owner/Videos/Archive';
        $logger = new SpyLogger();
        $probe = new FixedDirectoryWriteProbe(refused: [$library, $archive]);
        $this->withShape('service');

        $this->verifier(probe: $probe, logger: $logger, library: $library, archive: $archive)->recheckPresence();

        foreach ([$library, $archive] as $root) {
            self::assertSame(WriteProbeStatus::NotWritable, $this->recorded[$root]['result']->status);
            self::assertSame(DirectoryWriteProbe::REFUSED_DETAIL, $this->recorded[$root]['result']->detail);
        }
        $warnings = $logger->messagesAt(LogLevel::Warning);
        self::assertCount(2, $warnings);
        self::assertStringContainsString('Run Setup again', $warnings[0]);
        self::assertSame([], $logger->messagesAt(LogLevel::Notice), 'A refused root is not announced as missing.');

        $this->existing = [
            $library => $this->stored($library, WriteProbeStatus::NotWritable, detail: DirectoryWriteProbe::REFUSED_DETAIL),
            $archive => $this->stored($archive, WriteProbeStatus::NotWritable, detail: DirectoryWriteProbe::REFUSED_DETAIL),
        ];
        $this->verifier(probe: $probe, logger: $logger, library: $library, archive: $archive)->recheckPresence();

        self::assertCount(2, $logger->messagesAt(LogLevel::Warning), 'A root still refused is not announced again.');
    }

    /** Outside the Windows service a refused root gets no Setup advice, because Setup grants nothing there. */
    public function testARefusedRootOutsideTheServiceNamesNoSetup(): void
    {
        $library = 'C:/Users/owner/Videos/Movies';
        $logger = new SpyLogger();
        $this->withShape('desktop');

        $this->verifier(probe: new FixedDirectoryWriteProbe(refused: [$library]), logger: $logger, library: $library)->recheckPresence();

        $warnings = $logger->messagesAt(LogLevel::Warning);
        self::assertCount(1, $warnings);
        self::assertStringNotContainsString('Setup', $warnings[0]);
    }

    /** A refused root that opens again, after Setup ran, loses its row with one info line. */
    public function testAPresenceRecheckForgetsARefusedRootThatOpensAgain(): void
    {
        $library = $this->createTemporaryDirectory('verifier-refused');
        $this->existing = [$library => $this->stored($library, WriteProbeStatus::NotWritable, detail: DirectoryWriteProbe::REFUSED_DETAIL)];
        $logger = new SpyLogger();

        $this->verifier(logger: $logger, library: $library)->recheckPresence();

        self::assertSame([$library], $this->forgotten);
        self::assertCount(1, array_filter(
            $logger->messagesAt(LogLevel::Info),
            static fn(string $message): bool => str_contains($message, 'can open the library path'),
        ));
    }

    /** The refusal recheck keeps a refused read-only root's row, which the presence recheck owns. */
    public function testARecheckKeepsARefusedReadOnlyRoot(): void
    {
        $this->existing = [self::ARCHIVE => $this->stored(self::ARCHIVE, WriteProbeStatus::NotWritable, detail: DirectoryWriteProbe::REFUSED_DETAIL)];
        $probe = new FixedDirectoryWriteProbe();

        $this->verifier(probe: $probe)->recheckRefused();

        self::assertSame([], $probe->probed);
        self::assertSame([], $this->forgotten);
    }

    /** A save of a library path the service cannot write warns with Setup's fix. */
    public function testASaveOfARefusedLocalRootWarnsWithSetupsFix(): void
    {
        $library = 'D:/Media/Movies';
        $logger = new SpyLogger();
        $this->withShape('service');
        $probe = new FixedDirectoryWriteProbe([$library => WriteProbeResult::notWritable('Permission denied', 2)]);

        $this->verifier(probe: $probe, logger: $logger, library: $library)->verify([$library]);

        $warnings = $logger->messagesAt(LogLevel::Warning);
        self::assertCount(1, $warnings);
        self::assertStringContainsString('Permission denied.', $warnings[0]);
        self::assertStringContainsString('Run Setup again', $warnings[0]);
    }

    /** A library path that takes new files and refuses their delete warns in those words. */
    public function testARootThatRefusesDeletesWarnsThatTabularrCanAddFilesButNotDeleteThem(): void
    {
        $logger = new SpyLogger();
        $this->withShape('desktop');
        $probe = new FixedDirectoryWriteProbe([self::LIBRARY => WriteProbeResult::notWritable(DirectoryWriteProbe::UNDELETABLE_DETAIL, 2)]);

        $this->verifier(probe: $probe, logger: $logger)->verify([self::LIBRARY]);

        $warnings = $logger->messagesAt(LogLevel::Warning);
        self::assertCount(1, $warnings);
        self::assertSame(
            'Tabularr can add files to the library path ' . self::LIBRARY . ' but not delete them, so tasks that'
            . ' replace, move, or delete files there will not run.',
            $warnings[0],
        );
    }

    /** A root whose share does not answer is left to UnreachableRootHealthCheck, and not stat'ed. */
    public function testAPresenceRecheckLeavesARootThatDoesNotAnswer(): void
    {
        $poller = new \Tests\Support\Files\HeldPathAnswerPoller();
        $poller->hold(self::LIBRARY);

        $this->verifier(poller: $poller)->recheckPresence();

        self::assertSame([self::ARCHIVE], array_keys($this->recorded));
    }

    /**
     * A root whose question outlasted the pass that asked waits one more pass, because its late
     * answer may be a stat that failed after a long wait, and a stat here would wait as long
     * again in the runner. The pass after asks afresh and records it.
     */
    public function testAPresenceRecheckLeavesARootThatAnsweredLateForTheNextPass(): void
    {
        $poller = new \Tests\Support\Files\HeldPathAnswerPoller();
        $poller->hold(self::LIBRARY);
        $this->verifier(poller: $poller)->recheckPresence();
        $poller->release(self::LIBRARY);

        $this->verifier(poller: $poller)->recheckPresence();
        self::assertSame([self::ARCHIVE], array_keys($this->recorded));

        $this->verifier(poller: $poller)->recheckPresence();
        self::assertArrayHasKey(self::LIBRARY, $this->recorded);
        self::assertSame(WriteProbeStatus::Missing, $this->recorded[self::LIBRARY]['result']->status);
    }

    /** A directory no configured library owns is nobody's row, so nothing is written. */
    public function testARootOutsideEveryLibraryIsIgnored(): void
    {
        $probe = new FixedDirectoryWriteProbe();

        $this->verifier(probe: $probe)->verify(['/tmp/scratch', '', '   ']);

        self::assertSame([], $probe->probed);
        self::assertSame([], $this->recorded);
        self::assertSame([], $this->forgotten);
    }

    /**
     * A work folder is never probed. A probe writes into the folder, and a work folder is a
     * folder the user did not hand the app as a library.
     */
    public function testAWorkFolderIsNeverProbed(): void
    {
        $probe = new FixedDirectoryWriteProbe();

        $this->verifier(probe: $probe)->verify([self::WORK_FOLDER . '/Release', self::WORK_FOLDER]);

        self::assertSame([], $probe->probed);
        self::assertSame([], $this->recorded);
    }

    /** A run that walked nothing has learned nothing, and writes nothing. */
    public function testNoWalkedRootsWritesNothing(): void
    {
        $this->verifier()->verify([]);

        self::assertSame([], $this->recorded);
        self::assertSame([], $this->forgotten);
    }

    /**
     * A root the guard has already given up on is recorded as skipped rather than left out.
     *
     * Leaving it out would let the Libraries page fall back to the never-probed answer, which
     * reads as writable. Saying it was not checked is the honest version of the same state.
     */
    public function testARootTheGuardSkipsIsRecordedAsUnknown(): void
    {
        $probe = new FixedDirectoryWriteProbe();

        $this->verifier(probe: $probe, guard: ProbeGuardFactory::skipping(self::LIBRARY))
            ->verify([self::LIBRARY]);

        self::assertSame([], $probe->probed, 'the guard decides, and a skipped root is not touched');
        $result = $this->recorded[self::LIBRARY]['result'];
        self::assertSame(WriteProbeStatus::Unknown, $result->status);
        self::assertNotSame('', $result->detail, 'a skip says why it was skipped');
    }

    /** A path that has left the configuration loses its row rather than reporting forever. */
    public function testForgetDropsTheRow(): void
    {
        $this->verifier()->forget(self::LIBRARY);

        self::assertSame([self::LIBRARY], $this->forgotten);
    }

    /**
     * A restart after the account joins the folder's group clears the row, because only the
     * roots last found refused are probed again and the new answer is recorded.
     */
    public function testARecheckProbesOnlyTheRefusedLibraryRootsAndRecordsTheAnswer(): void
    {
        $this->existing = [
            self::LIBRARY => $this->stored(self::LIBRARY, WriteProbeStatus::NotWritable),
            '/data/healthy' => $this->stored('/data/healthy', WriteProbeStatus::Writable),
            '/var/lib/app/logs' => $this->stored('/var/lib/app/logs', WriteProbeStatus::NotWritable, WriteProbeKind::App),
        ];
        $probe = new FixedDirectoryWriteProbe();

        $this->verifier(probe: $probe)->recheckRefused();

        self::assertSame([self::LIBRARY], $probe->probed, 'A healthy root and an app directory are never written by a recheck.');
        self::assertSame(WriteProbeStatus::Writable, $this->recorded[self::LIBRARY]['result']->status);
    }

    /** A root that is still refused is recorded again without a warning every ten minutes. */
    public function testARecheckThatIsStillRefusedDoesNotWarnAgain(): void
    {
        $this->existing = [self::LIBRARY => $this->stored(self::LIBRARY, WriteProbeStatus::NotWritable)];
        $probe = new FixedDirectoryWriteProbe([self::LIBRARY => WriteProbeResult::notWritable('Permission denied', 1)]);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('warning');

        $this->verifier(probe: $probe, logger: $logger)->recheckRefused();

        self::assertSame(WriteProbeStatus::NotWritable, $this->recorded[self::LIBRARY]['result']->status);
    }

    /**
     * A refused root whose share does not answer is left for the next recheck. The recheck
     * runs in the background runner, and a write into a silent hard NFS mount would hold the
     * runner in the kernel.
     */
    public function testARecheckLeavesARootThatDoesNotAnswerForTheNextOne(): void
    {
        $this->existing = [self::LIBRARY => $this->stored(self::LIBRARY, WriteProbeStatus::NotWritable)];
        $probe = new FixedDirectoryWriteProbe();
        $poller = new \Tests\Support\Files\HeldPathAnswerPoller();
        $poller->hold(self::LIBRARY);

        $this->verifier(probe: $probe, poller: $poller)->recheckRefused();

        self::assertSame([], $probe->probed);
        self::assertSame([], $this->recorded);
        self::assertSame([self::LIBRARY], $poller->calls[0]['paths']);

        $poller->release(self::LIBRARY);
        $this->verifier(probe: $probe, poller: $poller)->recheckRefused();
        self::assertSame([], $probe->probed, 'The question the silent recheck opened answered late, so this recheck leaves it too.');

        $this->verifier(probe: $probe, poller: $poller)->recheckRefused();
        self::assertSame([self::LIBRARY], $probe->probed);
    }

    /** A refused root the user has since marked read only loses its row instead of being probed. */
    public function testARecheckDropsARefusedRootNowMarkedReadOnly(): void
    {
        $this->existing = [self::ARCHIVE => $this->stored(self::ARCHIVE, WriteProbeStatus::NotWritable)];
        $probe = new FixedDirectoryWriteProbe();

        $this->verifier(probe: $probe)->recheckRefused();

        self::assertSame([], $probe->probed);
        self::assertSame([self::ARCHIVE], $this->forgotten);
    }

    private function stored(string $path, WriteProbeStatus $status, WriteProbeKind $kind = WriteProbeKind::Library, string $detail = ''): DirectoryWriteProbeRecord
    {
        return new DirectoryWriteProbeRecord($path, $kind, $status, $detail, '2026-10-09 10:00:00', 'web');
    }

    /** Sets the install shape this process advertises until the test ends. */
    private function withShape(string $shape): void
    {
        $this->previousShape = getenv(InstallShape::ENV);
        putenv(InstallShape::ENV . '=' . $shape);
    }

    private function verifier(
        ?FixedDirectoryWriteProbe $probe = null,
        ?\App\Core\Files\UnreachableRootGuard $guard = null,
        ?LoggerInterface $logger = null,
        ?\Tests\Support\Files\HeldPathAnswerPoller $poller = null,
        string $library = self::LIBRARY,
        string $archive = self::ARCHIVE,
        ?WritePolicy $policy = null,
    ): LibraryRootWriteVerifier {
        $logger ??= self::createStub(LoggerInterface::class);

        return new LibraryRootWriteVerifier(
            $probe ?? new FixedDirectoryWriteProbe(),
            $this->probes(),
            FixedLibraryRegistry::of([
                new Library('library', 'Library', '', [
                    new LibraryPath($library, 'movie', 1, null, false, readOnly: false),
                    new LibraryPath($archive, 'movie', 1, null, false, readOnly: true),
                ]),
                new Library('downloads', 'Downloads', '', [
                    new LibraryPath(self::WORK_FOLDER, 'unknown', 1, null, false),
                ], LibraryKind::WorkFolder),
            ]),
            $guard ?? ProbeGuardFactory::probesEverything(),
            $logger,
            new ResultHandler($logger),
            $poller ?? new \Tests\Support\Files\HeldPathAnswerPoller(),
            $policy ?? FixedWritePolicy::readAndWrite(),
        );
    }

    /** @return DirectoryWriteProbeRepository&\PHPUnit\Framework\MockObject\MockObject */
    private function probes(): DirectoryWriteProbeRepository
    {
        $probes = $this->createMock(DirectoryWriteProbeRepository::class);
        $probes->method('record')->willReturnCallback(
            function (string $path, WriteProbeKind $kind, WriteProbeResult $result): Result {
                $this->recorded[$path] = ['kind' => $kind, 'result' => $result];

                return Result::success('stored', LogLevel::Debug);
            },
        );
        $probes->method('all')->willReturnCallback(fn(): Result => Result::successWithArray($this->existing));
        $probes->method('forget')->willReturnCallback(
            function (string $path): Result {
                $this->forgotten[] = $path;

                return Result::success('forgotten', LogLevel::Debug);
            },
        );

        return $probes;
    }
}
