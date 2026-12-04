<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\FileTransfer;
use App\Core\Files\TransferOptions;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\Temp\CreatesDirectoryLinks;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A move that stopped after its copy is finished only when the copy and the source are two files.
 *
 * A share mounted from Linux gives one file a different number under each spelling of its folder,
 * so a number that differs proves nothing by itself, and finishing such a move would delete the one
 * file there is.
 */
final class FileTransferStoppedMoveTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use CreatesDirectoryLinks;

    private string $root;

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('stopped-move') . '/stopped-move';
        mkdir($this->root . '/source', 0777, true);
        mkdir($this->root . '/destination', 0777, true);
    }

    /** A move on one device is a rename, which leaves no copy, so the same bytes there are somebody's second file. */
    public function testTheSameBytesUnderTwoNamesOnOneDeviceAreNotAStoppedMove(): void
    {
        [$source, $copy] = $this->twoFilesWithTheSameBytes();

        self::assertFalse(FileTransferFactory::sameDevice()->isStoppedMove($source, $copy));
    }

    public function testACopyOnAnotherDeviceWithTheSourcesBytesIsAStoppedMove(): void
    {
        [$source, $copy] = $this->twoFilesWithTheSameBytes();
        $transfer = FileTransferFactory::crossDevice();

        self::assertTrue($transfer->isStoppedMove($source, $copy));
        $finished = $transfer->finishStoppedMove($source, $copy, TransferOptions::labeled('test'));

        self::assertTrue($finished->isSuccess(), $finished->getMessage());
        self::assertFileDoesNotExist($source);
        self::assertSame('the bytes', file_get_contents($copy));
        self::assertSame(['a.mkv'], array_values(array_diff((array) scandir($this->root . '/destination'), ['.', '..'])));
        self::assertSame([], array_values(array_diff((array) scandir($this->root . '/source'), ['.', '..'])));
    }

    /**
     * No check before the delete can rule out one file under two names on every share, so the
     * source gives up its name first, and the file takes it back when the copy went with it.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('directoryLinkKinds')]
    public function testOneFileUnderTwoNamesIsNeverDeletedAsItsOwnCopy(string $kind): void
    {
        $source = $this->root . '/source/a.mkv';
        file_put_contents($source, 'the only copy');
        touch($source, 1_700_000_000);
        $this->createDirectoryLink($kind, $this->root . '/source', $this->root . '/other-name');
        $sameFile = $this->root . '/other-name/a.mkv';

        $finished = $this->believingEveryMoveStopped()->finishStoppedMove($source, $sameFile, TransferOptions::labeled('test'));

        self::assertTrue($finished->isFailure());
        self::assertStringContainsString('one file under two names', $finished->getMessage());
        self::assertSame('the only copy', @file_get_contents($source));
        self::assertSame(['a.mkv'], array_values(array_diff((array) scandir($this->root . '/source'), ['.', '..'])));
    }

    /** A hard link is two names of one file too, and the other name keeps the bytes. */
    public function testTheOtherNameOfAHardLinkKeepsTheBytes(): void
    {
        $source = $this->root . '/source/a.mkv';
        file_put_contents($source, 'linked bytes');
        $other = $this->root . '/destination/a.mkv';
        if (!@link($source, $other)) {
            self::markTestSkipped('Cannot create a hard link here.');
        }

        self::assertFalse(FileTransferFactory::crossDevice()->isStoppedMove($source, $other));
        $finished = $this->believingEveryMoveStopped()->finishStoppedMove($source, $other, TransferOptions::labeled('test'));

        self::assertTrue($finished->isSuccess(), $finished->getMessage());
        self::assertSame('linked bytes', file_get_contents($other));
    }

    /** @return array{string, string} */
    private function twoFilesWithTheSameBytes(): array
    {
        $source = $this->root . '/source/a.mkv';
        $copy = $this->root . '/destination/a.mkv';
        foreach ([$source, $copy] as $path) {
            file_put_contents($path, 'the bytes');
            touch($path, 1_700_000_000);
        }

        return [$source, $copy];
    }

    /** The engine as it is on a share whose file numbers say two files where there is one. */
    private function believingEveryMoveStopped(): FileTransfer
    {
        return FileTransferFactory::believingEveryMoveStopped();
    }
}
