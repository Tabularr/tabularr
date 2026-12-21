<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\FilesystemLink;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\Temp\CreatesDirectoryLinks;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The folders the engine creates are reported so a failed caller can remove them, and a
 * symbolic link moves as a link.
 */
final class FileTransferFoldersAndLinksTest extends TestCase
{
    use CreatesDirectoryLinks;
    use CreatesTemporaryDirectories;

    private string $root;

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('folders-and-links');
    }

    public function testCreateDirectoryReportsTheFoldersItCreatedParentsFirst(): void
    {
        mkdir($this->root . '/Trash');

        $created = FileTransferFactory::sameDevice()->createDirectory($this->root . '/Trash/MoveToTrash/Title/Season 01');

        self::assertTrue($created->isSuccess());
        self::assertSame([
            $this->root . '/Trash/MoveToTrash',
            $this->root . '/Trash/MoveToTrash/Title',
            $this->root . '/Trash/MoveToTrash/Title/Season 01',
        ], $created->getValue());
        self::assertSame([], FileTransferFactory::sameDevice()->createDirectory($this->root . '/Trash')->getValue());
    }

    public function testRemoveCreatedFoldersTakesTheEmptyOnesDeepestFirstAndLeavesOneThatHoldsAFile(): void
    {
        $transfer = FileTransferFactory::sameDevice();
        $first = $transfer->createDirectory($this->root . '/Trash/DeleteTitle/Artist/Album One')->getValue();
        $second = $transfer->createDirectory($this->root . '/Trash/DeleteTitle/Artist/Album Two')->getValue();
        file_put_contents($this->root . '/Trash/DeleteTitle/Artist/Album Two/01.mp3.trashed', 'kept');

        $removed = $transfer->removeCreatedFolders([...$first, ...$second]);

        self::assertSame([$this->root . '/Trash/DeleteTitle/Artist/Album One'], $removed);
        self::assertDirectoryExists($this->root . '/Trash/DeleteTitle/Artist/Album Two');
    }

    /**
     * A folder a file waits in, `.tmp` or one that ends in `.trading-names`, gets an empty `.ignore`
     * file as it is made, before any file goes in, which keeps Emby on Windows out of it, and no
     * other folder gets one.
     */
    public function testAWaitingFolderIsMadeWithAnIgnoreFileAndNoOtherFolderIs(): void
    {
        $transfer = FileTransferFactory::sameDevice();

        self::assertTrue($transfer->createDirectory($this->root . '/Show/Season 01/.tmp')->isSuccess());
        self::assertTrue($transfer->createDirectory($this->root . '/Show/Season 01/.0123abcd.trading-names')->isSuccess());

        self::assertSame('', file_get_contents($this->root . '/Show/Season 01/.tmp/.ignore'));
        self::assertSame('', file_get_contents($this->root . '/Show/Season 01/.0123abcd.trading-names/.ignore'));
        self::assertFileDoesNotExist($this->root . '/Show/Season 01/.ignore');
        self::assertFileDoesNotExist($this->root . '/Show/.ignore');
    }

    /**
     * A folder a file waits in that an older version made, with no `.ignore` file, gets one when a
     * file is about to go in, and a folder Tabularr may not write in is left as it is.
     */
    public function testAnExistingWaitingFolderGetsItsIgnoreFileWhereTabularrMayWrite(): void
    {
        mkdir($this->root . '/Show/Season 01/.tmp', 0777, true);
        mkdir($this->root . '/Locked/Season 01/.tmp', 0777, true);

        self::assertTrue(FileTransferFactory::sameDevice()->createDirectory($this->root . '/Show/Season 01/.tmp')->isSuccess());
        self::assertTrue(FileTransferFactory::readOnlyUnder($this->root . '/Locked')->createDirectory($this->root . '/Locked/Season 01/.tmp')->isSuccess());

        self::assertFileExists($this->root . '/Show/Season 01/.tmp/.ignore');
        self::assertFileDoesNotExist($this->root . '/Locked/Season 01/.tmp/.ignore');
    }

    /**
     * A waiting folder that holds only its `.ignore` file counts as empty, so it goes with the file,
     * and one that holds a file of a person's own beside it stays, with its `.ignore` file.
     */
    public function testRemoveCreatedFoldersTakesAWaitingFolderWithItsIgnoreFileAndKeepsOneThatHoldsAFile(): void
    {
        $transfer = FileTransferFactory::sameDevice();
        $empty = $transfer->createDirectory($this->root . '/Show/Season 01/.0123abcd.trading-names')->getValue();
        $held = $transfer->createDirectory($this->root . '/Show/Season 02/.0123abce.trading-names')->getValue();
        file_put_contents($this->root . '/Show/Season 02/.0123abce.trading-names/notes.txt', 'mine');

        $removed = $transfer->removeCreatedFolders([...$empty, ...$held]);

        self::assertContains($this->root . '/Show/Season 01/.0123abcd.trading-names', $removed);
        self::assertDirectoryDoesNotExist($this->root . '/Show/Season 01/.0123abcd.trading-names');
        self::assertFileExists($this->root . '/Show/Season 02/.0123abce.trading-names/notes.txt');
        self::assertFileExists($this->root . '/Show/Season 02/.0123abce.trading-names/.ignore');
    }

    public function testALinkMovesAsALinkWithItsTargetTextAndItsTargetUntouched(): void
    {
        $this->requireSymlinks();
        mkdir($this->root . '/Season 01');
        mkdir($this->root . '/Season 1');
        file_put_contents($this->root . '/Season 01/E01.mkv', 'video');
        symlink('E01.mkv', $this->root . '/Season 01/E16.mkv');

        $moved = FileTransferFactory::sameDevice()->moveLink($this->root . '/Season 01/E16.mkv', $this->root . '/Season 1/E16.mkv');

        self::assertTrue($moved->isSuccess(), $moved->getMessage());
        self::assertTrue(is_link($this->root . '/Season 1/E16.mkv'));
        self::assertSame('E01.mkv', readlink($this->root . '/Season 1/E16.mkv'));
        self::assertFalse(is_link($this->root . '/Season 01/E16.mkv'));
        self::assertSame('video', file_get_contents($this->root . '/Season 01/E01.mkv'));
    }

    /** A folder link moves as the link, so the folder it points to keeps its name and its files. */
    #[\PHPUnit\Framework\Attributes\DataProvider('directoryLinkKinds')]
    public function testAFolderLinkMovesAsTheLink(string $kind): void
    {
        mkdir($this->root . '/target');
        file_put_contents($this->root . '/target/E01.mkv', 'video');
        $this->createDirectoryLink($kind, $this->root . '/target', $this->root . '/Show');
        $this->trackDirectoryLink($this->root . '/Show Renamed');

        $moved = FileTransferFactory::sameDevice()->moveLink($this->root . '/Show', $this->root . '/Show Renamed');

        self::assertTrue($moved->isSuccess(), $moved->getMessage());
        self::assertTrue(FilesystemLink::isLink($this->root . '/Show Renamed'));
        self::assertFalse(FilesystemLink::isLink($this->root . '/Show'));
        self::assertFileDoesNotExist($this->root . '/Show');
        self::assertSame('video', file_get_contents($this->root . '/Show Renamed/E01.mkv'));
        self::assertSame('video', file_get_contents($this->root . '/target/E01.mkv'));
    }

    public function testALinkIsNotCopiedAcrossDevicesAndARegularFileIsNotALink(): void
    {
        $this->requireSymlinks();
        mkdir($this->root . '/a');
        mkdir($this->root . '/b');
        file_put_contents($this->root . '/a/file.mkv', 'video');
        symlink('file.mkv', $this->root . '/a/link.mkv');

        $across = FileTransferFactory::crossDevice()->moveLink($this->root . '/a/link.mkv', $this->root . '/b/link.mkv');
        $regular = FileTransferFactory::sameDevice()->moveLink($this->root . '/a/file.mkv', $this->root . '/b/file.mkv');

        self::assertTrue($across->isFileSystemFailure());
        self::assertTrue(is_link($this->root . '/a/link.mkv'));
        self::assertFileDoesNotExist($this->root . '/b/link.mkv');
        self::assertTrue($regular->isFileNotFoundFailure());
        self::assertFileExists($this->root . '/a/file.mkv');
    }

    private function requireSymlinks(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Creating a symbolic link needs a privilege the Windows development host does not hold.');
        }
    }

    public function testAFolderIsRenamedWithEverythingInIt(): void
    {
        mkdir($this->root . '/a.trickplay/320', 0o777, true);
        file_put_contents($this->root . '/a.trickplay/320/0.jpg', 'x');
        mkdir($this->root . '/Season 02');

        $renamed = FileTransferFactory::sameDevice()->renameFolder($this->root . '/a.trickplay', $this->root . '/Season 02/b.trickplay');

        self::assertTrue($renamed->isSuccess(), $renamed->getMessage());
        self::assertFileExists($this->root . '/Season 02/b.trickplay/320/0.jpg');
        self::assertDirectoryDoesNotExist($this->root . '/a.trickplay');
    }

    public function testAFolderIsNeverRenamedOverAnotherNorToAnotherDevice(): void
    {
        foreach (['a', 'taken'] as $name) {
            mkdir($this->root . '/' . $name);
        }
        file_put_contents($this->root . '/file', 'x');

        self::assertStringContainsString('destination already exists', FileTransferFactory::sameDevice()->renameFolder($this->root . '/a', $this->root . '/taken')->getMessage());
        self::assertStringContainsString('destination already exists', FileTransferFactory::sameDevice()->renameFolder($this->root . '/a', $this->root . '/file')->getMessage());
        self::assertStringContainsString('source is not a folder', FileTransferFactory::sameDevice()->renameFolder($this->root . '/file', $this->root . '/b')->getMessage());
        self::assertStringContainsString('destination folder does not exist', FileTransferFactory::sameDevice()->renameFolder($this->root . '/a', $this->root . '/none/b')->getMessage());
        self::assertStringContainsString('different filesystems', FileTransferFactory::crossDevice()->renameFolder($this->root . '/a', $this->root . '/b')->getMessage());
        self::assertTrue(FileTransferFactory::readOnlyUnder($this->root)->renameFolder($this->root . '/a', $this->root . '/b')->isFailure());
        self::assertDirectoryExists($this->root . '/a');
    }

    /**
     * A task asks before it plans a folder's move whether the folder can be renamed there, and a
     * destination the move would create is asked by the folder above it that is there.
     */
    public function testAFolderMayBeRenamedOnlyIntoAFolderOnItsOwnDevice(): void
    {
        mkdir($this->root . '/a');

        self::assertTrue(FileTransferFactory::sameDevice()->mayRenameFolderInto($this->root . '/a', $this->root . '/Season 02/Subs'));
        self::assertFalse(FileTransferFactory::crossDevice()->mayRenameFolderInto($this->root . '/a', $this->root . '/Season 02'));
    }

    public function testALinkToAFolderIsNotRenamedAsOne(): void
    {
        $this->requireSymlinks();
        mkdir($this->root . '/real');
        symlink($this->root . '/real', $this->root . '/link');

        self::assertStringContainsString('source is not a folder', FileTransferFactory::sameDevice()->renameFolder($this->root . '/link', $this->root . '/b')->getMessage());
    }
}
