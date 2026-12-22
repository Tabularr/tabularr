<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Extraction;

use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedSubtitleReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Subtitles\EmbeddedSubtitleReaderFactory;
use Tests\Support\Subtitles\SubtitleMatroskaFixture;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The reader takes a Matroska track by its index only where it writes what mkvextract writes, and
 * leaves every other case to mkvextract over the whole file, saying why.
 *
 * `fixture.mkv` and the files beside it were made on lab guest 1677 with mkvmerge and mkvextract 92.0:
 * track 2 is PGS compressed with zlib, as mkvmerge stores PGS by default, 3 is PGS stored as it is,
 * 4 is SubRip, 5 is ASS with a section after its Events, 6 is SSA, and 7 is SubRip compressed with
 * zlib, each beside the file `mkvextract tracks` wrote of it. The pictures of the PGS tracks are text
 * the lab's script drew, and every cue's text was written for the test.
 *
 * `vobsub.mkv` and the `.idx` and `.sub` files beside it were made on lab guest 1681 with mkvmerge and
 * mkvextract 92.0, from VobSub pairs the lab's script drew of sentences written for the test: track 2
 * is VobSub compressed with zlib in French, whose first pictures reach every padding of a pack, 3 is
 * VobSub stored as it is in German with pictures over one pack, 4 has no language element at all and
 * every third picture without a stop time, 5 is undetermined, 6 is Portuguese of Brazil from an `.idx`
 * with carriage returns and no langidx line, 7 is track 2 with its times and durations stretched by
 * mkvmerge, and 8 is tagged zh-Hant-TW. `ffdur.mkv` is track 2 copied by FFmpeg with each block made 50
 * milliseconds longer than its picture's own stop time, which mkvextract writes into each picture, as
 * mkvmerge's own copy of a VobSub track never needs, and `ffvob.mkv` is the French pair copied into an
 * MKV by FFmpeg, whose blocks are SimpleBlocks with no duration. Both got their statistics tags from
 * mkvpropedit. The `windows` folder holds what mkvextract 104.0
 * wrote of the `.idx` files on lab guest 1680, Windows 11, with Tabularr's environment, where the
 * `.sub` files came out the same as on Linux.
 */
final class EmbeddedSubtitleReaderTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string FIXTURES = __DIR__ . '/../../../../Fixtures/EmbeddedSubtitles/';

    /**
     * A DVD subpicture of a 2 by 2 picture: its size, the place of its control sequences, two bytes of
     * run lengths, a first sequence that starts the display, and a second that stops it after 90 ticks
     * of 1,024 ninety-thousandths of a second.
     */
    private const string SPU = "\x00\x18\x00\x06\x11\x11\x00\x00\x00\x11\x06\x00\x04\x00\x05\x01\xFF\x00\x5A\x00\x11\x02\xFF\x00";

    private string $folder;

    private SpyLogger $logger;

    /** @var list<list<string>> */
    private array $ran = [];

    protected function setUp(): void
    {
        $this->folder = $this->createTemporaryDirectory('reader');
        $this->logger = new SpyLogger();
        putenv('MTX_ALWAYS_USE_UNIX_NEWLINES');
    }

    protected function tearDown(): void
    {
        putenv('MTX_ALWAYS_USE_UNIX_NEWLINES');
    }

    /** @return iterable<string, array{int, string}> */
    public static function mkvextractFiles(): iterable
    {
        yield 'PGS compressed with zlib' => [2, 't2.sup'];
        yield 'PGS stored as it is' => [3, 't3.sup'];
        yield 'SubRip' => [4, 't4.srt'];
        yield 'ASS with a section after its Events' => [5, 't5.ass'];
        yield 'SSA' => [6, 't6.ssa'];
        yield 'SubRip compressed with zlib' => [7, 't7.srt'];
    }

    /** @return iterable<string, array{int, string}> */
    public static function windowsTextFiles(): iterable
    {
        yield 'SubRip' => [4, 't4.srt'];
        yield 'ASS with a section after its Events' => [5, 't5.ass'];
        yield 'SSA' => [6, 't6.ssa'];
        yield 'SubRip compressed with zlib' => [7, 't7.srt'];
    }

    #[DataProvider('windowsTextFiles')]
    public function testATextTrackOnWindowsIsReadByTheIndexAndIsWhatMkvextractWroteThere(int $id, string $mkvextractFile): void
    {
        $file = $this->folder . '/' . $mkvextractFile;

        $result = $this->reader(HostPlatform::Windows)->extractMatroskaTracks(self::FIXTURES . 'fixture.mkv', [$id => $file], $this->tool(...));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([], $this->ran, 'mkvextract ran: ' . $this->loggedLine());
        self::assertSame(file_get_contents(self::FIXTURES . 'windows/' . $mkvextractFile), file_get_contents($file));
    }

    public function testATextTrackOnWindowsEndsItsLinesWithLineFeedsAloneWhenTheEnvironmentAsksMkvextractTo(): void
    {
        putenv('MTX_ALWAYS_USE_UNIX_NEWLINES=1');
        $file = $this->folder . '/t5.ass';

        $result = $this->reader(HostPlatform::Windows)->extractMatroskaTracks(self::FIXTURES . 'fixture.mkv', [5 => $file], $this->tool(...));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(file_get_contents(self::FIXTURES . 't5.ass'), file_get_contents($file));
    }

    /** @return iterable<string, array{int}> */
    public static function vobSubTracks(): iterable
    {
        yield 'compressed with zlib, every padding of a pack' => [2];
        yield 'stored as it is, pictures over one pack' => [3];
        yield 'no language element, pictures without a stop time' => [4];
        yield 'undetermined language' => [5];
        yield 'an index with carriage returns and no langidx line' => [6];
        yield 'times and durations stretched by mkvmerge' => [7];
        yield 'a tag with a script and a region' => [8];
    }

    #[DataProvider('vobSubTracks')]
    public function testAVobSubTrackReadByTheIndexIsByteForByteWhatMkvextractWrote(int $id): void
    {
        $this->assertVobSubIsWhatMkvextractWrote($id, HostPlatform::Linux, self::FIXTURES);
    }

    #[DataProvider('vobSubTracks')]
    public function testAVobSubTrackOnWindowsIsWhatMkvextractWroteThere(int $id): void
    {
        $this->assertVobSubIsWhatMkvextractWrote($id, HostPlatform::Windows, self::FIXTURES . 'windows/');
    }

    /** @return iterable<string, array{string, HostPlatform, string}> */
    public static function vobSubTracksFfmpegWrote(): iterable
    {
        yield 'blocks longer than their pictures, Linux' => ['ffdur', HostPlatform::Linux, ''];
        yield 'blocks longer than their pictures, Windows' => ['ffdur', HostPlatform::Windows, 'windows/'];
        yield 'SimpleBlocks with no duration, Linux' => ['ffvob', HostPlatform::Linux, ''];
        yield 'SimpleBlocks with no duration, Windows' => ['ffvob', HostPlatform::Windows, 'windows/'];
    }

    #[DataProvider('vobSubTracksFfmpegWrote')]
    public function testAVobSubTrackFfmpegWroteIsWhatMkvextractWrote(string $name, HostPlatform $platform, string $idxFolder): void
    {
        $file = $this->folder . '/' . $name . '.idx';

        $result = $this->reader($platform)->extractMatroskaTracks(self::FIXTURES . $name . '.mkv', [0 => $file], $this->tool(...));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([], $this->ran, 'mkvextract ran: ' . $this->loggedLine());
        self::assertSame(file_get_contents(self::FIXTURES . $name . '.sub'), file_get_contents($this->folder . '/' . $name . '.sub'), 'The .sub file differs.');
        self::assertSame(file_get_contents(self::FIXTURES . $idxFolder . $name . '.idx'), file_get_contents($file), 'The .idx file differs.');
    }

    public function testAVobSubIndexHeaderThatStartsWithTheFirstLineInAnyCaseKeepsItOnce(): void
    {
        $header = "# VOBSUB index file, v7 (do not modify this line!)\nsize: 720x480\n";
        $video = $this->video(SubtitleMatroskaFixture::bytes(texts: [self::SPU, self::SPU], codecId: 'S_VOBSUB', codecPrivate: $header));

        $this->readByTheIndex($video, 'out.idx');

        self::assertStringStartsWith($header . "langidx: 0\n\nid: en, index: 0\ntimestamp: 00:00:01:000,", (string) file_get_contents($this->folder . '/out.idx'));
    }

    public function testAVobSubTrackWhoseLanguageTheTableDoesNotHoldIsReadWhole(): void
    {
        $this->assertReadWhole(
            SubtitleMatroskaFixture::bytes(texts: [self::SPU, self::SPU], codecId: 'S_VOBSUB', language: 'qaa'),
            'the index way does not know the code mkvextract writes for the language of track 0',
            file: 'out.idx',
        );
    }

    public function testAVobSubTrackWhoseLanguageHoldsBytesAfterANulIsReadWhole(): void
    {
        $this->assertReadWhole(
            SubtitleMatroskaFixture::bytes(texts: [self::SPU, self::SPU], codecId: 'S_VOBSUB', languageIetf: "fr\0x"),
            'the index way does not know the code mkvextract writes for the language of track 0',
            file: 'out.idx',
        );
    }

    public function testAVobSubLanguagePaddedWithNulsIsReadAsLibebmlReadsIt(): void
    {
        $video = $this->video(SubtitleMatroskaFixture::bytes(texts: [self::SPU, self::SPU], codecId: 'S_VOBSUB', language: "fre\0\0"));

        $this->readByTheIndex($video, 'out.idx');

        self::assertStringContainsString("\nid: fr, index: 0\n", (string) file_get_contents($this->folder . '/out.idx'));
    }

    public function testAVobSubIndexCountsHoursAsMkvextractDoesPastSixtyHours(): void
    {
        $video = $this->video(SubtitleMatroskaFixture::bytes(texts: [self::SPU, self::SPU], codecId: 'S_VOBSUB', firstClusterMs: 61 * 3600000 + 1000));

        $this->readByTheIndex($video, 'out.idx');

        self::assertSame(
            "# VobSub index file, v7 (do not modify this line!)\nlangidx: 0\n\nid: en, index: 0\n"
            . "timestamp: 01:00:01:000, filepos: 000000000\ntimestamp: 01:00:03:000, filepos: 000000800\n",
            file_get_contents($this->folder . '/out.idx'),
        );
        self::assertSame(4096, filesize($this->folder . '/out.sub'));
    }

    public function testAVobSubTrackWhoseIndexHeaderStartsWithABytePastAsciiIsReadWhole(): void
    {
        $this->assertReadWhole(
            SubtitleMatroskaFixture::bytes(texts: [self::SPU, self::SPU], codecId: 'S_VOBSUB', codecPrivate: "# VobSub index file, v7 (do not modify this l\xC3\xAFne!)\nsize: 720x480\n"),
            'the index header of track 0 holds a byte mkvextract writes in no set way',
            file: 'out.idx',
        );
    }

    public function testAVobSubTrackWhoseIndexHeaderHoldsANulIsReadWhole(): void
    {
        $this->assertReadWhole(
            SubtitleMatroskaFixture::bytes(texts: [self::SPU, self::SPU], codecId: 'S_VOBSUB', codecPrivate: "size: 720x480\0palette: 000000\n"),
            'the index header of track 0 holds a byte mkvextract writes in no set way',
            file: 'out.idx',
        );
    }

    public function testAVobSubPictureWhoseControlSequenceRunsPastItsBlockIsReadWhole(): void
    {
        $this->assertReadWhole(
            SubtitleMatroskaFixture::bytes(texts: [self::SPU, "\x00\x06\x00\x04\x00\x00"], codecId: 'S_VOBSUB'),
            'a block of track 0 is one mkvextract writes in no set way',
            file: 'out.idx',
        );
    }

    public function testAVobSubPictureThatStartsBeforeZeroIsReadWhole(): void
    {
        $this->assertReadWhole(
            SubtitleMatroskaFixture::bytes(texts: [self::SPU, self::SPU], codecId: 'S_VOBSUB', blockOffsets: [0 => -2000]),
            'a block of track 0 is one mkvextract writes in no set way',
            file: 'out.idx',
        );
    }

    public function testAVobSubTrackNamedWithItsOnlyDotFirstIsReadWhole(): void
    {
        $this->assertReadWhole(
            SubtitleMatroskaFixture::bytes(texts: [self::SPU, self::SPU], codecId: 'S_VOBSUB'),
            'the index way does not know the file names mkvextract gives track 0',
            file: '.idx',
        );
    }

    public function testAVobSubIndexThatCannotBeWrittenFailsAndLeavesNoFile(): void
    {
        $file = $this->folder . '/t2.idx';
        mkdir($file);

        $result = $this->reader()->extractMatroskaTracks(self::FIXTURES . 'vobsub.mkv', [2 => $file], $this->tool(...));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Could not write the index of subtitle track 2', $result->getMessage());
        self::assertSame([], $this->ran);
        self::assertFileDoesNotExist($this->folder . '/t2.sub', 'The .sub file of a read that failed was left.');
    }

    public function testTwoTracksWrittenToOneFileAreLeftToMkvextract(): void
    {
        $file = $this->folder . '/both.sup';

        $result = $this->reader()->extractMatroskaTracks(self::FIXTURES . 'fixture.mkv', [2 => $file, 3 => $file], $this->tool(...));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertCount(1, $this->ran);
        self::assertFileDoesNotExist($file);
        self::assertStringContainsString('because tracks 2 and 3 are written to one file.', $this->loggedLine());
    }

    #[DataProvider('mkvextractFiles')]
    public function testATrackReadByTheIndexIsByteForByteWhatMkvextractWrote(int $id, string $mkvextractFile): void
    {
        $file = $this->folder . '/' . $mkvextractFile;

        $result = $this->reader()->extractMatroskaTracks(self::FIXTURES . 'fixture.mkv', [$id => $file], $this->tool(...));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([], $this->ran, 'mkvextract ran although the index holds every block.');
        self::assertSame(file_get_contents(self::FIXTURES . $mkvextractFile), file_get_contents($file));
    }

    public function testEveryTrackOfOneRequestIsReadInOneIndexReadAndTheLogSaysSo(): void
    {
        $files = [];
        foreach (self::mkvextractFiles() as [$id, $name]) {
            $files[$id] = $this->folder . '/' . $name;
        }

        $result = $this->reader()->extractMatroskaTracks(self::FIXTURES . 'fixture.mkv', $files, $this->tool(...));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        foreach ($files as $file) {
            self::assertSame(file_get_contents(self::FIXTURES . basename($file)), file_get_contents($file));
        }
        self::assertStringContainsString('Read 6 subtitle tracks of', $this->loggedLine());
        self::assertStringContainsString('by its index: 56 blocks and', $this->loggedLine());
    }

    public function testATrackStrippedOfAHeaderGetsItBack(): void
    {
        $video = $this->video(SubtitleMatroskaFixture::bytes(
            texts: [' line', ' line two'],
            contentEncoding: SubtitleMatroskaFixture::encoding(algorithm: 3, settings: 'First'),
        ));

        $this->readByTheIndex($video);

        self::assertSame("\xEF\xBB\xBF1\n00:00:01,000 --> 00:00:02,500\nFirst line\n\n2\n00:00:03,000 --> 00:00:04,500\nFirst line two\n\n", file_get_contents($this->folder . '/out.srt'));
    }

    public function testAFileWithNoIndexIsReadWhole(): void
    {
        $this->assertReadWhole(SubtitleMatroskaFixture::bytes(withCues: false), 'the file has no index');
    }

    public function testATrackWithoutAFrameCountIsReadWhole(): void
    {
        $this->assertReadWhole(SubtitleMatroskaFixture::bytes(withTags: false), 'track 0 has no NUMBER_OF_FRAMES statistics tag');
    }

    public function testAnIndexThatNamesFewerBlocksThanTheFrameCountIsReadWhole(): void
    {
        $this->assertReadWhole(SubtitleMatroskaFixture::bytes(numberOfFrames: 3), 'the index names 2 of the 3 blocks of track 0');
    }

    public function testAnIndexThatLeavesABlockOutIsReadWhole(): void
    {
        $this->assertReadWhole(SubtitleMatroskaFixture::bytes(uncued: [1]), 'the index names 1 of the 2 blocks of track 0');
    }

    public function testAnIndexEntryWithoutAPlaceInItsClusterIsReadWhole(): void
    {
        $this->assertReadWhole(SubtitleMatroskaFixture::bytes(withoutRelativePositions: true), 'the index names a block of track number 1 without its place in its cluster');
    }

    public function testAPlaceThatHoldsABlockOfAnotherTrackIsReadWhole(): void
    {
        $this->assertReadWhole(SubtitleMatroskaFixture::bytes(wrongTrackBlock: 1), 'a place the index gives for track 0 holds no block of that track');
    }

    public function testALacedBlockIsReadWhole(): void
    {
        $this->assertReadWhole(SubtitleMatroskaFixture::bytes(lacedBlock: 0), 'a block of track 0 holds more than one frame');
    }

    public function testAClusterWithoutATimestampIsReadWhole(): void
    {
        $this->assertReadWhole(SubtitleMatroskaFixture::bytes(withoutClusterTimestamp: true), 'the cluster at byte 139 has no timestamp before its blocks');
    }

    public function testACodecTheIndexWayDoesNotWriteIsReadWhole(): void
    {
        $this->assertReadWhole(SubtitleMatroskaFixture::bytes(codecId: 'S_TEXT/WEBVTT'), 'the index way does not write the S_TEXT/WEBVTT codec of track 0');
    }

    public function testAnEncryptedTrackIsReadWhole(): void
    {
        $this->assertReadWhole(SubtitleMatroskaFixture::bytes(contentEncoding: SubtitleMatroskaFixture::encoding(type: 1)), 'track 0 is encrypted');
    }

    public function testACompressionOtherThanZlibOrHeaderStrippingIsReadWhole(): void
    {
        $this->assertReadWhole(SubtitleMatroskaFixture::bytes(contentEncoding: SubtitleMatroskaFixture::encoding(algorithm: 1)), 'track 0 is compressed in a way the index way does not undo');
    }

    public function testAnEncodingBeyondTheBlocksIsReadWhole(): void
    {
        $this->assertReadWhole(SubtitleMatroskaFixture::bytes(contentEncoding: SubtitleMatroskaFixture::encoding(scope: 3)), 'track 0 is encoded beyond its blocks');
    }

    public function testABlockThatDoesNotDecompressIsReadWhole(): void
    {
        $this->assertReadWhole(SubtitleMatroskaFixture::bytes(contentEncoding: SubtitleMatroskaFixture::encoding()), 'a block of track 0 could not be decompressed');
    }

    public function testATextBlockThatIsNotUtf8IsReadWhole(): void
    {
        $this->assertReadWhole(SubtitleMatroskaFixture::bytes(texts: ["Caf\xE9", 'Fine']), 'a block of track 0 is not UTF-8 text');
    }

    public function testAPgsTrackOnWindowsIsReadByTheIndex(): void
    {
        $file = $this->folder . '/t2.sup';

        $result = $this->reader(HostPlatform::Windows)->extractMatroskaTracks(self::FIXTURES . 'fixture.mkv', [2 => $file], $this->tool(...));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([], $this->ran);
        self::assertSame(file_get_contents(self::FIXTURES . 't2.sup'), file_get_contents($file));
    }

    public function testTracksThatHoldMoreThanTheReadMayWriteAreLeftToTheWholeFile(): void
    {
        $video = $this->video(SubtitleMatroskaFixture::bytes());

        $result = $this->reader()->extractMatroskaTracks($video, [0 => $this->folder . '/out.srt'], $this->tool(...), maxBytes: 10);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertCount(1, $this->ran);
        self::assertStringContainsString('because the blocks hold more than the read may write.', $this->loggedLine());
    }

    public function testAFileThatIsNotMatroskaIsReadWhole(): void
    {
        $this->assertReadWhole('not a Matroska file at all', 'the file does not read as a Matroska file');
    }

    public function testOneTrackTheIndexCannotGiveSendsTheWholeRequestToMkvextract(): void
    {
        $file = $this->folder . '/t2.sup';
        $vobSub = $this->folder . '/vobsub.idx';

        $result = $this->reader()->extractMatroskaTracks(self::FIXTURES . 'fixture.mkv', [2 => $file, 0 => $vobSub], $this->tool(...));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['mkvextract', 'tracks', self::FIXTURES . 'fixture.mkv', '2:' . $file, '0:' . $vobSub], $this->ran[0] ?? null);
        self::assertFileDoesNotExist($file);
    }

    private function assertReadWhole(string $bytes, string $reason, ?HostPlatform $platform = null, string $file = 'out.srt'): void
    {
        $video = $this->video($bytes);
        $path = $this->folder . '/' . $file;

        $result = $this->reader($platform)->extractMatroskaTracks($video, [0 => $path], $this->tool(...));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([['mkvextract', 'tracks', $video, '0:' . $path]], $this->ran);
        self::assertSame(['.', '..'], scandir($this->folder) === false ? [] : array_values(array_diff(scandir($this->folder), ['video.mkv'])), 'The index way left a file although mkvextract reads the track.');
        self::assertStringContainsString('with mkvextract over the whole file, because ' . $reason, $this->loggedLine());
    }

    private function assertVobSubIsWhatMkvextractWrote(int $id, HostPlatform $platform, string $idxFolder): void
    {
        $file = $this->folder . '/t' . $id . '.idx';

        $result = $this->reader($platform)->extractMatroskaTracks(self::FIXTURES . 'vobsub.mkv', [$id => $file], $this->tool(...));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([], $this->ran, 'mkvextract ran: ' . $this->loggedLine());
        self::assertSame(file_get_contents(self::FIXTURES . 't' . $id . '.sub'), file_get_contents($this->folder . '/t' . $id . '.sub'), 'The .sub file differs.');
        self::assertSame(file_get_contents($idxFolder . 't' . $id . '.idx'), file_get_contents($file), 'The .idx file differs.');
    }

    private function readByTheIndex(string $video, string $file = 'out.srt'): void
    {
        $result = $this->reader()->extractMatroskaTracks($video, [0 => $this->folder . '/' . $file], $this->tool(...));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([], $this->ran, 'mkvextract ran: ' . $this->loggedLine());
    }

    /** @return Result<null> */
    private function tool(CommandLine $command): Result
    {
        $argv = $command->argv();
        $argv[0] = basename($argv[0]);
        $this->ran[] = $argv;

        return Result::success();
    }

    private function reader(?HostPlatform $platform = null): EmbeddedSubtitleReader
    {
        return EmbeddedSubtitleReaderFactory::with(self::createStub(CommandRunner::class), $this->logger, $platform ?? HostPlatform::Linux);
    }

    private function video(string $bytes): string
    {
        $path = $this->folder . '/video.mkv';
        file_put_contents($path, $bytes);

        return $path;
    }

    private function loggedLine(): string
    {
        $lines = array_map(static fn(array $entry): string => is_string($entry['message']) ? $entry['message'] : implode(' ', $entry['message']), $this->logger->entries);

        return implode("\n", $lines);
    }
}
