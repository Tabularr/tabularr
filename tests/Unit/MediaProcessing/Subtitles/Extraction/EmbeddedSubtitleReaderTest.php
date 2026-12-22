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
 */
final class EmbeddedSubtitleReaderTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string FIXTURES = __DIR__ . '/../../../../Fixtures/EmbeddedSubtitles/';

    private string $folder;

    private SpyLogger $logger;

    /** @var list<list<string>> */
    private array $ran = [];

    protected function setUp(): void
    {
        $this->folder = $this->createTemporaryDirectory('reader');
        $this->logger = new SpyLogger();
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
        $this->assertReadWhole(SubtitleMatroskaFixture::bytes(codecId: 'S_VOBSUB'), 'the index way does not write the S_VOBSUB codec of track 0');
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

    public function testATextTrackOnWindowsIsReadWhole(): void
    {
        $this->assertReadWhole(SubtitleMatroskaFixture::bytes(), 'mkvextract ends the lines of a text track differently on Windows', HostPlatform::Windows);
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

    private function assertReadWhole(string $bytes, string $reason, ?HostPlatform $platform = null): void
    {
        $video = $this->video($bytes);
        $file = $this->folder . '/out.srt';

        $result = $this->reader($platform)->extractMatroskaTracks($video, [0 => $file], $this->tool(...));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([['mkvextract', 'tracks', $video, '0:' . $file]], $this->ran);
        self::assertFileDoesNotExist($file, 'The index way wrote a file although mkvextract reads the track.');
        self::assertStringContainsString('with mkvextract over the whole file, because ' . $reason, $this->loggedLine());
    }

    private function readByTheIndex(string $video): void
    {
        $result = $this->reader()->extractMatroskaTracks($video, [0 => $this->folder . '/out.srt'], $this->tool(...));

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
