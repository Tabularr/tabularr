<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\FileStamp;
use App\Core\Files\FileTransfer;
use App\Core\Files\NfoWriteGate;
use App\Core\Files\TransferOptions;
use App\Core\Models\Result;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * While Allow Tabularr to Write NFO Files is off, {@see FileTransfer} refuses every call that would change
 * the bytes of an NFO file, and still moves, renames, and copies one, because those keep its bytes.
 *
 * Each case asserts the disk as well as the `Result`, because a refusal returned after the bytes changed
 * is the failure worth a test. {@see testEveryPublicMethodIsJudged()} fails when a public method is added
 * that nobody has judged, so a new way to write a file cannot pass the gate by being new.
 */
final class FileTransferNfoGateTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** The methods that change the bytes at a path, and ask the gate first. */
    private const array CHANGES_BYTES = ['writeFile', 'removeEmptyFile', 'opensForRewrite', 'rewriteInPlace', 'replaceContents', 'installNewVersion'];

    /** The methods that move, rename, or copy a file whole, and ask the gate only when they would write over an NFO file. placeNewVersion() refuses a name a file holds, so it never does. putBackPieces() gives an MKV that an edit failed on the bytes it held before, and no NFO file reaches it. */
    private const array KEEPS_BYTES = ['move', 'copy', 'copyAhead', 'finishMove', 'finishStoppedMove', 'putBackSetAsideSource', 'settleSetAsideSource', 'rename', 'moveLink', 'renameFolder', 'placeNewVersion', 'putBackPieces'];

    /** The methods that change no file's bytes: folders, times, questions such as whether a folder may be renamed into another, the removal of the engine's own staging copies, which are in a `.tmp/` folder and are no NFO file, and the empty `.ignore` file of a folder a file waits in, which is no NFO file either, and the wait until a file is on its disk. */
    private const array NO_FILE_BYTES = ['__construct', 'announceMove', 'announceMovesAhead', 'isStoppedMove', 'isThere', 'forgetFormerName', 'isSameInode', 'mayRenameFolderInto', 'setModifiedTime', 'createDirectory', 'removeCreatedFolders', 'removeAbandonedCopies', 'markWaitingFolder', 'waitingFolderIsMarked', 'removeEmptyWaitingFolder', 'readOnlyGroupRefusal', 'sameFileUnderAnotherCase', 'isCaseOnlyRename', 'caseRenameWaypointAmong', 'isTakenByAnother', 'roomToCopy', 'roomToCopyAll', 'roomToMove', 'roomToReplaceContents', 'syncToDisk'];

    private const string BYTES = "<movie><title>Kept</title></movie>\n";

    private string $root;

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('transfer-nfo-gate');
    }

    public function testEveryPublicMethodIsJudged(): void
    {
        $methods = array_map(static fn(\ReflectionMethod $method): string => $method->getName(), new \ReflectionClass(FileTransfer::class)->getMethods(\ReflectionMethod::IS_PUBLIC));
        $judged = [...self::CHANGES_BYTES, ...self::KEEPS_BYTES, ...self::NO_FILE_BYTES];
        sort($methods);
        sort($judged);

        self::assertSame($judged, $methods, 'A public method of FileTransfer that writes or deletes a file asks NfoWriteGate, and this test lists it as CHANGES_BYTES.');
    }

    /** @return iterable<string, array{\Closure(FileTransfer, string): Result<mixed>}> */
    public static function changes(): iterable
    {
        yield 'a write over it' => [static fn(FileTransfer $files, string $nfo): Result => $files->writeFile($nfo, 'new', TransferOptions::labeled('nfo')->overwriting())];
        yield 'a write in place' => [static fn(FileTransfer $files, string $nfo): Result => $files->rewriteInPlace($nfo, 'new', TransferOptions::labeled('nfo'))];
        yield 'new contents' => [static fn(FileTransfer $files, string $nfo): Result => $files->replaceContents($nfo, 'new', TransferOptions::labeled('nfo'))];
        yield 'the question before a write in place' => [static fn(FileTransfer $files, string $nfo): Result => $files->opensForRewrite($nfo, TransferOptions::labeled('nfo'))];
        yield 'an install of a new version' => [static function (FileTransfer $files, string $nfo): Result {
            $output = dirname($nfo) . '/output.tmp';
            file_put_contents($output, 'new');
            @mkdir(dirname($nfo, 2) . '/trash');

            return $files->installNewVersion($nfo, $output, dirname($nfo, 2) . '/trash/movie.nfo', $nfo);
        }];
        yield 'a move over it' => [static function (FileTransfer $files, string $nfo): Result {
            file_put_contents(dirname($nfo) . '/other.nfo', 'new');

            return $files->move(dirname($nfo) . '/other.nfo', $nfo, TransferOptions::labeled('nfo')->overwriting());
        }];
        yield 'a copy over it' => [static function (FileTransfer $files, string $nfo): Result {
            file_put_contents(dirname($nfo) . '/other.txt', 'new');

            return $files->copy(dirname($nfo) . '/other.txt', $nfo, TransferOptions::labeled('nfo')->overwriting());
        }];
    }

    /** @param \Closure(FileTransfer, string): Result<mixed> $change */
    #[DataProvider('changes')]
    public function testAChangeToTheBytesOfAnNfoFileIsRefusedWhileTheSwitchIsOff(\Closure $change): void
    {
        $nfo = $this->nfo('Movie (2020)/movie.nfo');

        $result = $change(FileTransferFactory::nfoWritingOff(), $nfo);

        self::assertTrue($result->isFailure(), 'The change was not refused.');
        self::assertStringContainsString(NfoWriteGate::BECAUSE, $result->getMessage());
        self::assertSame(self::BYTES, file_get_contents($nfo));
    }

    /** @param \Closure(FileTransfer, string): Result<mixed> $change */
    #[DataProvider('changes')]
    public function testTheSameChangeGoesAheadWhileTheSwitchIsOn(\Closure $change): void
    {
        $nfo = $this->nfo('Movie (2020)/movie.nfo');

        $result = $change(FileTransferFactory::sameDevice(), $nfo);

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    public function testAnEmptyNfoFileIsNotDeletedWhileTheSwitchIsOff(): void
    {
        $nfo = $this->root . '/empty.nfo';
        file_put_contents($nfo, '');

        $result = FileTransferFactory::nfoWritingOff()->removeEmptyFile($nfo, TransferOptions::labeled('nfo'));

        self::assertTrue($result->isFailure());
        self::assertFileExists($nfo);
    }

    public function testANewNfoFileIsNotWrittenWhileTheSwitchIsOff(): void
    {
        $nfo = $this->root . '/tvshow.NFO';

        $result = FileTransferFactory::nfoWritingOff()->writeFile($nfo, self::BYTES, TransferOptions::labeled('nfo'));

        self::assertTrue($result->isFailure());
        self::assertFileDoesNotExist($nfo);
    }

    /** A video that moves or is renamed takes its NFO file along, and the file keeps its bytes. */
    public function testAMoveARenameAndACopyCarryAnNfoFileAlongWhileTheSwitchIsOff(): void
    {
        $files = FileTransferFactory::nfoWritingOff();
        $nfo = $this->nfo('Old/Movie.nfo');
        mkdir($this->root . '/New');

        self::assertTrue($files->rename($nfo, $this->root . '/Old/Film.nfo')->isSuccess());
        self::assertTrue($files->move($this->root . '/Old/Film.nfo', $this->root . '/New/Film.nfo', TransferOptions::labeled('nfo'))->isSuccess());
        self::assertTrue($files->copy($this->root . '/New/Film.nfo', $this->root . '/New/Copy.nfo', TransferOptions::labeled('nfo'))->isSuccess());
        $ahead = $files->copyAhead($this->root . '/New/Copy.nfo', $this->root . '/Old/Copy.nfo', TransferOptions::labeled('nfo'));
        self::assertTrue($ahead->isSuccess(), $ahead->getMessage());

        self::assertSame(self::BYTES, file_get_contents($this->root . '/New/Film.nfo'));
        self::assertSame(self::BYTES, file_get_contents($this->root . '/New/Copy.nfo'));
    }

    /** Any other file is written as before, so only NFO files are held. */
    public function testAnyOtherFileIsWrittenWhileTheSwitchIsOff(): void
    {
        $files = FileTransferFactory::nfoWritingOff();

        self::assertTrue($files->writeFile($this->root . '/movie.nfo.txt', 'text', TransferOptions::labeled('t'))->isSuccess());
        self::assertTrue($files->writeFile($this->root . '/info', 'text', TransferOptions::labeled('t'))->isSuccess());
        self::assertTrue($files->writeFile($this->root . '/mediainfo.json', 'text', TransferOptions::labeled('t'))->isSuccess());
    }

    public function testAWriteThroughALinkToAnNfoFileIsRefused(): void
    {
        $nfo = $this->nfo('movie.nfo');
        $link = $this->root . '/notes.txt';
        if (!@symlink($nfo, $link)) {
            self::markTestSkipped('This host makes no symbolic link without the right to.');
        }

        $result = FileTransferFactory::nfoWritingOff()->rewriteInPlace($link, 'new', TransferOptions::labeled('t'));

        self::assertTrue($result->isFailure());
        self::assertSame(self::BYTES, file_get_contents($nfo));
    }

    public function testAMoveFinishedAfterItsCopyKeepsTheBytes(): void
    {
        $files = FileTransferFactory::nfoWritingOff();
        $nfo = $this->nfo('a/movie.nfo');
        mkdir($this->root . '/b');
        $copy = $this->root . '/b/movie.nfo';
        copy($nfo, $copy);
        $stamp = FileStamp::of($nfo);
        self::assertNotNull($stamp);

        $result = $files->finishMove($nfo, $copy, $stamp, TransferOptions::labeled('nfo'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(self::BYTES, file_get_contents($copy));
    }

    private function nfo(string $relative): string
    {
        $path = $this->root . '/' . $relative;
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, self::BYTES);

        return $path;
    }
}
