<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\FileStamp;
use App\Core\Files\FileTransfer;
use App\Core\Files\FittedFileName;
use App\Core\Files\NetworkShareLookup;
use App\Core\Files\PermissionState;
use App\Core\Files\TransferOptions;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\PathNormalizer;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\Support\AssertsResults;
use Tests\Support\Files\FakeFilePermissions;
use Tests\Support\Files\WindowsFileHold;
use Tests\Support\FileTransferFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The install swap, and specifically the order of its two hops.
 *
 * There are two orders and the choice between them is not a preference: it is the only
 * thing standing between the library and a folder that briefly contains no complete file.
 *
 *  - When the output lands under a NEW name, it goes in first and the original is trashed
 *    after. So the folder holds two files in the middle, never none.
 *  - When the names COLLIDE, the original must vacate first, and the window with nothing
 *    there is unavoidable. That is why the failure of the second hop has to put the
 *    original back before it reports anything.
 *
 * This file was `FileUtilsInstallNewVersionTest`, testing the same swap when it was a pair
 * of bare `rename()` calls that always trashed first. It moved with the code.
 */
final class FileTransferInstallNewVersionTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;

    private string $tempDir;
    private FileTransfer $transfer;
    private FakeFilePermissions $permissions;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('installnv');
        $this->transfer = FileTransferFactory::sameDevice();
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->tempDir)) {
            return;
        }

        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->tempDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($entries as $entry) {
            if (!$entry instanceof SplFileInfo) {
                continue;
            }
            $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
        }
    }

    /** An output or trash name past 255 bytes is refused before either hop, like a read-only library. */
    public function testAnOverlongOutputOrTrashNameIsRefusedBeforeTheFirstHop(): void
    {
        $orig = $this->tempDir . '/orig.mkv';
        $temp = $this->tempDir . '/staging.tmp';
        $overlong = $this->tempDir . '/' . str_repeat('a', FittedFileName::MAX_LENGTH - 3) . '.mkv';
        file_put_contents($orig, 'original');
        file_put_contents($temp, 'output');

        $output = $this->transfer->installNewVersion($orig, $temp, $this->tempDir . '/trash.mkv', $overlong);
        $trash = $this->transfer->installNewVersion($orig, $temp, $overlong, $this->tempDir . '/new.mkv');

        $expected = sprintf(
            '%s: the name %s is ' . FittedFileName::measure(256, new NetworkShareLookup()->nameLengthUnit($this->tempDir)) . ', past the 255 a file name can hold, so nothing was written to %s.',
            TransferOptions::INSTALL_LABEL,
            basename($overlong),
            PathNormalizer::forDisplay($this->tempDir),
        );
        self::assertTrue($output->isInvalidArgumentFailure());
        self::assertTrue($trash->isInvalidArgumentFailure());
        self::assertSame([$expected, $expected], [$output->getMessage(), $trash->getMessage()]);
        self::assertSame('original', file_get_contents($orig));
        self::assertFileExists($temp, 'The staging file stays for the orphan sweeper.');
        self::assertFileDoesNotExist($this->tempDir . '/new.mkv');
        self::assertFileDoesNotExist($overlong);
    }

    /**
     * A video another program holds open cannot be moved on Windows, as when a player plays it.
     * A conversion to MKV then leaves the video as it was and no MKV beside it.
     */
    public function testAnInstallUnderANewNameLeavesAnOriginalAnotherProgramHoldsOpen(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('Only Windows refuses to move a file another program holds open.');
        }
        $orig = $this->tempDir . '/movie.avi';
        $temp = $this->tempDir . '/movie.tmp.mkv';
        $trash = $this->tempDir . '/movie.trash.avi';
        $newVersion = $this->tempDir . '/movie.mkv';
        file_put_contents($orig, 'original');
        file_put_contents($temp, 'output');
        $hold = WindowsFileHold::open($orig, WindowsFileHold::SHARE_READ);
        if ($hold === null) {
            self::markTestSkipped('FFI cannot reach kernel32 in this PHP.');
        }
        self::assertTrue($hold->isHeld());

        $result = $this->transfer->installNewVersion($orig, $temp, $trash, $newVersion);
        $hold->release();

        self::assertTrue($result->isFailure());
        self::assertSame('original', file_get_contents($orig));
        self::assertFileDoesNotExist($newVersion);
        self::assertFileDoesNotExist($trash);
    }

    /**
     * Library access, asked about all four paths before the first hop rather than leaving
     * it to the two move() calls the swap is built from. The hops are ordered so the
     * library holds a complete file at every instant, and a refusal arriving between them
     * would strand the swap half done.
     */
    public function testAnInstallIntoAReadOnlyLibraryIsRefusedBeforeTheFirstHop(): void
    {
        $orig = $this->tempDir . '/movie.mkv';
        $temp = $this->tempDir . '/movie.tmp.mkv';
        $trash = $this->tempDir . '/movie.trash.mkv';
        $newVersion = $this->tempDir . '/movie [CMv1].mkv';
        file_put_contents($orig, 'ORIGINAL');
        file_put_contents($temp, 'OUTPUT');

        $result = FileTransferFactory::readOnlyUnder($this->tempDir)
            ->installNewVersion($orig, $temp, $trash, $newVersion);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('This library is read only', $result->getMessage());
        self::assertFileExists($orig, 'the original must not have been trashed');
        self::assertFileDoesNotExist($newVersion);
        self::assertFileDoesNotExist($trash);
        self::assertFileExists($temp, 'discarding the staging file is itself a write');
    }

    //  The output lands under a new name


    public function testSuccessInstallsOutputAndTrashesOriginal(): void
    {
        $orig = $this->tempDir . '/movie.mkv';
        $temp = $this->tempDir . '/movie.tmp.mkv';
        $trash = $this->tempDir . '/movie.trash.mkv';
        $newVersion = $this->tempDir . '/movie [CMv1].mkv';
        file_put_contents($orig, 'ORIGINAL');
        file_put_contents($temp, 'PROCESSED');

        $result = $this->transfer->installNewVersion($orig, $temp, $trash, $newVersion);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        // Output landed at newVersion (the historical bug left it stranded in temp).
        self::assertFileExists($newVersion);
        self::assertSame('PROCESSED', file_get_contents($newVersion));
        // Original is in trash; the temp file is gone.
        self::assertFileExists($trash);
        self::assertSame('ORIGINAL', file_get_contents($trash));
        self::assertFileDoesNotExist($temp);
        self::assertFileDoesNotExist($orig);
    }

    /** The original keeps its mtime in a trash on another drive, so a restore puts back the file its row describes. */
    public function testACrossDeviceInstallKeepsTheOriginalsModificationTimeInTheTrash(): void
    {
        $orig = $this->tempDir . '/movie.mkv';
        $temp = $this->tempDir . '/movie.tmp.mkv';
        $trash = $this->tempDir . '/movie.trash.mkv';
        file_put_contents($orig, 'ORIGINAL');
        touch($orig, 1_700_000_000);
        file_put_contents($temp, 'PROCESSED');

        $result = FileTransferFactory::crossDevice()->installNewVersion($orig, $temp, $trash, $this->tempDir . '/movie [CMv1].mkv');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        clearstatcache();
        self::assertSame(1_700_000_000, filemtime($trash));
    }

    /** An original put back after a failed install across drives keeps its mtime through both hops. */
    public function testACollidingInstallThatFailsPutsTheOriginalBackWithItsModificationTime(): void
    {
        $orig = $this->tempDir . '/movie.mkv';
        $trash = $this->tempDir . '/movie.trash.mkv';
        // Never produced, so the install hop fails after the original went to the trash.
        $temp = $this->tempDir . '/never-produced.mkv';
        file_put_contents($orig, 'ORIGINAL');
        touch($orig, 1_700_000_000);

        $result = FileTransferFactory::crossDevice()->installNewVersion($orig, $temp, $trash, $orig);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('The original was restored.', $result->getMessage());
        clearstatcache();
        self::assertSame(['ORIGINAL', 1_700_000_000], [file_get_contents($orig), filemtime($orig)]);
    }

    /**
     *  The install hop runs FIRST here, so its failure leaves the original untouched and
     * nothing to undo. That is the whole reason for this ordering.
     */
    public function testAFailedInstallLeavesTheOriginalWhereItWas(): void
    {
        $orig = $this->tempDir . '/movie.mkv';
        $temp = $this->tempDir . '/movie.tmp.mkv';
        $trash = $this->tempDir . '/movie.trash.mkv';
        // The destination's parent does not exist, so temp → newVersion cannot land.
        $newVersion = $this->tempDir . '/missing-subdir/movie [CMv1].mkv';
        file_put_contents($orig, 'ORIGINAL');
        file_put_contents($temp, 'PROCESSED');

        $result = $this->transfer->installNewVersion($orig, $temp, $trash, $newVersion);

        self::assertTrue($result->isFailure());
        self::assertFileExists($orig);
        self::assertSame('ORIGINAL', file_get_contents($orig));
        self::assertFileDoesNotExist($trash);
        self::assertFileDoesNotExist($newVersion);
        self::assertFileDoesNotExist($temp);
    }

    /**
     * A trash hop that fails comes before the output takes the new name, so the folder never
     * holds two complete files and the output goes.
     */
    public function testAFailedTrashHopRemovesTheNewVersionRatherThanLeavingTwoLiveCopies(): void
    {
        // The original is not there, so orig → trash cannot succeed.
        $orig = $this->tempDir . '/does-not-exist.mkv';
        $temp = $this->tempDir . '/movie.tmp.mkv';
        $trash = $this->tempDir . '/movie.trash.mkv';
        $newVersion = $this->tempDir . '/movie [CMv1].mkv';
        file_put_contents($temp, 'PROCESSED');

        $result = $this->transfer->installNewVersion($orig, $temp, $trash, $newVersion);

        self::assertTrue($result->isFailure());
        self::assertFileDoesNotExist($newVersion);
        self::assertFileDoesNotExist($trash);
        self::assertFileDoesNotExist($temp);
    }

    /** A move to another disk is copied first, and the source goes once it is finished. */
    public function testACopyAheadOfAMoveIsFinishedByRemovingTheSource(): void
    {
        [$source, $copy] = [$this->tempDir . '/cd2.avi', $this->tempDir . '/cd2.avi.trashed'];
        file_put_contents($source, 'part 2');
        touch($source, 1_700_000_000);
        $transfer = FileTransferFactory::crossDevice();
        $options = \App\Core\Files\TransferOptions::labeled('test');

        $copied = $transfer->copyAhead($source, $copy, $options);
        self::assertTrue($copied->isSuccess() && $copied->getValue() === true, $copied->getMessage());
        self::assertSame([6, 1_700_000_000, true], [filesize($copy), filemtime($copy), is_file($source)]);

        $refused = $transfer->finishMove($source, $copy, new FileStamp(6, 1_700_000_001), $options);
        self::assertTrue($refused->isFailure());
        self::assertFileExists($source);

        self::assertTrue($transfer->finishMove($source, $copy, new FileStamp(6, 1_700_000_000), $options)->isSuccess());
        clearstatcache();
        self::assertFileDoesNotExist($source);
        self::assertGreaterThan(1_700_000_000, filemtime($copy), 'a trash shared with Sonarr or Radarr ages it from now');
    }

    public function testAMoveOnOneDiskIsNotCopiedAhead(): void
    {
        file_put_contents($this->tempDir . '/cd2.avi', 'part 2');

        $copied = $this->transfer->copyAhead($this->tempDir . '/cd2.avi', $this->tempDir . '/copy', \App\Core\Files\TransferOptions::labeled('test'));

        self::assertSame([true, false], [$copied->isSuccess(), $copied->getValue()]);
        self::assertFileDoesNotExist($this->tempDir . '/copy');
    }

    /** The source is removed later, so a read-only library refuses the copy as well. */
    public function testAReadOnlySourceIsNotCopiedAhead(): void
    {
        mkdir($this->tempDir . '/library');
        mkdir($this->tempDir . '/trash');
        file_put_contents($this->tempDir . '/library/cd2.avi', 'part 2');
        $transfer = FileTransferFactory::readOnlyUnder($this->tempDir . '/library');

        $copied = $transfer->copyAhead($this->tempDir . '/library/cd2.avi', $this->tempDir . '/trash/cd2.avi', \App\Core\Files\TransferOptions::labeled('test'));
        $finished = $transfer->finishMove($this->tempDir . '/library/cd2.avi', $this->tempDir . '/trash/cd2.avi', new FileStamp(6, 1), \App\Core\Files\TransferOptions::labeled('test'));

        self::assertTrue($copied->isFailure() && $finished->isFailure());
        self::assertFileExists($this->tempDir . '/library/cd2.avi');
    }

    /** An output the caller can install again is left at its temp path, whichever hop failed. */
    #[DataProvider('failingInstalls')]
    public function testAFailedInstallKeepsAnOutputTheCallerAsksFor(string $missing, string $newName): void
    {
        $orig = $this->tempDir . '/movie.mkv';
        $temp = $this->tempDir . '/movie.tmp.mkv';
        if ($missing !== 'original') {
            file_put_contents($orig, 'ORIGINAL');
        }
        file_put_contents($temp, 'PROCESSED');
        $trash = $this->tempDir . ($missing === 'trash' ? '/missing-subdir' : '') . '/movie.trash.mkv';

        $result = $this->transfer->installNewVersion($orig, $temp, $trash, $this->tempDir . $newName, keepOutput: true);

        self::assertTrue($result->isFailure());
        self::assertSame('PROCESSED', file_get_contents($temp));
        if ($missing !== 'original') {
            self::assertSame('ORIGINAL', file_get_contents($orig));
        }
        self::assertSame($missing === 'original' ? ['movie.tmp.mkv'] : ['movie.mkv', 'movie.tmp.mkv'], array_values(array_diff((array) scandir($this->tempDir), ['.', '..'])));
    }

    /** @return iterable<string, array{string, string}> */
    public static function failingInstalls(): iterable
    {
        yield 'the output cannot land under its new name' => ['folder', '/missing-subdir/movie [CMv1].mkv'];
        yield 'the original cannot leave after the output landed' => ['original', '/movie [CMv1].mkv'];
        yield 'the original cannot leave first' => ['trash', '/movie.mkv'];
    }

    /**
     * Under a new name the original goes to the trash before the output takes the new name, as
     * under the same name. A run stopped between the two leaves neither name, which Record Trash
     * Moves puts back, and never both, which no later run could install over.
     */
    public function testAnInstallUnderANewNameMovesTheOriginalAsideBeforeTheOutputTakesItsName(): void
    {
        $orig = $this->tempDir . '/movie.mkv';
        $temp = $this->tempDir . '/.tmp/movie.a1b2c3d4.mp4';
        $trash = $this->tempDir . '/trash/movie.mkv.trashed';
        $newVersion = $this->tempDir . '/movie.mp4';
        mkdir(dirname($temp));
        mkdir(dirname($trash));
        file_put_contents($orig, 'ORIGINAL');
        file_put_contents($temp, 'PROCESSED');
        $moves = [];

        $result = FileTransferFactory::recordingMoves(static function (string $from, string $to) use (&$moves): void {
            $moves[] = [$from, $to];
        })->installNewVersion($orig, $temp, $trash, $newVersion);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([[$orig, $trash], [$temp, $newVersion]], $moves);
        self::assertSame('PROCESSED', file_get_contents($newVersion));
        self::assertSame('ORIGINAL', file_get_contents($trash));
    }

    //  The output keeps the original's name

    public function testWhenTheNamesCollideTheOriginalVacatesFirst(): void
    {
        $orig = $this->tempDir . '/movie.mkv';
        $temp = $this->tempDir . '/movie.tmp.mkv';
        $trash = $this->tempDir . '/movie.trash.mkv';
        file_put_contents($orig, 'ORIGINAL');
        file_put_contents($temp, 'PROCESSED');

        $result = $this->transfer->installNewVersion($orig, $temp, $trash, $orig);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('PROCESSED', file_get_contents($orig));
        self::assertSame('ORIGINAL', file_get_contents($trash));
        self::assertFileDoesNotExist($temp);
    }

    /**
     *  THE ROLLBACK. With colliding names the original is already in the trash when the
     * install is attempted, so an install that fails would otherwise leave the library
     * path empty and the user's file under a name nothing looks for.
     */
    public function testACollidingInstallThatFailsPutsTheOriginalBack(): void
    {
        $orig = $this->tempDir . '/movie.mkv';
        $trash = $this->tempDir . '/movie.trash.mkv';
        // No temp output at all, so temp → orig cannot land after the original vacates.
        $temp = $this->tempDir . '/never-produced.mkv';
        file_put_contents($orig, 'ORIGINAL');

        $result = $this->transfer->installNewVersion($orig, $temp, $trash, $orig);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('The original was restored.', $result->getMessage());
        self::assertFileExists($orig);
        self::assertSame('ORIGINAL', file_get_contents($orig));
        self::assertFileDoesNotExist($trash);
    }

    /**
     *  AND THE ROLLBACK THAT ALSO FAILS. A lab finding.
     *
     * When the install fails after the original has vacated AND the restore cannot put it
     * back, the file exists in exactly one place: the trash. The message used to append
     * "The original was restored." on this branch too. Unconditionally, one line after
     * logging that the restore had failed. So the only sentence the user reads pointed
     * them away from the only place their file was.
     *
     * Measured on a Debian guest with the library on a hard NFS mount whose export was
     * withdrawn mid-copy: the retry rung fired three times, the install failed with
     * ESTALE, the restore failed the same way, and the 2.13 GB original was whole in the
     * trash while the app said it had been restored.
     */
    public function testWhenTheRestoreAlsoFailsTheMessageSaysWhereTheOriginalIs(): void
    {
        $orig = $this->tempDir . '/movie.mkv';
        $trash = $this->tempDir . '/movie.trash.mkv';
        $temp = $this->tempDir . '/never-produced.mkv';
        file_put_contents($orig, 'ORIGINAL');

        // One hop refused, and it is the restore: the install fails on its own because the
        // temp output was never produced.
        $transfer = FileTransferFactory::refusingToMoveFrom($trash);

        $result = $transfer->installNewVersion($orig, $temp, $trash, $orig);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('could NOT be restored', $result->getMessage());
        self::assertStringContainsString(
            PathNormalizer::forDisplay($trash),
            $result->getMessage(),
            'the message must name the trash path, because that is the recovery',
        );
        self::assertStringNotContainsString('The original was restored.', $result->getMessage());

        // And the ground truth the message now matches.
        self::assertFileExists($trash);
        self::assertSame('ORIGINAL', file_get_contents($trash));
        self::assertFileDoesNotExist($orig);
    }

    /**
     * An output on another disk is copied beside the original before the original moves, so a
     * copy that fails leaves the original where it was, and the sentence says so and nothing
     * about a restore.
     */
    public function testACollidingInstallWhoseCopyFailsLeavesTheOriginalUntouched(): void
    {
        $orig = $this->tempDir . '/movie.mkv';
        $trash = $this->tempDir . '/movie.trash.mkv';
        $temp = $this->tempDir . '/movie.output.mkv';
        file_put_contents($orig, 'ORIGINAL');
        file_put_contents($temp, 'PROCESSED');

        $transfer = FileTransferFactory::crossDeviceRefusingCopyFrom([$temp]);

        $result = $transfer->installNewVersion($orig, $temp, $trash, $orig);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('The original is untouched.', $result->getMessage());
        self::assertStringNotContainsString('restored', $result->getMessage());
        self::assertStringContainsString('failed to copy', $result->getMessage());
        self::assertSame(['ORIGINAL', false], [file_get_contents($orig), file_exists($trash)]);
    }

    /**
     * And the same when the restore fails too: one sentence, naming the trash.
     *
     * This is the lab's sentence, whole. The install hop exhausts the retry
     * ladder and the restore cannot put the original back, so the file is in the trash and
     * nowhere else, and the message says that and nothing that contradicts it.
     */
    public function testTheComposedFailureSentenceDoesNotContradictItself(): void
    {
        $orig = $this->tempDir . '/movie.mkv';
        $trash = $this->tempDir . '/movie.trash.mkv';
        $temp = $this->tempDir . '/movie.output.mkv';
        file_put_contents($orig, 'ORIGINAL');
        file_put_contents($temp, 'PROCESSED');

        // The output's copy beside the original and the trash hop land; the install hop from
        // that copy and the restore both exhaust the ladder.
        $transfer = FileTransferFactory::crossDeviceRefusingCopyFrom([$this->tempDir . DIRECTORY_SEPARATOR . '.tmp' . DIRECTORY_SEPARATOR . '*', $trash]);

        $result = $transfer->installNewVersion($orig, $temp, $trash, $orig);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('could NOT be restored', $result->getMessage());
        self::assertStringContainsString(PathNormalizer::forDisplay($trash), $result->getMessage());
        self::assertStringNotContainsString('The original is untouched.', $result->getMessage());
        self::assertStringNotContainsString('The original was restored.', $result->getMessage());
        self::assertStringContainsString(
            'failed to copy',
            $result->getMessage(),
            'the install hop must have gone through the retry ladder, not refused earlier',
        );

        // Ground truth: the trash is the one place the file is.
        self::assertSame('ORIGINAL', file_get_contents($trash));
        self::assertFileDoesNotExist($orig);
    }

    /**
     * Under a new name an output that cannot be copied beside the original fails before the
     * original moves, so the sentence stays true.
     */
    public function testAnInstallUnderANewNameStillSaysTheOriginalIsUntouched(): void
    {
        $orig = $this->tempDir . '/movie.mkv';
        $trash = $this->tempDir . '/movie.trash.mkv';
        $temp = $this->tempDir . '/movie.output.mkv';
        $newVersion = $this->tempDir . '/movie.remuxed.mkv';
        file_put_contents($orig, 'ORIGINAL');
        file_put_contents($temp, 'PROCESSED');

        $transfer = FileTransferFactory::crossDeviceRefusingCopyFrom([$temp]);

        $result = $transfer->installNewVersion($orig, $temp, $trash, $newVersion);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('The original is untouched.', $result->getMessage());
        self::assertStringContainsString('failed to copy', $result->getMessage());
        self::assertSame('ORIGINAL', file_get_contents($orig));
        self::assertFileDoesNotExist($trash);
    }

    /**
     *  A behavior change, and the safer one.
     *
     * The install hop runs with `overwrite` off, and `VersionTagEditor::getNewVersionPath()`
     * does no uniqueness check. So a leftover `[CMv2]` file from an earlier run that failed
     * between its two hops now stops the install instead of being silently overwritten. The
     * old code overwrote it: two runs' outputs, one of them the survivor, and nothing said
     * which. Refusing is right, but only if the reason travels. So this pins the message
     * that reaches the item, path and all.
     */
    public function testALeftoverAtTheNewVersionPathStopsTheInstallAndNamesIt(): void
    {
        $orig = $this->tempDir . '/movie.mkv';
        $newVersion = $this->tempDir . '/movie [CMv2].mkv';
        $temp = $this->tempDir . '/movie.a1b2c3d4.mkv';
        $trash = $this->tempDir . '/movie.trash.mkv';
        file_put_contents($orig, 'ORIGINAL');
        file_put_contents($temp, 'NEW');
        file_put_contents($newVersion, 'LEFTOVER FROM A FAILED RUN');

        $result = $this->transfer->installNewVersion($orig, $temp, $trash, $newVersion);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('destination already exists', $result->getMessage());
        self::assertStringContainsString(
            PathNormalizer::forDisplay($newVersion),
            $result->getMessage(),
            'the item\'s error text has to name the file in the way, or the fix is a guess',
        );

        // Nothing moved: the library still holds the original, and the leftover is
        // untouched rather than replaced by an output nobody compared it with.
        self::assertSame('ORIGINAL', file_get_contents($orig));
        self::assertSame('LEFTOVER FROM A FAILED RUN', file_get_contents($newVersion));
        self::assertFileDoesNotExist($trash);
        self::assertFileDoesNotExist($temp);
    }

    /**
     * A rollback that WORKED is not an error. The log line it would otherwise write says
     * the original is stranded in the trash under a name nothing will look for. The worst
     * thing this method can report. So it must not be written when the file is back.
     */
    public function testASuccessfulRollbackLogsNoError(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('error');

        $transfer = FileTransferFactory::sameDeviceLoggingTo($logger);

        $orig = $this->tempDir . '/movie.mkv';
        file_put_contents($orig, 'ORIGINAL');

        $result = $transfer->installNewVersion(
            $orig,
            $this->tempDir . '/never-produced.mkv',
            $this->tempDir . '/movie.trash.mkv',
            $orig,
        );

        self::assertTrue($result->isFailure());
        self::assertFileExists($orig);
    }

    /** @return iterable<string, array{bool}> */
    public static function installNames(): iterable
    {
        yield 'the output keeps the original name' => [false];
        yield 'the output takes a new name' => [true];
    }

    #[DataProvider('installNames')]
    public function testSlowInstallAndTrashHopsReportTheirOwnLabels(bool $newName): void
    {
        $original = $this->writeProgressSource(80 * 1024 * 1024);
        $temp = $this->tempDir . '/output.mkv';
        file_put_contents($temp, str_repeat('b', 80 * 1024 * 1024));
        $trash = $this->tempDir . '/original.mkv';
        $installed = $newName ? $this->tempDir . '/new.mkv' : $original;
        $reports = [];

        $result = $this->slowTransfer()->installNewVersion(
            $original,
            $temp,
            $trash,
            $installed,
            static function (string $label, int $done, int $total) use (&$reports): void {
                $reports[] = [$label, $done, $total];
            },
        );

        self::assertTrue($result->isSuccess(), $result->getMessage());
        // Under the same name the output is copied beside the original before it goes, and the
        // swap that follows is a rename.
        $labels = ['install', 'trash'];
        $expected = [];
        foreach ($labels as $label) {
            foreach ([40, 56, 72] as $mib) {
                $expected[] = [$label, $mib * 1024 * 1024, 80 * 1024 * 1024];
            }
        }
        self::assertSame($expected, $reports);
        self::assertSame(hash('sha256', str_repeat('b', 80 * 1024 * 1024)), hash_file('sha256', $installed));
        self::assertSame(hash('sha256', str_repeat('a', 80 * 1024 * 1024)), hash_file('sha256', $trash));
        self::assertFileDoesNotExist($temp);
    }

    public function testASlowInstallWithoutACallbackStillInstallsAndTrashes(): void
    {
        $original = $this->writeProgressSource(8 * 1024 * 1024);
        $temp = $this->tempDir . '/output.mkv';
        file_put_contents($temp, 'processed');
        $trash = $this->tempDir . '/original.mkv';

        $result = $this->slowTransfer(6.0)
            ->installNewVersion($original, $temp, $trash, $original);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('processed', file_get_contents($original));
        self::assertSame(8 * 1024 * 1024, filesize($trash));
        self::assertFileDoesNotExist($temp);
    }

    /**
     * A track edit replaces the file under its own name. The new file keeps the mode and group
     * of the one it replaced, which the trash hop moved away before the output landed.
     */
    public function testAReplacedFileKeepsTheModeAndGroupOfTheFileItReplaces(): void
    {
        $library = $this->permissionedFolder('replaced', 0775);
        $original = $this->writeFile($library, 'Episode.mkv');
        $this->permissions->set($original, 0644, 1001, 1500);
        mkdir($library . '/.tmp');
        mkdir($library . '/.trash');
        $output = $this->writeFile($library . '/.tmp', 'Episode.a1b2c3d4.mkv');

        self::assertSucceeded(FileTransferFactory::withPermissions($this->permissions)->installNewVersion($original, $output, $library . '/.trash/Episode.mkv.trashed', $original));

        // 0644 rather than the folder's 0664, so the replaced file decided it.
        self::assertEquals(new PermissionState(0644, 900, 1500), $this->permissions->stateOf($original));
    }

    /** A new version under a new name replaces the original all the same. */
    public function testANewVersionUnderANewNameKeepsTheOriginalsPermissions(): void
    {
        $library = $this->permissionedFolder('renamed-version', 02775);
        $original = $this->writeFile($library, 'Episode.mkv');
        $this->permissions->set($original, 0660, 1001, 1500);
        mkdir($library . '/.tmp');
        mkdir($library . '/.trash');
        $output = $this->writeFile($library . '/.tmp', 'Episode.a1b2c3d4.mkv');

        self::assertSucceeded(FileTransferFactory::withPermissions($this->permissions)->installNewVersion($original, $output, $library . '/.trash/Episode.mkv.trashed', $library . '/Episode.v2.mkv'));

        self::assertEquals(new PermissionState(0660, 900, 1500), $this->permissions->stateOf($library . '/Episode.v2.mkv'));
    }

    /** A real folder owned by account 1001 in group 1500, with the given mode. */
    private function permissionedFolder(string $name, int $mode): string
    {
        $this->permissions = new FakeFilePermissions(heldGroups: [1500]);
        $path = $this->tempDir . '/' . $name;
        mkdir($path);
        $this->permissions->set($path, $mode, 1001, 1500);

        return $path;
    }

    private function writeFile(string $directory, string $name): string
    {
        $path = $directory . '/' . $name;
        file_put_contents($path, 'media bytes for ' . $name);

        return $path;
    }

    /** Forces the streamed copy rung and advances the clock once per written chunk. */
    private function slowTransfer(float $step = 1.0): FileTransfer
    {
        $clock = new class implements \App\Core\Utils\MonotonicClock {
            public float $time = 1000.0;

            public function now(): float
            {
                return $this->time;
            }
        };
        // Every folder is its own disk except a folder and its own `.tmp/`, as production answers.
        $device = self::createStub(\App\Core\Files\DeviceIdentity::class);
        $device->method('sameDevice')->willReturnCallback(
            static fn(string $source, string $directory): bool => dirname($source) === \App\Core\Files\TempDirectoryNames::outputTempDirectoryFor($directory)
                || \App\Core\Files\TempDirectoryNames::outputTempDirectoryFor(dirname($source)) === $directory,
        );

        return new FileTransfer(
            $device,
            $clock,
            self::createStub(LoggerInterface::class),
            self::createStub(\App\Config\Config::class),
            new \Tests\Support\FakeTempFileRegistry(),
            \Tests\Support\Files\FixedWritePolicy::readAndWrite(),
            \Tests\Support\FileTransferFactory::inheritedPermissions(),
            new \App\Core\Utils\DirectoryMaker(),
            static function ($handle, string $chunk) use ($clock, $step): int|false {
                $clock->time += $step;
                return fwrite($handle, $chunk);
            },
            static function (int $seconds): void {},
        );
    }

    private function writeProgressSource(int $bytes): string
    {
        $path = $this->tempDir . '/movie.mkv';
        file_put_contents($path, str_repeat('a', $bytes));

        return $path;
    }

    public function testASlowRestoreReportsProgressAfterTheInstallFails(): void
    {
        $original = $this->writeProgressSource(80 * 1024 * 1024);
        $trash = $this->tempDir . '/original.mkv';
        $reports = [];

        $result = $this->slowTransfer()->installNewVersion(
            $original,
            $this->tempDir . '/missing-output.mkv',
            $trash,
            $original,
            static function (string $label, int $done, int $total) use (&$reports): void {
                $reports[] = [$label, $done, $total];
            },
        );

        self::assertTrue($result->isFailure());
        self::assertSame(['trash', 'trash', 'trash', 'restore', 'restore', 'restore'], array_column($reports, 0));
        self::assertSame([40, 56, 72, 40, 56, 72], array_map(static fn(array $report): int => $report[1] / (1024 * 1024), $reports));
        self::assertSame(array_fill(0, 6, 80 * 1024 * 1024), array_column($reports, 2));
        self::assertSame(hash('sha256', str_repeat('a', 80 * 1024 * 1024)), hash_file('sha256', $original));
        self::assertFileDoesNotExist($trash);
    }
}
