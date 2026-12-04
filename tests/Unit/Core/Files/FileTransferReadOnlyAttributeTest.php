<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\TransferFailure;
use App\Core\Files\TransferOptions;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A file with the read-only attribute is not moved to another disk on Windows, and nothing is
 * copied first.
 *
 * Windows does not delete a file with the read-only attribute, so a move to another disk copied
 * the whole file, failed to remove the original with "Permission denied", and removed the copy
 * again, on every run. A move on the same disk is a rename, which Windows allows, so it still
 * goes ahead. PHP's `chmod()` sets and clears the attribute on Windows, and its `stat()` builds
 * the write bits of the mode from the attribute alone.
 */
#[RequiresOperatingSystemFamily('Windows')]
final class FileTransferReadOnlyAttributeTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string BYTES = 'the bytes of a read-only file';

    private string $source = '';

    private string $destinationDir = '';

    /** @var list<string> */
    private array $madeReadOnly = [];

    protected function setUp(): void
    {
        $root = $this->createTemporaryDirectory('read-only-attribute');
        mkdir($root . '/Movies');
        $this->destinationDir = $root . '/Archive';
        mkdir($this->destinationDir);
        $this->source = $root . '/Movies/Dune (2021).mkv';
        file_put_contents($this->source, self::BYTES);
        chmod($this->source, 0444);
    }

    protected function tearDown(): void
    {
        foreach ([$this->source, $this->destinationDir . '/Dune (2021).mkv', ...$this->madeReadOnly] as $path) {
            if (is_file($path)) {
                chmod($path, 0666);
            }
        }
    }

    public function testAMoveToAnotherDiskIsRefusedBeforeAnyByteIsCopied(): void
    {
        $chunks = 0;
        $transfer = FileTransferFactory::crossDeviceWritingWith(static function ($handle, string $chunk) use (&$chunks): int|false {
            $chunks++;

            return fwrite($handle, $chunk);
        });
        $destination = $this->destinationDir . '/Dune (2021).mkv';

        $result = $transfer->move($this->source, $destination, TransferOptions::labeled('move-task'));

        self::assertTrue($result->isFailure());
        self::assertSame(TransferFailure::ReadOnlyAttribute, $result->getFailureReason());
        self::assertSame(
            $this->source . ' has the read-only attribute, and Windows does not let Tabularr delete such a file after it copies it to another drive, '
            . 'so nothing was copied. To clear the attribute, open the file\'s Properties in File Explorer and uncheck Read-only on the General tab, '
            . 'or run attrib -r "' . str_replace('/', '\\', $this->source) . '" in a Command Prompt, and then run the task again.',
            explode("\n", $result->getMessage(), 2)[0],
        );
        self::assertSame(0, $chunks, 'no byte was copied');
        self::assertSame(self::BYTES, file_get_contents($this->source));
        self::assertFileDoesNotExist($destination);
        self::assertDirectoryDoesNotExist($this->destinationDir . '/.tmp', 'no staging folder was made');
    }

    /** The copy a staged install makes ahead of its move is refused for the same reason. */
    public function testACopyAheadOfAMoveToAnotherDiskIsRefused(): void
    {
        $destination = $this->destinationDir . '/Dune (2021).mkv';

        $result = FileTransferFactory::crossDevice()->copyAhead($this->source, $destination, TransferOptions::labeled('archive-original'));

        self::assertTrue($result->isFailure());
        self::assertSame(TransferFailure::ReadOnlyAttribute, $result->getFailureReason());
        self::assertFileDoesNotExist($destination);
        self::assertSame(self::BYTES, file_get_contents($this->source));
    }

    /** A move on the same disk is a rename, which Windows allows for a read-only file. */
    public function testAMoveOnTheSameDiskStillWorks(): void
    {
        $destination = $this->destinationDir . '/Dune (2021).mkv';

        $result = FileTransferFactory::sameDevice()->move($this->source, $destination, TransferOptions::labeled('move-task'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFileDoesNotExist($this->source);
        self::assertSame(self::BYTES, file_get_contents($destination));
    }

    /** A copy leaves the original where it is, so the attribute does not stand in its way. */
    public function testACopyToAnotherDiskStillWorks(): void
    {
        $destination = $this->destinationDir . '/Dune (2021).mkv';

        $result = FileTransferFactory::crossDevice()->copy($this->source, $destination, TransferOptions::labeled('copy-task'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(self::BYTES, file_get_contents($this->source));
        self::assertSame(self::BYTES, file_get_contents($destination));
    }

    /** A file without the attribute moves to another disk as before. */
    public function testAFileWithoutTheAttributeMovesToAnotherDisk(): void
    {
        chmod($this->source, 0666);
        $destination = $this->destinationDir . '/Dune (2021).mkv';

        $result = FileTransferFactory::crossDevice()->move($this->source, $destination, TransferOptions::labeled('move-task'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFileDoesNotExist($this->source);
        self::assertSame(self::BYTES, file_get_contents($destination));
    }

    /**
     * A group of files that move together, such as a video and its subtitles, is asked about
     * every file before any is copied, and the refusal names the file with the attribute.
     */
    public function testAGroupToAnotherDiskIsRefusedForAnyFileWithTheAttribute(): void
    {
        chmod($this->source, 0666);
        $subtitle = dirname($this->source) . '/Dune (2021).en.srt';
        file_put_contents($subtitle, 'a subtitle');
        chmod($subtitle, 0444);
        $this->madeReadOnly[] = $subtitle;

        $result = FileTransferFactory::crossDevice()->readOnlyGroupRefusal([
            [$this->source, $this->destinationDir . '/Dune (2021).mkv'],
            [$subtitle, $this->destinationDir . '/Dune (2021).en.srt'],
        ], TransferOptions::labeled('move-task'));

        self::assertNotNull($result);
        self::assertSame(TransferFailure::ReadOnlyAttribute, $result->getFailureReason());
        self::assertStringStartsWith($subtitle . ' has the read-only attribute, and Windows does not let Tabularr delete such a file', $result->getMessage());
        self::assertSame(self::BYTES, file_get_contents($this->source));
    }

    /** The same group moves on one disk, where a move is a rename, and a group without the attribute moves anywhere. */
    public function testAGroupOnTheSameDiskOrWithoutTheAttributeIsNotRefused(): void
    {
        $moves = [[$this->source, $this->destinationDir . '/Dune (2021).mkv']];

        self::assertNull(FileTransferFactory::sameDevice()->readOnlyGroupRefusal($moves, TransferOptions::labeled('move-task')));
        chmod($this->source, 0666);
        self::assertNull(FileTransferFactory::crossDevice()->readOnlyGroupRefusal($moves, TransferOptions::labeled('move-task')));
    }

    /**
     * A destination folder the move has not made yet is asked about through the nearest folder
     * above it, so a move on one disk into a new folder is still a rename and not refused, and a
     * file that is gone is left to the move itself.
     */
    public function testANewDestinationFolderOnTheSameDiskIsNotRefused(): void
    {
        $transfer = FileTransferFactory::measuringDevices();

        self::assertNull($transfer->readOnlyGroupRefusal(
            [[$this->source, $this->destinationDir . '/New Folder/Deeper/Dune (2021).mkv']],
            TransferOptions::labeled('move-task'),
        ));
        self::assertNull($transfer->readOnlyGroupRefusal(
            [[dirname($this->source) . '/gone.mkv', $this->destinationDir . '/gone.mkv']],
            TransferOptions::labeled('move-task'),
        ));
    }
}
