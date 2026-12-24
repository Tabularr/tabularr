<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Dvd;

use App\Core\Process\CommandRunner;
use App\MediaProcessing\Subtitles\Dvd\DvdFolder;
use App\MediaProcessing\Subtitles\Dvd\DvdSubtitles;
use App\MediaProcessing\Subtitles\Dvd\DvdSubtitleStream;
use App\MediaProcessing\Subtitles\Ocr\VobSubReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Subtitles\DvdFiles;
use Tests\Support\Subtitles\EmbeddedSubtitleReaderFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The VobSub tracks of a VOB file read with the IFO file beside it, from the names of the two files to
 * the picture the OCR task draws, and the reason given where the IFO file is missing or not the VOB's.
 */
final class DvdFolderTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const int SECOND = 90_000;

    /** A picture 2 pixels wide and 2 high whose pixels are all the first color. */
    private const string PICTURE = "\x00\x1E\x00\x06\x88\x88\x00\x00\x00\x06\x03\x00\x00\x04\x00\x0F\x05\x00\x00\x01\x00\x00\x01\x06\x00\x04\x00\x05\x01\xFF";

    private string $folder;

    protected function setUp(): void
    {
        $this->folder = $this->createTemporaryDirectory('dvd');
    }

    public function testAVobBesideItsIfoGivesItsTracks(): void
    {
        $this->write();

        self::assertSame(['', ['en', 'fr']], $this->read('VTS_01_1.VOB'));
    }

    /** A DVD copied by some programs has names in small letters. */
    public function testNamesInSmallLettersAreFound(): void
    {
        file_put_contents($this->folder . '/vts_01_0.ifo', self::ifo());
        file_put_contents($this->folder . '/vts_01_1.vob', self::vob());

        self::assertSame(['', ['en', 'fr']], $this->read('vts_01_1.vob'));
    }

    /** The second VOB of a long title starts partway through the title set, where its first unit says. */
    public function testALaterVobOfTheTitleSetIsFoundByItsPlace(): void
    {
        $this->write();
        file_put_contents($this->folder . '/VTS_01_2.VOB', substr(self::vob(), 4 * 2048));

        self::assertSame(['', ['fr']], $this->read('VTS_01_2.VOB'), 'The English picture is in the first part alone.');
    }

    /** @return iterable<string, array{string, ?string, string, string}> */
    public static function gaps(): iterable
    {
        $kept = 'A DVD keeps the language and the colors of its subtitles in ';
        yield 'no IFO file' => ['VTS_01_1.VOB', null, self::vob(), $kept . 'its IFO file, and VTS_01_0.IFO is not beside the VOB file.'];
        yield 'a damaged IFO file' => ['VTS_01_1.VOB', 'garbage', self::vob(), $kept . 'its IFO file, but VTS_01_0.IFO beside the VOB file is damaged or cannot be read.'];
        yield 'the IFO file of another disc' => ['VTS_01_1.VOB', self::ifo([0, 3, 9]), self::vob(), $kept . 'its IFO file, but VTS_01_0.IFO beside the VOB file belongs to another VOB file.'];
        yield 'a VOB file written again with no navigation packs' => ['VTS_01_1.VOB', self::ifo(), DvdFiles::video(), $kept . 'its IFO file, but VTS_01_0.IFO beside the VOB file belongs to another VOB file.'];
        yield 'an empty VOB file' => ['VTS_01_1.VOB', self::ifo(), '', $kept . 'its IFO file, but VTS_01_0.IFO beside the VOB file belongs to another VOB file.'];
        yield 'an IFO file with no subtitle' => ['VTS_01_1.VOB', DvdFiles::ifo([], [['streams' => [], 'cells' => [[0, 6]]]], [0, 4]), self::vob(), $kept . 'its IFO file, but VTS_01_0.IFO lists no subtitles for this VOB file.'];
        yield 'a VOB file with a name of its own' => ['Movie.vob', self::ifo(), self::vob(), $kept . 'an IFO file beside the VOB file, such as VTS_01_0.IFO for VTS_01_1.VOB, and no such file is beside this one.'];
        yield 'the menus of a title set' => ['VTS_01_0.VOB', self::ifo(), self::vob(), "This VOB file holds the menus of a DVD, so its pictures are marks on the menus' buttons and not subtitles."];
        yield 'the menus of the disc' => ['VIDEO_TS.VOB', self::ifo(), self::vob(), "This VOB file holds the menus of a DVD, so its pictures are marks on the menus' buttons and not subtitles."];
    }

    #[DataProvider('gaps')]
    public function testTheGapNamesWhatIsMissing(string $name, ?string $ifo, string $vob, string $gap): void
    {
        if ($ifo !== null) {
            file_put_contents($this->folder . '/VTS_01_0.IFO', $ifo);
        }
        file_put_contents($this->folder . '/' . $name, $vob);

        self::assertSame([$gap, []], $this->read($name));
    }

    /**
     * The files written for a track hold its pictures with the IFO's colors, and the times count from
     * the start of the video and go on where the clock of the VOB is set anew for another title.
     */
    public function testTheTracksAreWrittenWithTheirColorsAndTimes(): void
    {
        $this->write();
        $dvd = (new DvdFolder())->subtitlesOf($this->folder . '/VTS_01_1.VOB');
        $tracks = array_map(fn(DvdSubtitleStream $stream): array => ['stream' => $stream, 'file' => $this->folder . '/' . $stream->language . '.idx'], $dvd->streams);

        $written = EmbeddedSubtitleReaderFactory::with(self::createStub(CommandRunner::class), new SpyLogger())->extractDvdTracks($this->folder . '/VTS_01_1.VOB', $tracks);

        self::assertTrue($written->isSuccess(), $written->getMessage());
        self::assertSame(['timestamp: 00:00:00:500, filepos: 000000000'], self::timestamps($this->folder . '/en.idx'));
        self::assertSame(['timestamp: 00:00:01:250, filepos: 000000000'], self::timestamps($this->folder . '/fr.idx'));
        $cues = (new VobSubReader())->read((string) file_get_contents($this->folder . '/en.idx'), (string) file_get_contents($this->folder . '/en.sub'));
        self::assertIsArray($cues);
        self::assertCount(1, $cues);
        self::assertSame([500, 2, 2], [$cues[0]->startMs, $cues[0]->width, $cues[0]->height]);
        self::assertGreaterThan(150, ord($cues[0]->gray()[0]), 'The first color of the IFO is a bright yellow.');
    }

    /** A VOB that cannot be read leaves no file behind. */
    public function testAVobThatIsGoneIsAFailure(): void
    {
        $stream = new DvdSubtitleStream(0x20, 'en', array_fill(0, 16, 0), 576);

        $written = EmbeddedSubtitleReaderFactory::with(self::createStub(CommandRunner::class), new SpyLogger())->extractDvdTracks($this->folder . '/gone.vob', [['stream' => $stream, 'file' => $this->folder . '/en.idx']]);

        self::assertTrue($written->isFailure());
        self::assertSame([], glob($this->folder . '/*'));
    }

    private function write(): void
    {
        file_put_contents($this->folder . '/VTS_01_0.IFO', self::ifo());
        file_put_contents($this->folder . '/VTS_01_1.VOB', self::vob());
    }

    /** @return array{string, list<string>} the gap and the languages read */
    private function read(string $name): array
    {
        $dvd = (new DvdFolder())->subtitlesOf($this->folder . '/' . $name);
        self::assertInstanceOf(DvdSubtitles::class, $dvd);

        return [$dvd->gap, array_map(static fn(DvdSubtitleStream $stream): string => $stream->language, $dvd->streams)];
    }

    /** @return list<string> */
    private static function timestamps(string $idx): array
    {
        return array_values(array_filter(explode("\n", (string) file_get_contents($idx)), static fn(string $line): bool => str_starts_with($line, 'timestamp:')));
    }

    /** @param list<int> $units */
    private static function ifo(array $units = [0, 4]): string
    {
        // The third subtitle is one the disc lists and this VOB holds no picture of.
        return DvdFiles::ifo(['en', 'fr', 'de'], [['streams' => [[0, 0, 0, 0], [0, 1, 1, 0], [0, 2, 2, 0]], 'cells' => [[0, 6]]]], $units);
    }

    /** Two titles of a second, the second with a clock of its own, an English picture in the first and a French one in the second. */
    private static function vob(): string
    {
        $start = intdiv(self::SECOND, 2);

        return DvdFiles::navigation(0, $start, $start + self::SECOND)
            . DvdFiles::video()
            . DvdFiles::subtitle(0x20, $start + intdiv(self::SECOND, 2), self::PICTURE)
            . DvdFiles::video()
            . DvdFiles::navigation(4, $start, $start + self::SECOND)
            . DvdFiles::subtitle(0x21, $start + intdiv(self::SECOND, 4), self::PICTURE)
            . DvdFiles::video();
    }
}
