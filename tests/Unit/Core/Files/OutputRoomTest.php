<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Config\SettingsRegistry;
use App\Core\Files\OutputRoom;
use App\Core\Files\TransferOptions;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The one rule of the room an output needs, which every writer of an output asks: a file of a
 * hundredth of the margin or more keeps the margin free, and a smaller one needs its own size.
 */
final class OutputRoomTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testAFileOfAHundredthOfTheMarginOrMoreKeepsTheMarginFree(): void
    {
        $big = (int) (SettingsRegistry::TEMP_FREE_SPACE_MARGIN_BYTES / 100) + 150_000;
        $room = new OutputRoom(static fn(string $folder): float => 8.0 * 1024 * 1024);

        $result = $room->check(sys_get_temp_dir(), $big, OutputRoom::outputOf('/media/Movie.srt'));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('and Tabularr keeps 256 MB free beside each output it writes, so the output of', $result->getMessage());
    }

    public function testASmallFileNeedsOnlyItsOwnSize(): void
    {
        $room = new OutputRoom(static fn(string $folder): float => 40.0 * 1024);

        self::assertTrue($room->check(sys_get_temp_dir(), 99, OutputRoom::outputOf('/media/Movie.srt'))->isSuccess());
        $refused = $room->check(sys_get_temp_dir(), 50 * 1024, OutputRoom::outputOf('/media/Movie.srt'));
        self::assertTrue($refused->isFailure());
        self::assertStringContainsString('free, less than the 50 KB the output of', $refused->getMessage());
        self::assertStringEndsWith('needs, so it was not written.', $refused->getMessage());
    }

    /**
     * Free space and a size that round to the same whole unit are written with two decimals, and
     * in bytes when those match too, so the sentence never says a disk has less than what it has.
     */
    public function testAFreeSpaceAndASizeThatRoundAlikeAreToldApart(): void
    {
        $twoDecimals = new OutputRoom(static fn(string $folder): float => 1_772_032.0)->check(sys_get_temp_dir(), 1_971_234, OutputRoom::outputOf('/media/Movie.srt'));
        self::assertTrue($twoDecimals->isFailure());
        self::assertStringContainsString('has 1.69 MB free, less than the 1.88 MB the output of', $twoDecimals->getMessage());

        $bytes = new OutputRoom(static fn(string $folder): float => 1_971_000.0)->check(sys_get_temp_dir(), 1_971_234, OutputRoom::outputOf('/media/Movie.srt'));
        self::assertTrue($bytes->isFailure());
        self::assertStringContainsString('has 1,971,000 bytes free, less than the 1,971,234 bytes the output of', $bytes->getMessage());
    }

    public function testAFreeSpaceThatCannotBeReadIsNoRefusal(): void
    {
        $room = new OutputRoom(static fn(string $folder): false => false);

        self::assertTrue($room->check(sys_get_temp_dir(), 10 * 1024 * 1024 * 1024, 'a file')->isSuccess());
    }

    /** A trash folder made only when the copy is written is asked about by the folder above it. */
    public function testAFolderNotMadeYetIsAskedAboutByTheFolderAboveIt(): void
    {
        $root = $this->createTemporaryDirectory('output-room');
        $asked = [];
        $room = new OutputRoom(static function (string $folder) use (&$asked): float {
            $asked[] = $folder;

            return 1.0;
        });

        $result = $room->check($root . '/trash/Fix Subtitle Files/Movie', 10, OutputRoom::trashCopyOf($root . '/Movie.srt'));

        self::assertSame([$root], $asked);
        self::assertStringContainsString('the copy of', $result->getMessage());
        self::assertStringContainsString('that Tabularr keeps in the trash needs, so it was not written.', $result->getMessage());
    }

    /** The text a task writes into a file asks for its room before anything is written. */
    public function testWrittenTextAsksForItsRoom(): void
    {
        $root = $this->createTemporaryDirectory('output-room-write');
        $transfer = FileTransferFactory::sameDeviceWithFreeSpace(10.0);

        $written = $transfer->writeFile($root . '/Movie.srt', str_repeat('x', 100), TransferOptions::labeled('output-room-test'));

        self::assertTrue($written->isFailure());
        self::assertStringStartsWith('The disk of ', $written->getMessage());
        self::assertFileDoesNotExist($root . '/Movie.srt');
        self::assertSame([], glob($root . '/.tmp/*') ?: []);
    }

    /** A file written where it stands needs room only for the bytes it grows by. */
    public function testAFileWrittenWhereItStandsAsksForTheBytesItGrowsBy(): void
    {
        $root = $this->createTemporaryDirectory('output-room-rewrite');
        file_put_contents($root . '/Movie.srt', str_repeat('x', 100));
        $transfer = FileTransferFactory::sameDeviceWithFreeSpace(10.0);

        self::assertTrue($transfer->rewriteInPlace($root . '/Movie.srt', str_repeat('y', 90), TransferOptions::labeled('output-room-test'))->isSuccess());
        self::assertTrue($transfer->rewriteInPlace($root . '/Movie.srt', str_repeat('z', 98), TransferOptions::labeled('output-room-test'))->isSuccess());
        $refused = $transfer->rewriteInPlace($root . '/Movie.srt', str_repeat('w', 200), TransferOptions::labeled('output-room-test'));

        self::assertTrue($refused->isFailure());
        self::assertSame(str_repeat('z', 98), file_get_contents($root . '/Movie.srt'));
    }
}
