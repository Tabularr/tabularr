<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Rename;

use App\Core\Utils\PathNormalizer;
use App\Tasks\User\Rename\RenameMoveList;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Finish Stopped Renames and Undo read whether a stopped run's title folder move is on the disk through
 * one read, which looks at what the folder above lists. A folder that something renamed back before the
 * read is read as a move not made, as its files then are where the run found them, and one that was
 * emptied is still read as made, because its files went on from the new folder.
 */
final class FolderMoveOnDiskTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root;

    protected function setUp(): void
    {
        $this->root = PathNormalizer::normalize($this->createTemporaryDirectory('folder-move-on-disk'));
    }

    public function testAFolderAtItsNewNameAloneIsAMoveMade(): void
    {
        mkdir($this->root . '/Show (2020)');

        self::assertTrue($this->read());
    }

    public function testAFolderAtItsOldNameAloneIsAMoveNotMade(): void
    {
        mkdir($this->root . '/show');

        self::assertFalse($this->read());
    }

    public function testAFolderRenamedBackBeforeTheReadIsAMoveNotMade(): void
    {
        mkdir($this->root . '/show');
        rename($this->root . '/show', $this->root . '/Show (2020)');
        rename($this->root . '/Show (2020)', $this->root . '/show');

        self::assertFalse($this->read());
    }

    public function testAFolderEmptiedAfterItsMoveIsStillAMoveMade(): void
    {
        mkdir($this->root . '/Show (2020)');
        file_put_contents($this->root . '/Show (2020)/a.mkv', 'a');
        unlink($this->root . '/Show (2020)/a.mkv');

        self::assertTrue($this->read());
    }

    public function testAFolderAtBothNamesOrAtNeitherIsNotKnown(): void
    {
        self::assertNull($this->read(), 'neither');
        mkdir($this->root . '/show');
        mkdir($this->root . '/Show (2020)');

        self::assertNull($this->read(), 'both');
    }

    private function read(): ?bool
    {
        return RenameMoveList::folderMoveOnDisk(['old_path' => $this->root . '/show', 'new_path' => $this->root . '/Show (2020)']);
    }
}
