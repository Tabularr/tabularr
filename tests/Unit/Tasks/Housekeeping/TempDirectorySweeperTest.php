<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Housekeeping;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Files\EndedOutputTemps;
use App\Core\Files\HeldOutputTemps;
use App\Core\Files\TempFileRegistry;
use App\Core\Files\WritePolicy;
use App\Core\Files\WriteRefusal;
use App\Core\Files\WriteVerdict;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\DirectoryTools;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Tasks\Housekeeping\TempDirectorySweeper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesDirectoryLinks;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Temp\ReachesLongSharePaths;

/**
 * The sweeper that removes `{temp_dir}/scratch-{pid}` directories nobody owns any more.
 *
 * The tests that matter here are the ones about what it must NOT delete. `temp_dir` is a
 * user-configurable path that may point at a shared scratch volume, and a live scan's
 * working directory is one `rm -rf` away from a corrupted run.
 */
final class TempDirectorySweeperTest extends TestCase
{
    use CreatesDirectoryLinks;
    use CreatesTemporaryDirectories;
    use ReachesLongSharePaths;

    /** Above Linux's default `pid_max`, and not a valid Windows process id either. */
    private const int DEAD_PID = 4194304;

    private string $tempDir = '';

    /** @var list<string> The ledger rows {@see sweeper()}'s sweeps dropped. */
    private array $forgotten = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = $this->createTemporaryDirectory('tempsweep');
    }

    protected function tearDown(): void
    {
        $this->removeDirectoryLinks();
        parent::tearDown();
    }

    /**
 * The headline case: a directory named for a PID that is gone, old enough to be
 * abandoned. This is the 384-directory leak on the live server.
 */
    public function testADeadProcessScratchDirectoryIsRemoved(): void
    {
        $dir = $this->makeAgedDir('scratch-999123', 10 * 86400);

        $result = $this->sweeper()->run();

        self::assertTrue($result->isSuccess());
        self::assertDirectoryDoesNotExist($dir);
    }

    /**
 * The one that must never regress. A scan can run for over a day, so age alone would
 * happily delete the scratch space of a worker that is still writing into it.
 */
    public function testALiveProcessScratchDirectorySurvivesHoweverOld(): void
    {
        $livePid = (string) getmypid();
        $dir = $this->makeAgedDir('scratch-' . $livePid, 400 * 86400);

        self::assertTrue($this->sweeper()->run()->isSuccess());

        self::assertDirectoryExists($dir, 'A running process must keep its temp directory.');
    }

    /**
 * PID reuse is why age still matters after the liveness test: an unrelated new
 * process can inherit a dead worker's number. Requiring BOTH means a young directory
 * is kept, which is the safe direction.
 */
    public function testARecentlyUsedScratchDirectoryIsKeptEvenWhenItsProcessIsGone(): void
    {
        $dir = $this->makeAgedDir('scratch-999124', 60);

        self::assertTrue($this->sweeper()->run()->isSuccess());

        self::assertDirectoryExists($dir, 'Below the age threshold nothing is swept.');
    }

    /**
 * `temp_dir` may be shared. Anything whose name this app does not produce is not
 * this app's to delete, however old it is.
 */
    public function testAForeignDirectoryIsNeverTouched(): void
    {
        $dir = $this->makeAgedDir('someone-elses-work', 400 * 86400);

        self::assertTrue($this->sweeper()->run()->isSuccess());

        self::assertDirectoryExists($dir, 'Only names this app creates may be swept.');
    }

    /** Pool scratch directories are ours, and their owners only clean up on a clean exit. */
    public function testAbandonedPoolDirectoriesAreRemoved(): void
    {
        $lanes = $this->makeAgedDir('scan-enrich-lanes-' . self::DEAD_PID . '.6a1b2c3d4e5f6.12345678', 3 * 86400);
        $owned = $this->makeAgedDir('scan-enrich-lanes-' . self::DEAD_PID . '.6a1b2c.123', 3 * 86400);

        self::assertTrue($this->sweeper()->run()->isSuccess());

        self::assertDirectoryDoesNotExist($lanes);
        self::assertDirectoryDoesNotExist($owned);
    }

    /** A clock set forward makes a running scan's scratch look old, and its process id keeps it. */
    public function testALiveScansPoolDirectoryIsKeptHoweverOldItLooks(): void
    {
        $lanes = $this->makeAgedDir('scan-enrich-lanes-' . getmypid() . '.6a1b2c.123', 400 * 86400);

        self::assertTrue($this->sweeper()->run()->isSuccess());

        self::assertDirectoryExists($lanes);
    }

    /**
     * The Temp Directory can be a library's own folder, where a film's folder is named `1917` and a
     * person keeps dot files. None of it is the app's, at any age.
     *
     * @return iterable<string, array{string, bool}>
     */
    public static function whatAPersonKeeps(): iterable
    {
        yield 'a title folder of only digits' => ['1917', true];
        yield 'a title folder of many digits' => ['999123', true];
        yield 'a folder that starts as a scan folder does' => ['scan-enrich-lanes-notes', true];
        yield 'a folder that starts as a scratch folder does' => ['scratch-pad', true];
        yield 'a dot file' => ['.nfo-backup', false];
        yield 'a dot file named as a track' => ['.Show - S01E01.eng.srt', false];
        yield 'a file named as an output' => ['Film.a1b2c3d4.mkv', false];
        yield 'a file' => ['notes.txt', false];
    }

    #[DataProvider('whatAPersonKeeps')]
    public function testAPersonsOwnFilesAndFoldersStayAtAnyAge(string $name, bool $folder): void
    {
        $path = $this->tempDir . '/' . $name;
        if ($folder) {
            $this->makeAgedDir($name, 400 * 86400);
        } else {
            file_put_contents($path, 'x');
            touch($path, time() - 400 * 86400);
        }

        self::assertTrue($this->sweeper()->run()->isSuccess());

        self::assertFileExists($path);
    }

    /** A link leads to a folder the app did not make there. */
    #[DataProvider('directoryLinkKinds')]
    public function testALinkedFolderOfAScratchNameIsKept(string $kind): void
    {
        $target = $this->createTemporaryDirectory('linked');
        file_put_contents($target . '/Heat.mkv', 'x');
        touch($target . '/Heat.mkv', time() - 30 * 86400);
        touch($target, time() - 30 * 86400);
        $this->createDirectoryLink($kind, $target, $this->tempDir . '/scratch-' . self::DEAD_PID);

        self::assertTrue($this->sweeper()->run()->isSuccess());

        self::assertFileExists($target . '/Heat.mkv');
    }

    /** A temp directory that is not configured at all is a no-op, not a failure. */
    public function testAnUnconfiguredTempDirectoryIsANoOp(): void
    {
        $config = self::createStub(Config::class);
        $config->method('getTempDir')->willReturn('');

        $registry = self::createStub(TempFileRegistry::class);
        $registry->method('abandonedBefore')->willReturn(Result::successWithArray([]));

        $result = (new TempDirectorySweeper(
            $config,
            new DirectoryTools(self::createStub(LoggerInterface::class)),
            new EndedOutputTemps(
                $registry,
                $this->held([]),
                $this->writePolicy(WriteVerdict::allowed()),
                \Tests\Support\FileTransferFactory::crossDevice(),
                new ResultHandler(self::createStub(LoggerInterface::class)),
                self::createStub(LoggerInterface::class),
                \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
            ),
            self::createStub(LoggerInterface::class),
        ))->run();

        self::assertTrue($result->isSuccess());
        self::assertSame(0, $result->getValue());
    }

    /** Sanity: the threshold the tests age against is the one the sweeper reads. */
    public function testTheAgeThresholdIsADay(): void
    {
        self::assertSame(86400, SettingsRegistry::TEMP_SWEEP_MIN_AGE_SECONDS);
    }

    /**
 * THE LEDGER HALF, which is the only one that can see a media output temp.
 *
 * A processor's output now goes into a `.tmp/` folder beside the file it replaces, so
 * it is nowhere under the scratch root this class scans. The row is what says where it
 * is. The two conditions are the same pair the directory sweep uses and for the same
 * reasons: a dead PID (a live worker's output is work in flight) AND an age (PID
 * numbers are reused).
 */
    public function testARecordedOutputTempWhoseProcessIsGoneIsRemovedWithItsTmpDirectory(): void
    {
        $library = $this->tempDir . '/Movies/Movie (2020)';
        $tmp = $library . '/.tmp';
        mkdir($tmp, 0777, true);
        $orphan = $tmp . '/Movie.a1b2c3d4.mkv';
        file_put_contents($orphan, 'half a remux');

        $result = $this->sweeper([$orphan => self::DEAD_PID])->run();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFileDoesNotExist($orphan);
        self::assertDirectoryDoesNotExist($tmp, 'an emptied .tmp must not be left in a library folder');
        self::assertDirectoryExists($library, 'and only the .tmp goes — never the folder holding it');
    }

    /**
     * Windows opens a share path past MAX_PATH only in its device spelling, so a sweep that asks
     * about the row's own spelling finds no file there, drops the row, and leaves the file.
     */
    #[Group('long-share-path')]
    public function testARecordedOutputTempOnALongSharePathIsRemovedWithItsTmpDirectory(): void
    {
        $relative = self::longFolderName('a') . '/' . self::longFolderName('b');
        $folder = $this->longShareFolder($this->tempDir, $relative);
        $localTmp = $this->tempDir . '/' . $relative . '/.tmp';
        mkdir($localTmp);
        file_put_contents($localTmp . '/Movie.a1b2c3d4.mkv', 'half a remux');
        $orphan = $folder . '/.tmp/Movie.a1b2c3d4.mkv';

        $result = $this->sweeper([$orphan => self::DEAD_PID])->run();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFileDoesNotExist($localTmp . '/Movie.a1b2c3d4.mkv', 'The file stayed, and its row is gone, so nothing removes it later.');
        self::assertDirectoryDoesNotExist($localTmp, 'An emptied .tmp must not be left in a library folder.');
        self::assertSame(1, $result->getValue());
    }

    public function testARecordedOutputTempOfALiveProcessIsLeftAlone(): void
    {
        $tmp = $this->tempDir . '/Movies/Movie (2020)/.tmp';
        mkdir($tmp, 0777, true);
        $inFlight = $tmp . '/Movie.a1b2c3d4.mkv';
        file_put_contents($inFlight, 'a remux in progress');

        $livePid = getmypid();
        self::assertNotFalse($livePid);

        self::assertTrue($this->sweeper([$inFlight => $livePid])->run()->isSuccess());

        self::assertFileExists($inFlight, 'deleting a live worker\'s output corrupts a running task');
    }

    /**
     * A staged output's run has ended, so its ledger row names a dead process and is past
     * the age threshold. It waits for the user all the same, and the orphan beside it is
     * still swept.
     */
    public function testAStagedOutputWhoseRunHasEndedIsLeftAlone(): void
    {
        $tmp = $this->tempDir . '/Shows/Show/Season 01/.tmp';
        mkdir($tmp, 0777, true);
        $staged = $tmp . '/Show.S01E01-E02.a1b2c3d4.part1.mkv';
        $orphan = $tmp . '/Show.S01E03.e5f6a7b8.mkv';
        file_put_contents($staged, 'a verified part');
        file_put_contents($orphan, 'half a remux');
        touch($staged, time() - 30 * 86400);

        $sweeper = $this->sweeper([$staged => self::DEAD_PID, $orphan => self::DEAD_PID], $this->held([$staged]));

        self::assertTrue($sweeper->run()->isSuccess());
        self::assertFileExists($staged, 'a staged output is kept until the user decides');
        self::assertFileDoesNotExist($orphan);
    }

    /** A staged list that cannot be read is not a license to delete anything. */
    public function testAStagedListThatCannotBeReadLeavesEveryRecordedOutputAlone(): void
    {
        $tmp = $this->tempDir . '/Movies/Movie (2020)/.tmp';
        mkdir($tmp, 0777, true);
        $orphan = $tmp . '/Movie.a1b2c3d4.mkv';
        file_put_contents($orphan, 'half a remux');
        $held = self::createStub(HeldOutputTemps::class);
        $held->method('heldPathKeys')->willReturn(Result::databaseFailure('database is locked'));

        self::assertTrue($this->sweeper([$orphan => self::DEAD_PID], $held)->run()->isSuccess());
        self::assertFileExists($orphan);
    }

    /**
     * A move that ended between the rename aside of its source and the delete left the whole source
     * under a finishing name, recorded for its copy. The sweep removes it once that copy is whole.
     */
    public function testASetAsideSourceWhoseCopyIsWholeIsRemoved(): void
    {
        [$aside, $copy] = $this->setAsideSourceAndCopy('the bytes', 'the bytes');

        $result = $this->sweeper([$aside => self::DEAD_PID], copies: [$aside => $copy])->run();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(1, $result->getValue());
        self::assertFileDoesNotExist($aside);
        self::assertSame('the bytes', file_get_contents($copy));
        self::assertSame([$aside], $this->forgotten);
    }

    /** @return array<string, array{?string}> */
    public static function copiesThatAreNotWhole(): array
    {
        return ['no copy' => [null], 'a shorter copy' => ['the byt'], 'other bytes of the same size' => ['THE BYTES']];
    }

    /** The file is a person's only whole copy then, so it is never removed and takes its name back. */
    #[DataProvider('copiesThatAreNotWhole')]
    public function testASetAsideSourceWhoseCopyIsNotWholeTakesItsNameBack(?string $copyHolds): void
    {
        [$aside, $copy] = $this->setAsideSourceAndCopy('the bytes', $copyHolds);

        $result = $this->sweeper([$aside => self::DEAD_PID], copies: [$aside => $copy])->run();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(0, $result->getValue());
        self::assertFileDoesNotExist($aside);
        self::assertSame('the bytes', file_get_contents(dirname($aside) . '/a.mkv'));
        self::assertSame($copyHolds, is_file($copy) ? file_get_contents($copy) : null);
    }

    /** A row that names no copy says nothing about one, so the file takes its name back. */
    public function testASetAsideSourceWithNoRecordedCopyTakesItsNameBack(): void
    {
        [$aside] = $this->setAsideSourceAndCopy('the bytes', 'the bytes');

        $result = $this->sweeper([$aside => self::DEAD_PID])->run();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('the bytes', file_get_contents(dirname($aside) . '/a.mkv'));
    }

    public function testASetAsideSourceOfALiveProcessOrInAReadOnlyLibraryStays(): void
    {
        [$aside, $copy] = $this->setAsideSourceAndCopy('the bytes', 'the bytes');

        $live = $this->sweeper([$aside => (int) getmypid()], copies: [$aside => $copy])->run();
        self::assertTrue($live->isSuccess(), $live->getMessage());
        self::assertFileExists($aside);

        $readOnly = $this->sweeper([$aside => self::DEAD_PID], null, WriteVerdict::refused(WriteRefusal::LibraryReadOnly, 'Library access is read only.'), [$aside => $copy])->run();
        self::assertTrue($readOnly->isSuccess(), $readOnly->getMessage());
        self::assertFileExists($aside);
        self::assertSame([], $this->forgotten);
    }

    /**
     * @return array{string, string} The set-aside source and the path of its copy.
     */
    private function setAsideSourceAndCopy(string $bytes, ?string $copyHolds): array
    {
        $aside = $this->tempDir . '/Shows/Show/a.mkv.1a2b3c4d.move-finishing';
        $copy = $this->tempDir . '/Other disk/Show/a.mkv';
        mkdir(dirname($aside), 0777, true);
        mkdir(dirname($copy), 0777, true);
        file_put_contents($aside, $bytes);
        touch($aside, 1_700_000_000);
        if ($copyHolds !== null) {
            file_put_contents($copy, $copyHolds);
            touch($copy, 1_700_000_000);
        }

        return [$aside, $copy];
    }

    /** A library set to read only keeps the unfinished output a dead task left in it. */
    public function testARecordedOutputInAReadOnlyLibraryIsKept(): void
    {
        $orphan = $this->tempDir . '/registered.mkv';
        file_put_contents($orphan, 'half a remux');

        $result = $this->sweeper([$orphan => self::DEAD_PID], null, WriteVerdict::refused(WriteRefusal::LibraryReadOnly, 'Library access is read only.'))->run();

        self::assertTrue($result->isSuccess());
        self::assertSame(0, $result->getValue());
        self::assertFileExists($orphan);
    }

    public function testMixedScratchEntriesAndRecordedOutputsAddTheirRemovalCounts(): void
    {
        $foreign = $this->makeAgedDir('a-foreign', 30 * 86400);
        $first = $this->makeAgedDir('scan-enrich-lanes-' . self::DEAD_PID . '.6a1b2c.1', 30 * 86400);
        $second = $this->makeAgedDir('scratch-0123456789ab', 30 * 86400);
        $registered = $this->tempDir . '/registered.mkv';
        file_put_contents($registered, 'output');

        $result = $this->sweeper([$registered => self::DEAD_PID])->run();

        self::assertTrue($result->isSuccess());
        self::assertSame(5, $result->getValue());
        self::assertDirectoryExists($foreign);
        self::assertDirectoryDoesNotExist($first);
        self::assertDirectoryDoesNotExist($second);
        self::assertFileDoesNotExist($registered);
    }

    public function testExpiredLedgerEntriesAreForgottenAndTheAgeCutoffStaysInThePast(): void
    {
        $path = $this->tempDir . '/gone.mkv';
        $registry = $this->createMock(TempFileRegistry::class);
        $registry->expects($this->once())->method('abandonedBefore')->with(self::callback(
            static fn(string $cutoff): bool => $cutoff < gmdate('Y-m-d H:i:s', time() - 3600),
        ))->willReturn(Result::successWithArray([$path => self::DEAD_PID]));
        $registry->expects($this->once())->method('forget')->with($path)->willReturn(Result::success());
        $config = self::createStub(Config::class);
        $config->method('getTempDir')->willReturn($this->tempDir);
        $logger = self::createStub(LoggerInterface::class);
        $sweeper = new TempDirectorySweeper($config, new DirectoryTools($logger), new EndedOutputTemps($registry, $this->held([]), $this->writePolicy(WriteVerdict::allowed()), \Tests\Support\FileTransferFactory::crossDevice(), new ResultHandler($logger), $logger, \Tests\Support\Files\ProbeGuardFactory::probesEverything()), $logger);

        $result = $sweeper->run();

        self::assertTrue($result->isSuccess());
        self::assertSame(1, $result->getValue());
    }

    private function writePolicy(WriteVerdict $verdict): WritePolicy
    {
        $policy = self::createStub(WritePolicy::class);
        $policy->method('verdictFor')->willReturn($verdict);

        return $policy;
    }

    /** @param list<string> $paths */
    private function held(array $paths): HeldOutputTemps
    {
        $keys = [];
        foreach ($paths as $path) {
            $keys[PathNormalizer::onDiskKey($path)] = true;
        }
        $held = self::createStub(HeldOutputTemps::class);
        $held->method('heldPathKeys')->willReturn(Result::successWithArray($keys));

        return $held;
    }

    /**
     * @param array<string, int> $ledger path => pid of the rows old enough to sweep
     * @param array<string, string> $copies path => the file its row was recorded for
     */
    private function sweeper(array $ledger = [], ?HeldOutputTemps $held = null, ?WriteVerdict $verdict = null, array $copies = []): TempDirectorySweeper
    {
        $config = self::createStub(Config::class);
        $config->method('getTempDir')->willReturn($this->tempDir);

        $registry = self::createStub(TempFileRegistry::class);
        $registry->method('abandonedBefore')->willReturn(Result::successWithArray($ledger));
        $registry->method('forget')->willReturnCallback(function (string $path): Result {
            $this->forgotten[] = $path;

            return Result::success();
        });
        $registry->method('sourceOf')->willReturnCallback(static fn(string $path): Result => Result::successWithString($copies[$path] ?? ''));

        return new TempDirectorySweeper(
            $config,
            new DirectoryTools(self::createStub(LoggerInterface::class)),
            new EndedOutputTemps(
                $registry,
                $held ?? $this->held([]),
                $this->writePolicy($verdict ?? WriteVerdict::allowed()),
                \Tests\Support\FileTransferFactory::crossDevice(),
                new ResultHandler(self::createStub(LoggerInterface::class)),
                self::createStub(LoggerInterface::class),
                \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
            ),
            self::createStub(LoggerInterface::class),
        );
    }

    /** A directory with one file in it, both aged `$ageSeconds` into the past. */
    private function makeAgedDir(string $name, int $ageSeconds): string
    {
        $dir = $this->tempDir . '/' . $name;
        mkdir($dir, 0777, true);
        $file = $dir . '/scratch.tmp';
        file_put_contents($file, 'x');

        $when = time() - $ageSeconds;
        touch($file, $when);
        touch($dir, $when);

        return $dir;
    }
}
