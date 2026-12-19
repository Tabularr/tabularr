<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Config\SettingsRegistry;
use App\Core\Files\OutputRoom;
use App\Core\Files\TransferOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The one rule of the room a file Tabularr writes needs, which every writer asks, for an output
 * and for the copy of an original it keeps in the trash alike: a video, an audio file, or a disc
 * image keeps the margin free beside it, a subtitle, an NFO or other text file, or a picture needs
 * only its own size, and a file of no kind Tabularr knows keeps the margin from a hundredth of it.
 */
final class OutputRoomTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testAFileOfNoKnownKindOfAHundredthOfTheMarginOrMoreKeepsTheMarginFree(): void
    {
        $big = (int) (SettingsRegistry::TEMP_FREE_SPACE_MARGIN_BYTES / 100) + 150_000;
        $room = new OutputRoom(static fn(string $folder): float => 8.0 * 1024 * 1024);

        $result = $room->check(sys_get_temp_dir(), $big, OutputRoom::outputOf('/media/Movie.bin'));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('and Tabularr keeps 256 MB free beside each output it writes, so the output of', $result->getMessage());
        self::assertTrue($room->check(sys_get_temp_dir(), $big - 300_000, OutputRoom::outputOf('/media/Movie.bin'))->isSuccess());
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function kinds(): iterable
    {
        yield 'a Matroska video' => ['/media/Movie (2001)/Movie (2001).mkv', true];
        yield 'an MP4 video in capitals' => ['/media/Movie (2001)/Movie (2001).MP4', true];
        yield 'a FLAC track' => ['/media/Music/Artist/01 Song.flac', true];
        yield 'an Opus track' => ['/media/Music/Artist/01 Song.opus', true];
        yield 'a disc image' => ['/media/Movie (2001)/Movie (2001).iso', true];
        yield 'an SRT subtitle' => ['/media/Movie (2001)/Movie (2001).en.srt', false];
        yield 'an ASS subtitle' => ['/media/Movie (2001)/Movie (2001).en.ass', false];
        yield 'a PGS subtitle' => ['/media/Movie (2001)/Movie (2001).en.sup', false];
        yield 'an NFO file' => ['/media/Movie (2001)/Movie (2001).nfo', false];
        yield 'a poster' => ['/media/Movie (2001)/poster.jpg', false];
    }

    /**
     * A file of 2.8 MB on a disk with 8 MB free: a video or audio file keeps the margin whatever
     * its size, and a subtitle, an NFO file, or a picture needs only its own size whatever its size.
     */
    #[DataProvider('kinds')]
    public function testAFileIsSizedByItsKind(string $path, bool $keepsTheMargin): void
    {
        $room = new OutputRoom(static fn(string $folder): float => 8.0 * 1024 * 1024);

        foreach ([OutputRoom::outputOf($path), OutputRoom::trashCopyOf($path), OutputRoom::copyOf($path)] as $file) {
            foreach ([2_936_013, 1_048_576] as $bytes) {
                $result = $room->check(sys_get_temp_dir(), $bytes, $file);
                self::assertSame($keepsTheMargin, $result->isFailure(), $file->what . ' of ' . $bytes . ' bytes: ' . $result->getMessage());
            }
        }
    }

    /**
     * Remove ASS Tags from SRT Files on a 2.8 MB subtitle on a disk with 8 MB free: the copy of the
     * original kept in the trash needs only its own size, as the changed subtitle does.
     */
    public function testTheTrashCopyOfALargeSubtitleNeedsOnlyItsOwnSize(): void
    {
        $root = $this->createTemporaryDirectory('output-room-trash-copy');
        file_put_contents($root . '/Movie.srt', str_repeat('x', 2_936_013));
        $transfer = FileTransferFactory::sameDeviceWithFreeSpace(8.0 * 1024 * 1024);

        self::assertTrue($transfer->roomToCopy($root . '/Movie.srt', $root . '/trash/Movie.ORIGINAL_1.srt', OutputRoom::trashCopyOf($root . '/Movie.srt'))->isSuccess());
        self::assertTrue($transfer->roomToReplaceContents($root . '/Movie.srt', str_repeat('y', 2_800_000))->isSuccess());
        self::assertTrue($transfer->roomToCopy($root . '/Movie.srt', $root . '/trash/Movie.srt', OutputRoom::trashCopyOfTrack('subtitle', $root . '/Movie.mkv'))->isSuccess());
    }

    /** The copy of a track of a video is sized by the kind of its track, not by the video. */
    public function testTheTrashCopyOfATrackIsSizedByItsTrack(): void
    {
        $room = new OutputRoom(static fn(string $folder): float => 8.0 * 1024 * 1024);

        self::assertTrue($room->check(sys_get_temp_dir(), 5 * 1024 * 1024, OutputRoom::trashCopyOfTrack('subtitle', '/media/Movie.mkv'))->isSuccess());
        $audio = $room->check(sys_get_temp_dir(), 1024 * 1024, OutputRoom::trashCopyOfTrack('audio', '/media/Movie.mkv'));
        self::assertTrue($audio->isFailure());
        self::assertStringContainsString('so the copy of an audio track of', $audio->getMessage());
    }

    /**
     * A subtitle file written from a video's picture track is a subtitle, so it needs only its own
     * size, as the image-based subtitles copied out of the video and the pictures Tesseract reads do.
     */
    public function testWhatASubtitleIsMadeFromNeedsOnlyItsOwnSize(): void
    {
        $room = new OutputRoom(static fn(string $folder): float => 8.0 * 1024 * 1024);

        foreach ([
            OutputRoom::outputOf('/media/Movie.mkv', 'srt'),
            OutputRoom::pictureSubtitlesOf('/media/Movie.mkv'),
            OutputRoom::picturesTesseractReadsFor('/media/Movie.mkv'),
        ] as $file) {
            self::assertTrue($room->check(sys_get_temp_dir(), 5 * 1024 * 1024, $file)->isSuccess(), $file->what);
        }
        self::assertTrue($room->check(sys_get_temp_dir(), 5 * 1024 * 1024, OutputRoom::outputOf('/media/Movie.mkv'))->isFailure());
        self::assertStringStartsWith('the folder of pictures that Tesseract reads for ', OutputRoom::picturesTesseractReadsFor('/media/Movie.mkv')->what);
        self::assertStringStartsWith('the copy of the image-based subtitles of ', OutputRoom::pictureSubtitlesOf('/media/Movie.mkv')->what);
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

        self::assertTrue($room->check(sys_get_temp_dir(), 10 * 1024 * 1024 * 1024, OutputRoom::outputOf('/media/Movie.mkv'))->isSuccess());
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
