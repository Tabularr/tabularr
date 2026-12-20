<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Files\DeviceIdentity;
use App\Core\Files\FileTransfer;
use App\Core\Files\TempDirectoryNames;
use App\Core\Files\TransferMethod;
use App\Core\Files\TransferOptions;
use App\Core\Files\TransferReport;
use App\Core\Files\TransferVerification;
use App\Core\Files\WritePolicy;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\PathNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\WithoutErrorHandler;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeTempFileRegistry;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\FileTransferFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The engine's ladder, its verification and its retries.
 *
 * Almost every test here forces the cross-device rung by standing in for
 * {@see DeviceIdentity}. The development host has one device, so the only half of the
 * engine that can destroy a file (copy, verify, then unlink the user's original) is
 * otherwise unreachable, and the mutation that moves that `unlink()` above the
 * verification would pass a suite that only ever renamed.
 *
 * The faults are injected through the optional chunk-writer closure, which is how a
 * short write, a mid-copy failure and a flipped byte become reproducible without a
 * filesystem that misbehaves on request.
 */
final class FileTransferTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use \Tests\Support\Temp\CreatesDirectoryLinks;

    private string $sourceDir;
    private string $destinationDir;

    protected function setUp(): void
    {
        $root = $this->createTemporaryDirectory('transfer') . '/transfer';
        $this->sourceDir = $root . '/source';
        $this->destinationDir = $root . '/destination';
        mkdir($this->sourceDir, 0777, true);
        mkdir($this->destinationDir, 0777, true);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('directoryLinkKinds')]
    public function testRemovingCreatedFoldersKeepsALinkEvenWhenItsTargetIsEmpty(string $kind): void
    {
        $link = $this->destinationDir . '/linked';
        $this->createDirectoryLink($kind, $this->sourceDir, $link);

        self::assertSame([], $this->transfer(sameDevice: true)->removeCreatedFolders([$link]));
        self::assertNotFalse(readlink($link));
        self::assertDirectoryExists($this->sourceDir);
    }

    //  The ladder

    public function testASameDeviceMoveIsARenameAndMovesNoBytes(): void
    {
        $source = $this->writeSource('movie.mkv', 4096);
        $destination = $this->destinationDir . '/movie.mkv';

        $result = $this->transfer(sameDevice: true)->move($source, $destination, TransferOptions::labeled('install'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $report = $this->reportOf($result);
        self::assertSame(TransferMethod::Rename, $report->method);
        self::assertSame(0, $report->bytes);
        self::assertSame(TransferVerification::None, $report->verification);
        self::assertFileDoesNotExist($source);
        self::assertFileExists($destination);
    }

    public function testACrossDeviceMoveCopiesVerifiesAndRemovesTheSource(): void
    {
        $source = $this->writeSource('movie.mkv', 3_000_000);
        $expected = (string) file_get_contents($source);
        $destination = $this->destinationDir . '/movie.mkv';

        $result = $this->transfer(sameDevice: false)->move($source, $destination, TransferOptions::labeled('install'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $report = $this->reportOf($result);
        self::assertSame(TransferMethod::StreamCopy, $report->method);
        self::assertSame(3_000_000, $report->bytes);
        self::assertSame(TransferVerification::SizeAndWindows, $report->verification);
        self::assertSame(1, $report->attempts);
        self::assertFileDoesNotExist($source);
        self::assertSame($expected, file_get_contents($destination));
        $this->assertNoStagingLeftBehind();
    }

    /** The staging name adds eight hex to the destination's, which a name near the limit cannot take. */
    public function testACrossDeviceMoveToANameNearTheLimitStagesUnderAFittedName(): void
    {
        $source = $this->writeSource('movie.mkv', 1000);
        $destination = $this->destinationDir . '/' . str_repeat('n', 250) . '.mkv';

        $result = $this->transfer(sameDevice: false)->move($source, $destination, TransferOptions::labeled('install'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFileExists($destination);
        $this->assertNoStagingLeftBehind();
    }

    public function testACopyLeavesTheSourceInPlace(): void
    {
        $source = $this->writeSource('movie.mkv', 2048);
        $destination = $this->destinationDir . '/movie.mkv';

        $result = $this->transfer(sameDevice: true)->copy($source, $destination, TransferOptions::labeled('backup'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        // A copy is never a rename, whatever the device says.
        self::assertSame(TransferMethod::StreamCopy, $this->reportOf($result)->method);
        self::assertFileExists($source);
        self::assertSame(file_get_contents($source), file_get_contents($destination));
        $this->assertNoStagingLeftBehind();
    }

    public function testRenameRefusesToCrossADeviceRatherThanBecomingACopy(): void
    {
        $source = $this->writeSource('movie.mkv', 512);
        $destination = $this->destinationDir . '/movie [CMv1].mkv';

        $result = $this->transfer(sameDevice: false)->rename($source, $destination);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('different filesystems', $result->getMessage());
        self::assertFileExists($source);
        self::assertFileDoesNotExist($destination);
    }

    //  The mtime a relocated file has to keep

    /**
     *  A cross-device move that let the mtime become "now" makes the next scan re-enrich
     * every file it moved.
     *
     * {@see \App\Library\Scanner\FileChangeClassifier} calls a file unchanged only
     * when its size AND its mtime still match the row, so a `MoveFiles` run over a few
     * thousand episodes would otherwise hand the whole set back to mediainfo. A rename
     * keeps the mtime for free; this is what makes the copy rung behave the same, and it
     * is why `MoveFiles`, `CopyFiles`, `ImportFiles` and the restore pass
     * `preserveMtime`. An install does not, because a new version really is a new file.
     */
    public function testAPreservedMtimeSurvivesTheCrossDeviceCopy(): void
    {
        $source = $this->writeSource('movie.mkv', 4096);
        $mtime = time() - 86_400 * 30;
        touch($source, $mtime);
        $destination = $this->destinationDir . '/movie.mkv';

        $result = $this->transfer(sameDevice: false)->move(
            $source,
            $destination,
            new TransferOptions(preserveMtime: true, label: 'move-task'),
        );

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(TransferMethod::StreamCopy, $this->reportOf($result)->method);
        clearstatcache();
        self::assertSame($mtime, filemtime($destination));
    }

    /** And it stays off unless asked for: an install must look new to the scanner. */
    public function testWithoutPreserveMtimeTheCopyGetsAFreshTimestamp(): void
    {
        $source = $this->writeSource('movie.mkv', 4096);
        $mtime = time() - 86_400 * 30;
        touch($source, $mtime);
        $destination = $this->destinationDir . '/movie.mkv';

        $result = $this->transfer(sameDevice: false)
            ->move($source, $destination, TransferOptions::labeled('install'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        clearstatcache();
        self::assertNotSame($mtime, filemtime($destination));
    }

    //  The case-only rename

    /**
     *  The commonest rename in the app, and it was refused outright.
     *
     * Measured on a Windows 10 host: with `Abc.txt` on disk, `file_exists('abc.txt')` is true,
     * `stat()` of both spellings returns one `dev` and one `ino`, and after the rename
     * `is_file('Abc.txt')` is STILL true. Windows, macOS and any CIFS or Samba mount from
     * Linux behave this way. So the exists guard refused the call as "destination already
     * exists" and, had it not, the post-check would have called a completed rename a
     * filesystem that "disagrees". While a case fix is exactly what the four rename tasks,
     * the version-tag bump and `renameAssociatedFiles()` exist to do.
     *
     * Skipped on a case-sensitive filesystem, where there is nothing to prove: the guard
     * is not tripped there because the destination genuinely does not exist.
     */
    public function testACaseOnlyRenameSucceedsOnACaseInsensitiveFilesystem(): void
    {
        $this->requireACaseInsensitiveFilesystem();

        $source = $this->writeSource('Movie.Title.2020.MKV', 512);
        $destination = $this->sourceDir . '/Movie.Title.2020.mkv';

        $result = $this->transfer(sameDevice: true)->rename($source, $destination);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(TransferMethod::Rename, $this->reportOf($result)->method);
        self::assertSame(
            ['Movie.Title.2020.mkv'],
            array_values(array_diff((array) scandir($this->sourceDir), ['.', '..'])),
            'the directory listing must show the NEW casing — the whole point of the rename',
        );
    }

    /** The same through `move()`, which is the path `renameAssociatedFiles()` sidecars take. */
    public function testACaseOnlyMoveSucceedsOnACaseInsensitiveFilesystem(): void
    {
        $this->requireACaseInsensitiveFilesystem();

        $source = $this->writeSource('Movie.Title.2020.EN.SRT', 128);
        $destination = $this->sourceDir . '/Movie.Title.2020.en.srt';

        $result = $this->transfer(sameDevice: true)->move($source, $destination, TransferOptions::labeled('rename'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(
            ['Movie.Title.2020.en.srt'],
            array_values(array_diff((array) scandir($this->sourceDir), ['.', '..'])),
        );
    }

    /**
     *  The other half of the exemption, and the one that keeps it safe.
     *
     * On a case-SENSITIVE filesystem `Abc.mkv` and `abc.mkv` are two files, and skipping
     * the exists guard on the strength of the spelling alone would silently destroy one of
     * them. The exemption therefore also requires the destination to be provably the SAME
     * file on disk. `dev` + `ino`, falling back to `realpath()`.
     *
     * Runs only on a case-sensitive filesystem, and that is not a gap: the hazard cannot
     * exist anywhere else, because a case-insensitive filesystem cannot hold two files in
     * one directory whose names differ only in case.
     */
    public function testACaseOnlyNameThatIsADIFFERENTFileIsStillRefused(): void
    {
        $this->requireACaseSensitiveFilesystem();

        $source = $this->writeSource('Movie.mkv', 512);
        $destination = $this->sourceDir . '/movie.mkv';
        file_put_contents($destination, 'someone else');

        $result = $this->transfer(sameDevice: true)->rename($source, $destination);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('destination already exists', $result->getMessage());
        self::assertSame('someone else', file_get_contents($destination));
        self::assertFileExists($source);
    }

    /** The rename tasks ask this before a taken name is a conflict, so both answers match the guard's. */
    public function testOnlyACaseOnlySpellingOfTheSourceIsTheSameFileUnderAnotherCase(): void
    {
        $source = $this->writeSource('Movie.mkv', 16);
        $other = $this->writeSource('Other.mkv', 16);
        $transfer = $this->transfer(sameDevice: true);
        $insensitive = $this->filesystemIsCaseInsensitive();

        self::assertSame(
            [$insensitive, false, false],
            [
                $transfer->sameFileUnderAnotherCase($source, $this->sourceDir . '/MOVIE.mkv'),
                $transfer->sameFileUnderAnotherCase($source, $source),
                $transfer->sameFileUnderAnotherCase($source, $other),
            ],
        );
    }

    public function testAnUndeterminedDeviceTakesTheVerifiedCopyPath(): void
    {
        $source = $this->writeSource('movie.mkv', 4096);
        $destination = $this->destinationDir . '/movie.mkv';

        $result = $this->transfer(sameDevice: null)->move($source, $destination, TransferOptions::labeled('install'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $report = $this->reportOf($result);
        self::assertSame(TransferMethod::StreamCopy, $report->method);
        self::assertNull($report->sameDevice);
    }

    /** The name an NFS client keeps showing after a killed rename cannot be made here, and was checked on one. */
    public function testANameIsThereWhileTheFolderListsIt(): void
    {
        $source = $this->writeSource('movie.mkv', 32);
        $transfer = $this->transfer(sameDevice: true);

        self::assertTrue($transfer->isThere($source));
        self::assertTrue($transfer->isThere(dirname($source)), 'A folder has a name too.');
        self::assertFalse($transfer->isThere(dirname($source) . '/other.mkv'));

        rename($source, $this->destinationDir . '/movie.mkv');
        self::assertFalse($transfer->isThere($source));
        self::assertTrue($transfer->isThere($this->destinationDir . '/movie.mkv'));
        self::assertSame(['movie.mkv'], array_values(array_diff((array) scandir($this->destinationDir), ['.', '..'])), 'Looking leaves every name as it is.');
    }

    /** An undo renames the other way, so the two names are given in either order. */
    public function testOnlyTheFormerNameOfOneFileIsForgotten(): void
    {
        $transfer = FileTransferFactory::showingFormerNames();
        $file = $this->writeSource('movie.mkv', 32);
        $former = dirname($file) . '/former.mkv';
        foreach ([[$former, $file], [$file, $former]] as [$one, $other]) {
            $transfer->show($former, $file);

            $transfer->forgetFormerName($one, $other);

            self::assertFileDoesNotExist($former);
            self::assertFileExists($file);
        }

        link($file, $former);
        $transfer->forgetFormerName($former, $file);
        self::assertFileExists($former, 'A hard link is in its folder, so it stays.');
    }

    /** An ordinary run asks no folder for its names, because two files are told apart without it. */
    public function testTwoFilesAreToldApartWithoutAListing(): void
    {
        $transfer = FileTransferFactory::showingFormerNames();
        $first = $this->writeSource('first.mkv', 32);
        $second = $this->writeSource('second.mkv', 32);

        $transfer->forgetFormerName($first, $second);
        $transfer->forgetFormerName($first, dirname($first) . '/none.mkv');

        self::assertSame([], $transfer->asked);
    }

    public function testAnExistingDestinationIsRefusedUnlessOverwriteWasAskedFor(): void
    {
        $source = $this->writeSource('movie.mkv', 32);
        $destination = $this->destinationDir . '/movie.mkv';
        file_put_contents($destination, 'THE ONE ALREADY THERE');

        $refused = $this->transfer(sameDevice: false)
            ->move($source, $destination, TransferOptions::labeled('install'));

        self::assertTrue($refused->isFailure());
        self::assertSame('THE ONE ALREADY THERE', file_get_contents($destination));
        self::assertFileExists($source);

        $allowed = $this->transfer(sameDevice: false)
            ->move($source, $destination, TransferOptions::labeled('install')->overwriting());

        self::assertTrue($allowed->isSuccess(), $allowed->getMessage());
        self::assertNotSame('THE ONE ALREADY THERE', file_get_contents($destination));
    }

    //  Faults in the copy

    public function testACopyThatDiesPartWayThroughRetriesAndThenFailsWithTheSourceIntact(): void
    {
        $source = $this->writeSource('movie.mkv', 3_000_000);
        $destination = $this->destinationDir . '/movie.mkv';
        $attempts = 0;

        $result = $this->transfer(
            sameDevice: false,
            chunkWriter: function ($handle, string $chunk) use (&$attempts): false {
                $attempts++;
                return false;
            },
        )->move($source, $destination, TransferOptions::labeled('move-task'));

        self::assertTrue($result->isFailure());
        self::assertSame(SettingsRegistry::TRANSFER_RETRY_ATTEMPTS, $attempts);
        self::assertStringContainsString('The original is untouched.', $result->getMessage());
        $this->assertExactlyOneCompleteFile($source, $destination, 3_000_000);
    }

    /**
     * The same failure on the install hop says nothing about "the original".
     *
     * The install hop's source is the processed output, so the sentence would be a claim
     * about a temp file, and the reader takes it for one about their own file.
     * {@see FileTransfer::installNewVersion()} owns that sentence because it is the only
     * caller that knows where the original went.
     */
    public function testTheInstallHopDoesNotClaimTheOriginalIsUntouched(): void
    {
        $source = $this->writeSource('movie.mkv', 3_000_000);
        $destination = $this->destinationDir . '/movie.mkv';

        $result = $this->transfer(
            sameDevice: false,
            chunkWriter: static fn($handle, string $chunk): false => false,
        )->move($source, $destination, TransferOptions::labeled(TransferOptions::INSTALL_LABEL));

        self::assertTrue($result->isFailure());
        self::assertStringNotContainsString('The original is untouched.', $result->getMessage());
        self::assertStringContainsString('failed to copy', $result->getMessage());
    }

    public function testAShortWriteIsCaughtInTheLoopRatherThanAtTheEnd(): void
    {
        $source = $this->writeSource('movie.mkv', 4096);
        $destination = $this->destinationDir . '/movie.mkv';

        $result = $this->transfer(
            sameDevice: false,
            chunkWriter: static function ($handle, string $chunk): int {
                fwrite($handle, substr($chunk, 0, -1));
                return strlen($chunk) - 1;
            },
        )->move($source, $destination, TransferOptions::labeled('install'));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('short write', $result->getMessage());
        $this->assertExactlyOneCompleteFile($source, $destination, 4096);
    }

    public function testADestinationOneByteShortIsCaughtByTheSizeCheck(): void
    {
        $source = $this->writeSource('movie.mkv', 4096);
        $destination = $this->destinationDir . '/movie.mkv';

        // Reports the full length so the loop is satisfied, but one byte never lands.
        // exactly what a filesystem that lies about a successful write looks like.
        $result = $this->transfer(
            sameDevice: false,
            chunkWriter: static function ($handle, string $chunk): int {
                fwrite($handle, substr($chunk, 0, -1));
                return strlen($chunk);
            },
        )->move($source, $destination, TransferOptions::labeled('install'));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('bytes on disk, not 4096', $result->getMessage());
        $this->assertExactlyOneCompleteFile($source, $destination, 4096);
    }

    public function testAFlippedByteInsideASampledWindowIsCaughtByTheDefault(): void
    {
        $source = $this->writeSource('movie.mkv', 4096);
        $destination = $this->destinationDir . '/movie.mkv';

        // A 4 KiB file is smaller than one window, so every byte is inside one.
        $result = $this->transfer(
            sameDevice: false,
            chunkWriter: static function ($handle, string $chunk): int|false {
                $corrupted = $chunk;
                $corrupted[0] = $chunk[0] === 'A' ? 'B' : 'A';
                return fwrite($handle, $corrupted);
            },
        )->move($source, $destination, TransferOptions::labeled('install'));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('differs from the source', $result->getMessage());
        $this->assertExactlyOneCompleteFile($source, $destination, 4096);
    }

    /**
     *  The default's honest limit, pinned so nobody later "fixes" it into a second full
     * read of every file.
     *
     * The windows cap the destination re-read at 8 MiB for a file of any size, and the
     * price of that cap is exactly this: a byte that flips outside every window is
     * invisible to the default and visible only to `transfer.verify_full_hash`. Both
     * halves are asserted in one test because the point is the contrast. The same file,
     * the same corruption, two answers.
     */
    public function testAFlippedByteOutsideEveryWindowIsCaughtOnlyByTheFullHash(): void
    {
        $size = 40 * 1024 * 1024;
        $corruptAt = $this->offsetOutsideEveryWindow($size);

        foreach ([false, true] as $fullHash) {
            $source = $this->writeSource('movie-' . ($fullHash ? 'full' : 'windows') . '.mkv', $size);
            $destination = $this->destinationDir . '/movie-' . ($fullHash ? 'full' : 'windows') . '.mkv';

            // The offset is taken from the staging handle, not from a counter the closure
            // keeps: a verification failure restarts the copy into a FRESH staging file,
            // and a counter would sail past the corruption point on the retry and hand the
            // test a clean copy it never asked for.
            $result = $this->transfer(
                sameDevice: false,
                chunkWriter: static function ($handle, string $chunk) use ($corruptAt): int|false {
                    $position = ftell($handle);
                    $offset = $corruptAt - (int) $position;
                    if ($offset >= 0 && $offset < strlen($chunk)) {
                        $chunk[$offset] = $chunk[$offset] === 'A' ? 'B' : 'A';
                    }
                    return fwrite($handle, $chunk);
                },
            )->move($source, $destination, new TransferOptions(verifyFullHash: $fullHash, label: 'install'));

            if ($fullHash) {
                self::assertTrue($result->isFailure(), 'the full hash must catch a byte no window covers');
                self::assertStringContainsString('full xxh128 digest', $result->getMessage());
                continue;
            }

            self::assertTrue(
                $result->isSuccess(),
                'the sampled windows deliberately do not cover every byte: ' . $result->getMessage(),
            );
        }
    }

    public function testATransientFailureIsRetriedExactlyOnceAndTheBackoffIsTheDeclaredOne(): void
    {
        $source = $this->writeSource('movie.mkv', 4096);
        $destination = $this->destinationDir . '/movie.mkv';
        $calls = 0;
        $slept = [];

        $result = $this->transfer(
            sameDevice: false,
            chunkWriter: static function ($handle, string $chunk) use (&$calls): int|false {
                $calls++;
                return $calls === 1 ? false : fwrite($handle, $chunk);
            },
            sleeper: static function (int $seconds) use (&$slept): void {
                $slept[] = $seconds;
            },
        )->move($source, $destination, TransferOptions::labeled('install'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(2, $this->reportOf($result)->attempts);
        self::assertSame([SettingsRegistry::TRANSFER_RETRY_BACKOFF_SECONDS[0]], $slept);
        $this->assertNoStagingLeftBehind();
    }

    /**
     *  The raised warning is the test's whole apparatus, and all three parts of it are
     * load-bearing.
     *
     * The engine classifies a write failure from what PHP recorded about it, which on a
     * filesystem that just filled up is an `fwrite()` warning naming `ENOSPC`. Nothing on
     * a development host with hundreds of gigabytes free produces that warning, so the test raises
     * it. The same reason `NoDiagnosticOutputRule` already exempts the stream wrapper
     * that reproduces an unreadable read, and why this class is exempted beside it.
     * `@` keeps the raised warning out of the run's output while still populating
     * `error_get_last()`, which is what the engine reads; `#[WithoutErrorHandler]` keeps
     * PHPUnit from filing the test's own scaffolding as a finding about the test.
     */
    #[WithoutErrorHandler]
    public function testNoSpaceIsNotRetried(): void
    {
        $source = $this->writeSource('movie.mkv', 4096);
        $destination = $this->destinationDir . '/movie.mkv';
        $attempts = 0;
        $slept = [];

        $result = $this->transfer(
            sameDevice: false,
            chunkWriter: static function ($handle, string $chunk) use (&$attempts): false {
                $attempts++;
                // What PHP reports when the filesystem has run out from under the write.
                @trigger_error('fwrite(): Write of 4096 bytes failed: No space left on device', E_USER_WARNING);
                return false;
            },
            sleeper: static function (int $seconds) use (&$slept): void {
                $slept[] = $seconds;
            },
        )->move($source, $destination, TransferOptions::labeled('install'));

        self::assertTrue($result->isFailure());
        self::assertSame(1, $attempts, 'no space cannot be retried away');
        self::assertSame([], $slept);
        self::assertStringContainsString('retrying cannot change this', $result->getMessage());
        $this->assertExactlyOneCompleteFile($source, $destination, 4096);
    }

    /** Same scaffolding as {@see testNoSpaceIsNotRetried()}, for the other permanent failure. */
    #[WithoutErrorHandler]
    public function testPermissionDeniedIsNotRetried(): void
    {
        $source = $this->writeSource('movie.mkv', 4096);
        $destination = $this->destinationDir . '/movie.mkv';
        $attempts = 0;

        $result = $this->transfer(
            sameDevice: false,
            chunkWriter: static function ($handle, string $chunk) use (&$attempts): false {
                $attempts++;
                @trigger_error('fwrite(): Permission denied', E_USER_WARNING);
                return false;
            },
        )->move($source, $destination, TransferOptions::labeled('install'));

        self::assertTrue($result->isFailure());
        self::assertSame(1, $attempts);
        $this->assertExactlyOneCompleteFile($source, $destination, 4096);
    }

    public function testASourceThatChangesUnderTheCopyIsRejected(): void
    {
        $source = $this->writeSource('movie.mkv', 4096);
        $destination = $this->destinationDir . '/movie.mkv';

        $result = $this->transfer(
            sameDevice: false,
            chunkWriter: static function ($handle, string $chunk) use ($source): int|false {
                // Something else appends to the source while the copy is reading it.
                file_put_contents($source, 'MORE', FILE_APPEND);
                return fwrite($handle, $chunk);
            },
        )->move($source, $destination, TransferOptions::labeled('install'));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('changed under the copy', $result->getMessage());
        self::assertFileExists($source);
        self::assertFileDoesNotExist($destination);
    }

    //  Progress

    public function testProgressIsSilentUntilTheTransferHasRunAndThenThrottled(): void
    {
        $source = $this->writeSource('movie.mkv', 40 * 1024 * 1024);
        $destination = $this->destinationDir . '/movie.mkv';
        $clock = new FakeMonotonicClock();
        $reports = [];

        // One second of wall clock per chunk: the first four chunks fall inside the
        // five-second silence, and after that only every second chunk clears the
        // two-second floor.
        $transfer = new FileTransfer(
            $this->deviceIdentity(false),
            $clock,
            self::createStub(LoggerInterface::class),
            self::createStub(Config::class),
            new FakeTempFileRegistry(),
            FixedWritePolicy::readAndWrite(),
            \Tests\Support\FileTransferFactory::inheritedPermissions(),
            new \App\Core\Utils\DirectoryMaker(),
            static function ($handle, string $chunk) use ($clock): int|false {
                $clock->advance(1.0);
                return fwrite($handle, $chunk);
            },
        );

        $result = $transfer->move($source, $destination, new TransferOptions(
            progress: static function (int $done, int $total) use (&$reports): void {
                $reports[] = [$done, $total];
            },
            label: 'install',
        ));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        // 40 MiB at an 8 MiB chunk is five writes, so the clock reaches 5 s at the last
        // one and exactly one report clears both gates.
        self::assertCount(1, $reports);
        self::assertSame([40 * 1024 * 1024, 40 * 1024 * 1024], $reports[0]);
    }

    public function testProgressIsNeverCalledForARename(): void
    {
        $source = $this->writeSource('movie.mkv', 1024);
        $destination = $this->destinationDir . '/movie.mkv';
        $called = false;

        $result = $this->transfer(sameDevice: true)->move($source, $destination, new TransferOptions(
            progress: static function (int $done, int $total) use (&$called): void {
                $called = true;
            },
            label: 'install',
        ));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFalse($called, 'a rename moves no bytes, so there is no progress to report');
    }

    //  Helpers

    //  Lab finding: a case-only rename the share silently ignores

    /**
     * A share that reports a case-only rename as done without doing it is caught, and
     * the rename is completed through a waypoint in the same directory.
     *
     * Measured over CIFS from Linux (cell 27): rename() returns success in 0 ms and the
     * folder still holds `CaseProbe.mkv` with no `caseprobe.mkv` anywhere. Nothing the
     * engine checked could see it, because lookup on a case-insensitive mount answers
     * every question about the new spelling from the old file. The listing is the only
     * witness, which is why the probe below is what a test can stand in for: a
     * development filesystem performs the rename, so the share's behavior has to be
     * simulated at the one place that can observe it.
     */
    public function testACaseOnlyRenameTheShareIgnoredIsRedoneThroughAWaypoint(): void
    {
        // The simulated share keeps the old spelling, which only a case-insensitive disk does.
        $this->requireACaseInsensitiveFilesystem();

        $source = $this->writeSource('CaseProbe.mkv', 4096);
        $destination = $this->sourceDir . '/caseprobe.mkv';
        $looks = 0;

        $result = $this->transfer(
            sameDevice: true,
            listingProbe: static function (string $path) use (&$looks): bool {
                $looks++;
                // False once, the way the share answers, then the waypoint's own check.
                return $looks > 1;
            },
        )->rename($source, $destination);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(2, $looks, 'the listing is read once, then once more after the waypoint');

        $entries = array_values(array_diff((array) scandir($this->sourceDir), ['.', '..']));
        self::assertSame(
            ['caseprobe.mkv'],
            $entries,
            'the file ends under the new casing and the waypoint is not left behind',
        );
    }

    /**
     * A share that will not perform the rename at all says so, and keeps the file.
     *
     * The alternative to this branch is the behavior the lab recorded: reporting success for a
     * rename that did not happen, after which the app stores a path whose casing the
     * filesystem does not have.
     */
    public function testACaseOnlyRenameTheShareRefusesIsReportedAndTheFileKeepsItsName(): void
    {
        // The simulated share keeps the old spelling, which only a case-insensitive disk does.
        $this->requireACaseInsensitiveFilesystem();

        $source = $this->writeSource('CaseProbe.mkv', 4096);
        $destination = $this->sourceDir . '/caseprobe.mkv';

        $result = $this->transfer(
            sameDevice: true,
            listingProbe: static fn(string $path): bool => false,
        )->rename($source, $destination);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('differs only in case', $result->getMessage());

        $entries = array_values(array_diff((array) scandir($this->sourceDir), ['.', '..']));
        self::assertCount(1, $entries, 'no waypoint is left behind by the rollback');
        self::assertSame(
            'CaseProbe.mkv',
            $entries[0],
            'the file is back under the name it started with',
        );
    }

    /**
     * A filesystem that performs the rename is not put through the waypoint.
     *
     * The recovery costs two extra renames, so it must only run where it is needed. This
     * drives the real listing rather than a stand-in, and is skipped where the filesystem
     * is case-sensitive, because there a case-only rename is an ordinary one between two
     * different names and the branch under test cannot be reached.
     */
    public function testAWorkingCaseOnlyRenameNeverReachesTheWaypoint(): void
    {
        $marker = $this->sourceDir . '/CaseMarker.probe';
        touch($marker);
        $caseInsensitive = file_exists($this->sourceDir . '/casemarker.probe');
        unlink($marker);
        if (!$caseInsensitive) {
            self::markTestSkipped('the filesystem is case-sensitive; the branch cannot be reached');
        }

        $source = $this->writeSource('CaseProbe.mkv', 4096);
        $destination = $this->sourceDir . '/caseprobe.mkv';

        $result = $this->transfer(sameDevice: true)->rename($source, $destination);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $entries = array_values(array_diff((array) scandir($this->sourceDir), ['.', '..']));
        self::assertSame(['caseprobe.mkv'], $entries);
    }

    /**
     * The waypoint's second rename waits for the client to stop answering for the
     * destination spelling, and only then renames onto it.
     *
     * Lab round four measured why the recovery did not land: the mount answers
     * `file_exists()` for the new spelling from an entry pointing at the old inode, and a
     * rename whose two sides resolve to one inode is a no-op the client reports as
     * success. The sequence below is the probe's: the listing never shows the new
     * spelling until the client has forgotten it, and the rename is what makes it show.
     */
    public function testTheWaypointWaitsForTheClientToForgetTheDestinationSpelling(): void
    {
        // The simulated share keeps the old spelling, which only a case-insensitive disk does.
        $this->requireACaseInsensitiveFilesystem();

        $source = $this->writeSource('CaseProbe.mkv', 4096);
        $destination = $this->sourceDir . '/caseprobe.mkv';
        $probes = 0;
        $looks = 0;

        $result = $this->transfer(
            sameDevice: true,
            // False once, the way the share answers, then the waypoint's own check.
            listingProbe: static function (string $path) use (&$looks, &$probes): bool {
                $looks++;
                if ($looks > 1) {
                    self::assertGreaterThan(
                        1,
                        $probes,
                        'the second rename waited before it was attempted',
                    );
                }

                return $looks > 1;
            },
            // The cached entry answers for three probes and is gone on the fourth.
            existenceProbe: static function (string $path) use (&$probes): bool {
                return ++$probes < 4;
            },
        )->rename($source, $destination);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(4, $probes, 'the wait ends on the probe that answers, not after it');

        $entries = array_values(array_diff((array) scandir($this->sourceDir), ['.', '..']));
        self::assertSame(['caseprobe.mkv'], $entries);
    }

    /**
     * A client that never forgets is waited out and no further, and the file keeps its
     * name.
     *
     * The bound is what stops the recovery from turning one refused rename into a hung
     * task on a mount whose cache behaves differently from the one this was measured on.
     */
    public function testTheWaitForTheClientIsBoundedAndTheFileIsPutBack(): void
    {
        // The simulated share keeps the old spelling, which only a case-insensitive disk does.
        $this->requireACaseInsensitiveFilesystem();

        $source = $this->writeSource('CaseProbe.mkv', 4096);
        $destination = $this->sourceDir . '/caseprobe.mkv';
        $clock = new FakeMonotonicClock();
        $probes = 0;

        $result = $this->transfer(
            sameDevice: true,
            listingProbe: static fn(string $path): bool => false,
            existenceProbe: static function (string $path) use (&$probes, $clock): bool {
                $probes++;
                $clock->advance(1.0);

                return true;
            },
            clock: $clock,
        )->rename($source, $destination);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('differs only in case', $result->getMessage());
        self::assertSame(
            SettingsRegistry::TRANSFER_CASE_RENAME_WAIT_SECONDS,
            $probes,
            'one probe per second of the cap, and then the wait stops rather than polling '
            . 'for the life of the task',
        );

        $entries = array_values(array_diff((array) scandir($this->sourceDir), ['.', '..']));
        self::assertSame(
            ['CaseProbe.mkv'],
            $entries,
            'the file is back under the name it started with, and no waypoint remains',
        );
    }

    /**
     * A client holding nothing pays one probe.
     *
     * The wait costs a mount that caches no directory entry a single question, which is
     * what keeps the recovery from being a fixed second added to every case-only rename.
     */
    public function testAClientHoldingNothingPaysASingleProbe(): void
    {
        // The simulated share keeps the old spelling, which only a case-insensitive disk does.
        $this->requireACaseInsensitiveFilesystem();

        $source = $this->writeSource('CaseProbe.mkv', 4096);
        $destination = $this->sourceDir . '/caseprobe.mkv';
        $probes = 0;
        $looks = 0;

        $result = $this->transfer(
            sameDevice: true,
            listingProbe: static function (string $path) use (&$looks): bool {
                return ++$looks > 1;
            },
            existenceProbe: static function (string $path) use (&$probes): bool {
                $probes++;

                return false;
            },
        )->rename($source, $destination);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(1, $probes);
    }

    //  Lab finding: the staging file the ladder can abandon

    /**
     * A staging file is in the ledger while it exists, and out of it once it is not.
     *
     * The ledger row is what the sweeper looks for. Without one, a staging file the
     * engine abandons is invisible to every reclaimer the app has.
     */
    public function testAStagingFileIsRememberedWhileItExistsAndForgottenOnceItIsGone(): void
    {
        $source = $this->writeSource('movie.mkv', 4096);
        $destination = $this->destinationDir . '/movie.mkv';
        $ledger = new FakeTempFileRegistry();

        $result = $this->transfer(sameDevice: false, tempFiles: $ledger)
            ->move($source, $destination, TransferOptions::labeled('install'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertCount(1, $ledger->remembered, 'the staging file is recorded before it is written');
        self::assertSame(
            $ledger->remembered,
            $ledger->forgotten,
            'and dropped again once it has become the destination',
        );
    }

    /**
     * A transfer that gives up has recorded every staging file it wrote.
     *
     * Lab cell 8: an NFS export withdrawn mid-copy took the retries to ESTALE, and
     * discardStaging()'s unlink failed against the same stale handle. 1,149,239,296 bytes
     * were left in the destination's `.tmp/` and `select count(*) from temp_files`
     * answered 0. `system-file-cleanup` and a full library scan both ran minutes later and
     * removed nothing, which is what the age gate says they do. Without a row that file
     * waits on OrphanedOutputTempSweeper, so it needs a scan to walk that folder and a day
     * of age; the row is what puts it back within the cleanup task's reach.
     */
    public function testATransferThatGivesUpHasRecordedEveryStagingFileItWrote(): void
    {
        $source = $this->writeSource('movie.mkv', 4096);
        $destination = $this->destinationDir . '/movie.mkv';
        $ledger = new FakeTempFileRegistry();

        $result = $this->transfer(
            sameDevice: false,
            chunkWriter: static fn($handle, string $chunk): false => false,
            tempFiles: $ledger,
        )->move($source, $destination, TransferOptions::labeled('install'));

        self::assertTrue($result->isFailure());
        self::assertNotSame(
            [],
            $ledger->remembered,
            'a give-up with nothing in the ledger leaves the file to the scan backstop alone',
        );
        self::assertFileExists($source, 'the source is untouched, which is the other half');
    }

    //  Lab finding: an absence a gone mount reports

    /**
     * A staging file whose directory has stopped answering keeps its ledger row.
     *
     * Lab round four, cell 8. With the NFS export withdrawn and 1,149,239,296 bytes still
     * on the server, `is_file()` on the staging file answered false, so the give-up path
     * read "the file is gone" and dropped the row the ledger had just added. The ledger was empty
     * for precisely the transfer the ledger exists for.
     *
     * The probe stands in for the filesystem for the reason the class docblock gives about
     * the chunk writer: a development host has no filesystem that stops answering. All six
     * absence probes measured against a stale NFS handle answered false; `scandir()` on the
     * parent is the only one that separates a directory which is empty from one that is not
     * there, because it returns an array for the first and false for the second.
     */
    public function testAStagingFileWhoseDirectoryStoppedAnsweringKeepsItsRow(): void
    {
        $source = $this->writeSource('movie.mkv', 4096);
        $destination = $this->destinationDir . '/movie.mkv';
        $ledger = new FakeTempFileRegistry();
        $asked = [];

        $result = $this->transfer(
            sameDevice: false,
            chunkWriter: static fn($handle, string $chunk): false => false,
            tempFiles: $ledger,
            absenceProbe: static function (string $path) use (&$asked): bool {
                $asked[] = $path;

                return false;
            },
        )->move($source, $destination, TransferOptions::labeled('install'));

        self::assertTrue($result->isFailure());
        self::assertNotSame([], $ledger->remembered);
        self::assertNotSame([], $asked, 'the absence was questioned rather than believed');
        self::assertSame(
            [],
            $ledger->forgotten,
            'an absence reported by a directory that is not answering is not proof the '
            . 'file is gone, and dropping the row on it is what emptied the ledger in the lab',
        );
    }

    /**
     * A staging file that really was removed drops its row.
     *
     * The other direction of the same rule, and the one that keeps the ledger from filling
     * with rows for files nothing will ever reclaim: the unlink worked, the directory
     * answers and does not list the file, so the absence is an absence. No probe is passed,
     * so this drives the production path.
     */
    public function testAStagingFileRemovedFromADirectoryThatAnswersDropsItsRow(): void
    {
        $source = $this->writeSource('movie.mkv', 4096);
        $destination = $this->destinationDir . '/movie.mkv';
        $ledger = new FakeTempFileRegistry();

        $result = $this->transfer(
            sameDevice: false,
            chunkWriter: static fn($handle, string $chunk): false => false,
            tempFiles: $ledger,
        )->move($source, $destination, TransferOptions::labeled('install'));

        self::assertTrue($result->isFailure());
        self::assertSame(
            $ledger->remembered,
            $ledger->forgotten,
            'the directory answers, so an unlink that worked really did remove the file',
        );
    }

    /**
     * @param (callable(resource, string): (int|false))|null $chunkWriter
     * @param (callable(int): void)|null                     $sleeper
     */
    private function transfer(
        ?bool                 $sameDevice,
        ?callable             $chunkWriter = null,
        ?callable             $sleeper = null,
        ?FakeTempFileRegistry $tempFiles = null,
        ?callable             $listingProbe = null,
        ?callable             $existenceProbe = null,
        ?callable             $absenceProbe = null,
        ?FakeMonotonicClock   $clock = null,
        ?WritePolicy          $writePolicy = null,
    ): FileTransfer {
        return new FileTransfer(
            $this->deviceIdentity($sameDevice),
            $clock ?? new FakeMonotonicClock(),
            self::createStub(LoggerInterface::class),
            self::createStub(Config::class),
            $tempFiles ?? new FakeTempFileRegistry(),
            $writePolicy ?? FixedWritePolicy::readAndWrite(),
            \Tests\Support\FileTransferFactory::inheritedPermissions(),
            new \App\Core\Utils\DirectoryMaker(),
            $chunkWriter,
            $sleeper ?? static function (int $seconds): void {},
            $listingProbe,
            $existenceProbe,
            $absenceProbe,
        );
    }

    private function deviceIdentity(?bool $sameDevice): DeviceIdentity
    {
        $identity = self::createStub(DeviceIdentity::class);
        $identity->method('sameDevice')->willReturn($sameDevice);

        return $identity;
    }

    /**
     * Is the filesystem under the test's own temp tree case-insensitive?
     *
     * Probed rather than inferred from `PHP_OS_FAMILY`: the answer belongs to the mount,
     * not the platform. Linux CI running over a CIFS-backed temp directory is
     * case-insensitive, and macOS can be configured either way.
     */
    private function filesystemIsCaseInsensitive(): bool
    {
        $probe = $this->sourceDir . '/CaseProbe.MARKER';
        file_put_contents($probe, 'x');
        clearstatcache();
        $insensitive = file_exists($this->sourceDir . '/caseprobe.marker');
        @unlink($probe);

        return $insensitive;
    }

    private function requireACaseInsensitiveFilesystem(): void
    {
        if (!$this->filesystemIsCaseInsensitive()) {
            self::markTestSkipped(
                'This filesystem is case-sensitive, so a case-only rename never trips the guard '
                . 'this test is about. The lab plan covers it over SMB from Debian and Windows.',
            );
        }
    }

    private function requireACaseSensitiveFilesystem(): void
    {
        if ($this->filesystemIsCaseInsensitive()) {
            self::markTestSkipped(
                'This filesystem is case-insensitive, so it cannot hold two files whose names '
                . 'differ only in case — the hazard this test guards does not exist here.',
            );
        }
    }

    /** A file of exactly `$bytes` whose content is not compressible into a constant. */
    private function writeSource(string $name, int $bytes): string
    {
        $path = $this->sourceDir . '/' . $name;
        $handle = fopen($path, 'wb');
        self::assertNotFalse($handle);
        $written = 0;
        while ($written < $bytes) {
            $block = str_repeat(chr(65 + ($written % 26)), min(65536, $bytes - $written));
            fwrite($handle, $block);
            $written += strlen($block);
        }
        fclose($handle);

        return $path;
    }

    /**
     * An offset the sampled windows demonstrably do not cover. Halfway between the
     * first two of them, computed from the same constants the engine uses so it stays
     * true if they are retuned.
     */
    private function offsetOutsideEveryWindow(int $size): int
    {
        $step = intdiv($size - SettingsRegistry::TRANSFER_VERIFY_WINDOW_BYTES, SettingsRegistry::TRANSFER_VERIFY_WINDOW_COUNT - 1);
        self::assertGreaterThan(
            SettingsRegistry::TRANSFER_VERIFY_WINDOW_BYTES,
            $step,
            'the windows now overlap, so there is no gap left to demonstrate',
        );

        return SettingsRegistry::TRANSFER_VERIFY_WINDOW_BYTES
            + intdiv($step - SettingsRegistry::TRANSFER_VERIFY_WINDOW_BYTES, 2);
    }

    /** @param \App\Core\Models\Result<TransferReport> $result */
    private function reportOf(\App\Core\Models\Result $result): TransferReport
    {
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $report = $result->getValue();
        self::assertInstanceOf(TransferReport::class, $report);

        return $report;
    }

    /**
     * The invariant, as an assertion: after any fault, exactly one complete file exists
     * under a real name and nothing is left staged.
     */
    private function assertExactlyOneCompleteFile(string $source, string $destination, int $bytes): void
    {
        self::assertFileExists($source, 'the source must still be the file of record');
        self::assertSame($bytes, filesize($source));
        self::assertFileDoesNotExist($destination, 'a real name must never hold a partial file');
        $this->assertNoStagingLeftBehind();
    }

    private function assertNoStagingLeftBehind(): void
    {
        $staging = TempDirectoryNames::outputTempDirectoryFor($this->destinationDir);
        if (!is_dir($staging)) {
            return;
        }

        self::assertSame(
            [],
            array_values(array_diff((array) scandir($staging), ['.', '..'])),
            'a staging file outlived the transfer that made it',
        );
    }

    //  Writing bytes the app produced

    /** A write lands every byte under the real name and leaves no staging file or ledger row. */
    public function testAWriteLandsItsBytesUnderTheRealNameAndLeavesNoStaging(): void
    {
        $tempFiles = new FakeTempFileRegistry();
        $destination = $this->destinationDir . '/episode.srt';

        $report = $this->reportOf($this->transfer(sameDevice: true, tempFiles: $tempFiles)
            ->writeFile($destination, "1\n00:00:01,000 --> 00:00:02,000\nHello\n", TransferOptions::labeled('convert-subtitle')));

        self::assertSame("1\n00:00:01,000 --> 00:00:02,000\nHello\n", file_get_contents($destination));
        self::assertSame(TransferMethod::Write, $report->method);
        self::assertSame(TransferVerification::Size, $report->verification);
        self::assertSame(38, $report->bytes);
        self::assertCount(1, $tempFiles->remembered);
        self::assertSame($tempFiles->remembered, $tempFiles->forgotten);
        $this->assertNoStagingLeftBehind();
    }

    public function testAWriteRefusesAnExistingDestinationUnlessOverwriteWasAskedFor(): void
    {
        $destination = $this->destinationDir . '/episode.srt';
        file_put_contents($destination, 'THE ONE ALREADY THERE');

        $refused = $this->transfer(sameDevice: true)->writeFile($destination, 'new', TransferOptions::labeled('convert-subtitle'));
        self::assertTrue($refused->isFailure());
        self::assertSame('THE ONE ALREADY THERE', file_get_contents($destination));

        $allowed = $this->transfer(sameDevice: true)->writeFile($destination, 'new', TransferOptions::labeled('trim-subtitle')->overwriting());
        self::assertTrue($allowed->isSuccess(), $allowed->getMessage());
        self::assertSame('new', file_get_contents($destination));
    }

    /** A short write fails before the rename, so the file already there is untouched. */
    public function testAWriteThatCannotFinishLeavesTheDestinationAsItWas(): void
    {
        $destination = $this->destinationDir . '/episode.srt';
        file_put_contents($destination, 'THE ONE ALREADY THERE');

        $result = $this->transfer(
            sameDevice: true,
            chunkWriter: static fn($handle, string $chunk): int => (int) fwrite($handle, substr($chunk, 0, 3)),
        )->writeFile($destination, 'the replacement text', TransferOptions::labeled('trim-subtitle')->overwriting());

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('wrote 3 of 20 bytes', $result->getMessage());
        self::assertSame('THE ONE ALREADY THERE', file_get_contents($destination));
        $this->assertNoStagingLeftBehind();
    }

    /** Library access refuses a write before the staging folder exists. */
    public function testAWriteIntoAReadOnlyLibraryIsRefusedBeforeAnythingIsCreated(): void
    {
        $result = $this->transfer(sameDevice: true, writePolicy: FixedWritePolicy::readOnlyUnder([$this->destinationDir]))
            ->writeFile($this->destinationDir . '/episode.srt', 'text', TransferOptions::labeled('convert-subtitle'));

        self::assertTrue($result->isFailure());
        self::assertFileDoesNotExist($this->destinationDir . '/episode.srt');
        self::assertDirectoryDoesNotExist(TempDirectoryNames::outputTempDirectoryFor($this->destinationDir));
    }

    // Rewriting a file where it stands

    /** @return iterable<string, array{string}> */
    public static function rewrites(): iterable
    {
        yield 'shorter' => ['new'];
        yield 'longer' => ['THE ONE ALREADY THERE, AND MORE'];
    }

    /** A rewrite reaches every name of the file, and leaves nothing beside it. */
    #[DataProvider('rewrites')]
    public function testARewriteChangesTheFileWhereItStands(string $contents): void
    {
        $path = $this->destinationDir . '/episode.srt';
        file_put_contents($path, 'THE ONE ALREADY THERE');
        $other = $this->destinationDir . '/other-name.srt';
        self::assertTrue(link($path, $other));

        $report = $this->reportOf($this->transfer(sameDevice: true)->rewriteInPlace($path, $contents, TransferOptions::labeled('clean-subtitle')));

        self::assertSame([$contents, $contents], [file_get_contents($path), file_get_contents($other)]);
        self::assertSame([TransferMethod::Write, TransferVerification::Size, strlen($contents)], [$report->method, $report->verification, $report->bytes]);
        $this->assertNoStagingLeftBehind();
    }

    /**
     * A file with one name gets its new text under another name first, so a process that dies
     * after the bytes and before the length is set leaves the old file whole, not a mix.
     */
    public function testAStopDuringAReplaceLeavesAFileWithOneNameWhole(): void
    {
        $path = $this->destinationDir . '/episode.srt';
        file_put_contents($path, 'THE ONE ALREADY THERE');
        // What the name holds once the new bytes are written and before anything else runs is
        // what a process that ends at that moment leaves behind.
        $leftAfterTheBytes = null;
        $transfer = $this->transfer(
            sameDevice: true,
            chunkWriter: static function ($handle, string $chunk) use ($path, &$leftAfterTheBytes): int {
                $written = (int) fwrite($handle, $chunk);
                fflush($handle);
                clearstatcache(true, $path);
                $leftAfterTheBytes = file_get_contents($path);

                return $written;
            },
        );

        self::assertTrue($transfer->replaceContents($path, 'new', TransferOptions::labeled('fix-subtitle'))->isSuccess());

        self::assertSame('THE ONE ALREADY THERE', $leftAfterTheBytes);
        self::assertSame('new', file_get_contents($path));
    }

    /** A file with other names is written where it stands, so every name sees the new text. */
    public function testAReplaceOfAFileWithOtherNamesReachesEveryName(): void
    {
        $path = $this->destinationDir . '/episode.srt';
        file_put_contents($path, 'THE ONE ALREADY THERE');
        $other = $this->destinationDir . '/other-name.srt';
        self::assertTrue(link($path, $other));

        self::assertTrue($this->transfer(sameDevice: true)->replaceContents($path, 'new', TransferOptions::labeled('fix-subtitle'))->isSuccess());

        self::assertSame(['new', 'new'], [file_get_contents($path), file_get_contents($other)]);
        $this->assertNoStagingLeftBehind();
    }

    /** A replace of a file with one name leaves only the new text and no staging file. */
    public function testAReplaceOfAFileWithOneNameLeavesOnlyTheNewText(): void
    {
        $path = $this->destinationDir . '/episode.srt';
        file_put_contents($path, 'THE ONE ALREADY THERE');

        self::assertTrue($this->transfer(sameDevice: true)->replaceContents($path, 'new', TransferOptions::labeled('fix-subtitle'))->isSuccess());

        self::assertSame('new', file_get_contents($path));
        self::assertTrue($this->transfer(sameDevice: true)->replaceContents($path, '', TransferOptions::labeled('fix-subtitle'))->isFailure());
        $this->assertNoStagingLeftBehind();
    }

    /** A write that stops part way, as on a full disk, puts back what the file held. */
    public function testARewriteThatCannotFinishPutsBackWhatTheFileHeld(): void
    {
        $path = $this->destinationDir . '/episode.srt';
        file_put_contents($path, 'THE ONE ALREADY THERE');
        $writes = 0;

        $result = $this->transfer(
            sameDevice: true,
            chunkWriter: static function ($handle, string $chunk) use (&$writes): int {
                return (int) fwrite($handle, ++$writes === 1 ? substr($chunk, 0, 3) : $chunk);
            },
        )->rewriteInPlace($path, 'a replacement text that is longer', TransferOptions::labeled('clean-subtitle'));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('3 of 33 bytes were written', $result->getMessage());
        self::assertStringEndsWith('. The file is as it was', $result->getMessage());
        self::assertSame('THE ONE ALREADY THERE', file_get_contents($path));
    }

    /** A file that holds what could not be put back is not called as it was. */
    public function testARewriteThatCannotPutBackWhatTheFileHeldSaysSo(): void
    {
        $path = $this->destinationDir . '/episode.srt';
        file_put_contents($path, 'THE ONE ALREADY THERE');

        $writes = 0;
        $result = $this->transfer(sameDevice: true, chunkWriter: static function ($handle, string $chunk) use (&$writes): int|false {
            return ++$writes === 1 ? (int) fwrite($handle, substr($chunk, 0, 2)) : false;
        })->rewriteInPlace($path, 'new', TransferOptions::labeled('clean-subtitle'));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('. What it held could not be put back: ', $result->getMessage());
        self::assertSame('neE ONE ALREADY THERE', file_get_contents($path));
    }

    /** A write that changed nothing needs no second one, which the same lock or disk would refuse. */
    public function testARewriteThatWroteNothingSaysTheFileIsAsItWas(): void
    {
        $path = $this->destinationDir . '/episode.srt';
        file_put_contents($path, 'THE ONE ALREADY THERE');
        $writes = 0;

        $result = $this->transfer(sameDevice: true, chunkWriter: static function () use (&$writes): false {
            ++$writes;

            return false;
        })->rewriteInPlace($path, 'new', TransferOptions::labeled('clean-subtitle'));

        self::assertTrue($result->isFailure());
        self::assertStringEndsWith('. The file is as it was', $result->getMessage());
        self::assertSame([1, 'THE ONE ALREADY THERE'], [$writes, file_get_contents($path)]);
    }

    /** A player's shared lock lets the read through and refuses the write. */
    public function testAFileLockedForReadingRefusesARewriteAndIsReportedAsItWas(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('A lock refuses a write on Windows alone.');
        }
        $path = $this->destinationDir . '/episode.srt';
        file_put_contents($path, 'THE ONE ALREADY THERE');
        $lock = fopen($path, 'r+b');
        self::assertIsResource($lock);
        self::assertTrue(flock($lock, LOCK_SH));

        $result = $this->transfer(sameDevice: true)->rewriteInPlace($path, 'new', TransferOptions::labeled('clean-subtitle'));

        flock($lock, LOCK_UN);
        fclose($lock);
        self::assertTrue($result->isFailure());
        self::assertStringEndsWith('. The file is as it was', $result->getMessage());
        self::assertSame('THE ONE ALREADY THERE', file_get_contents($path));
    }

    /** An empty file never replaces a subtitle. */
    public function testARewriteRefusesNothing(): void
    {
        $path = $this->destinationDir . '/episode.srt';
        file_put_contents($path, 'THE ONE ALREADY THERE');

        self::assertTrue($this->transfer(sameDevice: true)->rewriteInPlace($path, '', TransferOptions::labeled('clean-subtitle'))->isFailure());
        self::assertSame('THE ONE ALREADY THERE', file_get_contents($path));
    }

    public function testARewriteMakesNoFile(): void
    {
        $path = $this->destinationDir . '/episode.srt';

        foreach ([$this->transfer(sameDevice: true)->rewriteInPlace($path, 'new', TransferOptions::labeled('clean-subtitle')), $this->transfer(sameDevice: true)->opensForRewrite($path, TransferOptions::labeled('clean-subtitle'))] as $result) {
            self::assertTrue($result->isFailure());
            self::assertStringStartsWith("The file could not be written\n" . PathNormalizer::forDisplay($path) . ': ', $result->getMessage());
        }
        self::assertFileDoesNotExist($path);
    }

    public function testAReadOnlyFileRefusesARewriteAndStaysAsItIs(): void
    {
        $path = $this->destinationDir . '/episode.srt';
        file_put_contents($path, 'THE ONE ALREADY THERE');
        self::assertTrue($this->transfer(sameDevice: true)->opensForRewrite($path, TransferOptions::labeled('clean-subtitle'))->isSuccess());
        chmod($path, 0444);
        if (is_writable($path)) {
            self::markTestSkipped('This account writes a read-only file.');
        }

        $opens = $this->transfer(sameDevice: true)->opensForRewrite($path, TransferOptions::labeled('clean-subtitle'));
        $rewritten = $this->transfer(sameDevice: true)->rewriteInPlace($path, 'new', TransferOptions::labeled('clean-subtitle'));
        $holds = file_get_contents($path);
        chmod($path, 0666);

        self::assertTrue($opens->isFailure());
        self::assertTrue($rewritten->isFailure());
        self::assertStringContainsString('Permission denied', $rewritten->getMessage());
        self::assertSame('THE ONE ALREADY THERE', $holds);
    }

    /** Windows refuses a read and a write of a locked range, so the file stays as it is. */
    public function testALockedFileRefusesARewriteAndStaysAsItIs(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('A lock refuses a write on Windows alone.');
        }
        $path = $this->destinationDir . '/episode.srt';
        file_put_contents($path, 'THE ONE ALREADY THERE');
        $lock = fopen($path, 'r+b');
        self::assertIsResource($lock);
        self::assertTrue(flock($lock, LOCK_EX));

        $result = $this->transfer(sameDevice: true)->rewriteInPlace($path, 'new', TransferOptions::labeled('clean-subtitle'));

        flock($lock, LOCK_UN);
        fclose($lock);
        self::assertTrue($result->isFailure());
        self::assertStringContainsString('what it holds could not be read: ', $result->getMessage());
        self::assertSame('THE ONE ALREADY THERE', file_get_contents($path));
    }

    /** Library access refuses a rewrite before the file is opened. */
    public function testARewriteInAReadOnlyLibraryIsRefused(): void
    {
        $path = $this->destinationDir . '/episode.srt';
        file_put_contents($path, 'THE ONE ALREADY THERE');

        $transfer = $this->transfer(sameDevice: true, writePolicy: FixedWritePolicy::readOnlyUnder([$this->destinationDir]));
        $result = $transfer->rewriteInPlace($path, 'new', TransferOptions::labeled('clean-subtitle'));
        $opens = $transfer->opensForRewrite($path, TransferOptions::labeled('clean-subtitle'));

        self::assertTrue($result->isFailure());
        self::assertTrue($opens->isFailure(), 'A caller that asks first archives no copy.');
        self::assertSame($result->getMessage(), $opens->getMessage());
        self::assertSame('THE ONE ALREADY THERE', file_get_contents($path));
    }

    //  The message names THIS operation, not whatever ran last

    /**
     * A failure message must not quote a diagnostic from before the transfer.
     *
     * error_get_last() is process-wide. Lab cell 9 filled a disk and the engine reported
     * "could not flush ... (file_get_contents(/sys/fs/cgroup/memory/memory.limit_in_bytes):
     * Failed to op...)", naming a component that had nothing to do with the write. The
     * plant below stands in for that unrelated component: the write then fails without
     * saying anything itself, so a message that quotes the plant is quoting the past.
     */
    #[WithoutErrorHandler]
    public function testAWriteFailureDoesNotQuoteADiagnosticFromBeforeTheTransfer(): void
    {
        $source = $this->writeSource('movie.mkv', 4096);
        $destination = $this->destinationDir . '/movie.mkv';

        @trigger_error('UNRELATED: file_get_contents(/sys/fs/cgroup/memory/memory.limit_in_bytes)', E_USER_WARNING);

        $result = $this->transfer(
            sameDevice: false,
            // Fails silently, which is the case that exposes the leak: the engine has
            // nothing of its own to report and must not borrow.
            chunkWriter: static fn($handle, string $chunk): false => false,
        )->move($source, $destination, TransferOptions::labeled('install'));

        self::assertTrue($result->isFailure());
        self::assertStringNotContainsString('UNRELATED', $result->getMessage());
        self::assertStringContainsString('no error reported', $result->getMessage());
    }

    /** The same leak on the short-write branch, which composes its own sentence. */
    #[WithoutErrorHandler]
    public function testAShortWriteMessageDoesNotQuoteAnEarlierDiagnostic(): void
    {
        $source = $this->writeSource('movie.mkv', 4096);
        $destination = $this->destinationDir . '/movie.mkv';

        @trigger_error('UNRELATED: something else entirely', E_USER_WARNING);

        $result = $this->transfer(
            sameDevice: false,
            chunkWriter: static fn($handle, string $chunk): int => 1,
        )->move($source, $destination, TransferOptions::labeled('install'));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('short write', $result->getMessage());
        self::assertStringNotContainsString('UNRELATED', $result->getMessage());
    }

    /**
     * Clearing must not cost the message its real diagnostic.
     *
     * This is the other half of the invariant, and the half a careless fix breaks: clear
     * AFTER the call rather than before it and every message becomes "no error reported",
     * which is worse than the wrong error because it names nothing at all. The rename
     * below fails and PHP records why, so the message has to carry that reason.
     *
     *  Unlike the two above, this test passes with the fix reverted, because a rename
     * that reports its own warning overwrites the planted one anyway. It is kept for the
     * direction the others cannot fail in.
     */
    #[WithoutErrorHandler]
    public function testClearingDoesNotCostTheMessageItsOwnDiagnostic(): void
    {
        $source = $this->writeSource('movie.mkv', 4096);
        $destination = $this->destinationDir . '/no-such-directory/movie.mkv';

        @trigger_error('UNRELATED: a warning from somewhere else', E_USER_WARNING);

        $result = $this->transfer(sameDevice: true)
            ->move($source, $destination, TransferOptions::labeled('install'));

        self::assertTrue($result->isFailure());
        self::assertStringNotContainsString('UNRELATED', $result->getMessage());
        self::assertStringNotContainsString(
            'no error reported',
            $result->getMessage(),
            'the clear ran after the rename instead of before it, so the reason is gone.',
        );
        self::assertFileExists($source, 'a failed rename leaves the source where it was');
    }

    public function testAnEmptiedFileIsDeletedAndOneThatHoldsAnythingStays(): void
    {
        $folder = $this->createTemporaryDirectory('remove-empty');
        $transfer = $this->transfer(sameDevice: true);
        $options = TransferOptions::labeled('test');
        file_put_contents($folder . '/held', 'x');
        file_put_contents($folder . '/empty', '');

        self::assertTrue($transfer->removeEmptyFile($folder . '/held', $options)->isFailure());
        self::assertTrue($transfer->removeEmptyFile($folder, $options)->isFailure());
        self::assertTrue($transfer->removeEmptyFile($folder . '/empty', $options)->isSuccess());
        self::assertTrue($transfer->removeEmptyFile($folder . '/empty', $options)->isSuccess(), 'One that is gone already is deleted.');
        self::assertSame(['held'], array_values(array_diff((array) scandir($folder), ['.', '..'])));
    }

    /**
     * Every method that reads the last error also clears it.
     *
     * The three tests above reach the sites a unit test can make fail on a development
     * host. The rest are a failing fsync, a read error and an unlink the filesystem
     * refuses, which need a misbehaving mount rather than a closure. This is the
     * invariant that covers all twelve call sites: a method that composes
     * lastErrorMessage() into a message and never clears is reporting whatever ran last.
     */
    public function testEveryMethodThatReadsTheLastErrorAlsoClearsItFirst(): void
    {
        $path = dirname(__DIR__, 4) . '/src/Core/Files/FileTransfer.php';
        self::assertFileExists($path);
        $source = (string) file_get_contents($path);

        // Split on method signatures at class-body indentation, which is enough structure
        // for this question and needs no parser.
        $methods = preg_split('/\n    (?:private|protected|public) function /', $source);
        self::assertIsArray($methods);

        $readers = 0;
        foreach ($methods as $method) {
            $name = (string) strtok($method, '(');
            if (!str_contains($method, '$this->lastErrorMessage()')) {
                continue;
            }
            $readers++;
            self::assertStringContainsString(
                'error_clear_last();',
                $method,
                sprintf(
                    'FileTransfer::%s composes lastErrorMessage() into a message without '
                    . 'clearing error_get_last() first, so the message can name a '
                    . 'diagnostic from an unrelated component. See lab finding F4.',
                    $name,
                ),
            );
        }

        // Four methods hold the twelve call sites. Both numbers are asserted, because a
        // site deleted from a method that keeps one other site would move neither the
        // method count nor this test without the second assertion.
        self::assertGreaterThanOrEqual(
            4,
            $readers,
            'no methods read lastErrorMessage(); this gate is checking nothing.',
        );
        self::assertGreaterThanOrEqual(
            10,
            substr_count($source, '$this->lastErrorMessage()'),
            'the lastErrorMessage() call sites have thinned out; re-read F4 before '
            . 'lowering this number.',
        );
    }

    /** Two names that differ in a byte that is not UTF-8 are two files, not two spellings of one. */
    public function testNamesThatDifferInAByteAreNoCaseOnlyRename(): void
    {
        self::assertFalse(FileTransfer::isCaseOnlyRename("/m/Film \xE8.mkv", "/m/Film \xE9.mkv"));
        self::assertTrue(FileTransfer::isCaseOnlyRename("/m/Film \xE9.mkv", "/m/film \xE9.mkv"));
        self::assertTrue(FileTransfer::isCaseOnlyRename('/m/Médias', '/m/MÉDIAS'));
    }
}

/**
 * A clock the test drives by hand, so the progress throttle's five-second silence and
 * two-second floor are asserted rather than waited out.
 */
final class FakeMonotonicClock implements MonotonicClock
{
    private float $now = 1000.0;

    public function now(): float
    {
        return $this->now;
    }

    public function advance(float $seconds): void
    {
        $this->now += $seconds;
    }
}
