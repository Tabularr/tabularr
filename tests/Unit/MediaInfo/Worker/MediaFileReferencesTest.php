<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo\Worker;

use App\Core\Platform\HostPlatform;
use App\MediaInfo\Worker\MediaFileReferences;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FailsReads;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The files mediainfo follows names in were measured on mediainfo 26.05 and 26.10, and each kind
 * has a row here, beside the files it was measured to leave alone.
 */
final class MediaFileReferencesTest extends TestCase
{
    use FailsReads;
    use CreatesTemporaryDirectories;

    private const string KEY = "\x06\x0E\x2B\x34\x02\x05\x01\x01\x0D\x01\x02\x01\x01\x02\x04\x00";

    /** A key with a value of four bytes, and the key after it. */
    private const string MXF = self::KEY . "\x04abcd" . self::KEY;

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = $this->createTemporaryDirectory('media-file-references');
    }

    /** @return iterable<string, array{string, string}> */
    public static function filesThatNameOthers(): iterable
    {
        $manifest = '<MPD xmlns="urn:mpeg:dash:schema:mpd:2011"><Period/></MPD>';
        yield 'a playlist' => ['a.mkv', "#EXTM3U\n#EXTINF:10,\nsegment.ts\n"];
        yield 'a playlist after a byte order mark and a space' => ['a.mkv', "\xEF\xBB\xBF \r\n#EXTM3U\nsegment.ts\n"];
        yield 'a manifest' => ['a.mkv', '<?xml version="1.0"?>' . "\n" . $manifest];
        yield 'a manifest after a comment longer than the head' => ['a.mkv', '<!--' . str_repeat('x', 70000) . '-->' . $manifest];
        yield 'a manifest after a doctype' => ['a.mkv', '<!DOCTYPE tt>' . $manifest];
        yield 'a manifest in UTF-16' => ['a.mkv', "\xFF\xFE" . mb_convert_encoding($manifest, 'UTF-16LE')];
        yield 'a manifest with a prefix on its root' => ['a.mkv', '<x:MPD xmlns:x="urn:mpeg:dash:schema:mpd:2011"/>'];
        yield 'an XML comment alone' => ['a.mkv', '<!-- no element'];
        yield 'an edit list' => ['a.mkv', "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" . str_repeat("\0", 512)];
        yield 'a movie whose media is in another file' => ['a.mov', self::movie(self::reference('alis', 0))];
        yield 'a movie with one reference outside it' => ['a.mov', self::movie(self::reference('url ', 1) . self::reference('alis', 0))];
        yield 'a movie whose second track is in another file' => ['a.mov', self::movie(self::reference('url ', 1), self::reference('alis', 0))];
        yield 'a movie with a compressed header' => ['a.mov', self::box('ftyp', 'qt  ') . self::box('moov', self::box('cmov', 'x'))];
        yield 'a movie header behind too many boxes' => ['a.mov', str_repeat(self::box('free', ''), 5000) . self::box('moov', '')];
        yield 'an MXF file' => ['a.mxf', self::MXF . str_repeat("\0", 64)];
        yield 'an MXF key deep in a file that begins as nothing' => ['a.mkv', str_repeat("\0", 2_000_000) . self::MXF];
        yield 'an MXF key across two chunks' => ['a.mkv', str_repeat("\0", 1_048_576 - 2) . self::MXF];
        yield 'one MXF key that nothing follows' => ['a.mkv', str_repeat("\0", 5000) . self::KEY . "\x04abcd" . str_repeat("\0", 5000)];
        yield 'one MXF key that ends the file' => ['a.mkv', str_repeat("\0", 5000) . self::KEY];
        yield 'two MXF keys that do not follow each other' => ['a.mkv', self::KEY . str_repeat("\0", 5000) . self::KEY];
        yield 'an MXF key with a value of a length in three bytes' => ['a.mkv', 'x' . self::KEY . "\x83\0\x10\0" . str_repeat("\0", 4096) . self::KEY];
        yield 'an MXF key behind an ASF header alone' => ['a.wmv', "\x30\x26\xB2\x75\x8E\x66\xCF\x11\xA6\xD9\x00\xAA\x00\x62\xCE\x6C" . str_repeat("\0", 100) . self::MXF];
        yield 'an MXF key behind one Ogg page' => ['a.ogg', self::oggPage() . str_repeat("\0", 100) . self::MXF];

        yield 'an MXF key behind the first bytes of a Matroska file' => ['a.mkv', "\x1A\x45\xDF\xA3" . str_repeat("\0", 1000) . self::MXF];
        yield 'an MXF key behind a header of another document type' => ['a.mkv', self::ebml('matrxska') . str_repeat("\0", 1000) . self::MXF];
        yield 'an MXF key in a WAV named as Matroska' => ['a.mkv', "RIFF\0\0\0\0WAVE" . str_repeat("\0", 1000) . self::MXF];
        yield 'an MXF key behind a FLAC marker alone' => ['a.flac', 'fLaC' . str_repeat("\0", 1000) . self::MXF];
        yield 'an MXF key behind an empty FLAC header' => ['a.flac', "fLaC\0\0\0\x22" . str_repeat("\0", 1000) . self::MXF];
        yield 'an MXF key behind too few frames' => ['a.mp3', str_repeat(self::frame(), 2) . str_repeat("\0", 5000) . self::MXF];
        yield 'an MXF key behind a tag too large to read past' => ['a.mp3', "ID3\x04\0\0\x00\x50\0\0" . str_repeat("\0", 1_310_720) . str_repeat(self::frame(), 12) . self::MXF];
        yield 'an MXF key behind packets without a program list' => ['a.ts', str_repeat(self::packet("\x1F\xFF"), 20) . self::MXF];
        yield 'an MXF key behind a box that has no size' => ['a.mp4', "\0\0\0\x04ftypisom" . str_repeat("\0", 1000) . self::MXF];
        yield 'an MXF key behind a box no movie begins with' => ['a.mp4', self::box('abcd', 'x') . str_repeat("\0", 1000) . self::MXF];
    }

    #[DataProvider('filesThatNameOthers')]
    public function testAFileThatNamesOtherFilesHasAReason(string $name, string $bytes): void
    {
        self::assertNotNull(MediaFileReferences::reason($this->file($name, $bytes)));
    }

    /** @return iterable<string, array{string, string}> */
    public static function filesMediaInfoMayRead(): iterable
    {
        $after = str_repeat("\0", 1000) . self::MXF;
        yield 'an empty file' => ['a.mkv', ''];
        yield 'a short file' => ['a.mkv', 'abc'];
        yield 'a subtitle' => ['a.srt', "1\n00:00:01,000 --> 00:00:02,000\nHello\n"];
        yield 'a subtitle in XML' => ['a.ttml', '<?xml version="1.0"?><!-- c --><tt xmlns="http://www.w3.org/ns/ttml"/>'];
        yield 'a subtitle in XML with a prefix' => ['a.ttml', '<tt:tt xmlns:tt="http://www.w3.org/ns/ttml"/>'];
        yield 'a SAMI subtitle' => ['a.smi', '<SAMI><BODY></BODY></SAMI>'];
        yield 'a movie that holds its own media' => ['a.mp4', self::movie(self::reference('url ', 1)) . $after];
        yield 'a movie whose header comes last' => ['a.mp4', self::box('ftyp', 'isom') . self::box('mdat', str_repeat('x', 90000)) . self::box('moov', '') . $after];
        yield 'a Matroska file' => ['a.mp4', self::ebml('matroska') . $after];
        yield 'a WebM file' => ['a.webm', self::ebml('webm') . $after];
        yield 'an AVI file' => ['a.avi', "RIFF\0\0\0\0AVI " . $after];
        yield 'a WAV file' => ['a.wav', "RIFF\0\0\0\0WAVE" . $after];
        yield 'an AIFF file' => ['a.aiff', "FORM\0\0\0\0AIFF" . $after];
        yield 'a FLAC file' => ['a.flac', "fLaC\0\0\0\x22\x10\0\x10\0" . "\0\0\0\0\0\0" . "\x0A\xC4\x42\xF0" . $after];
        yield 'an MP3 file' => ['a.mp3', str_repeat(self::frame(), 8) . $after];
        yield 'an MP3 file after its tag' => ['a.mp3', "ID3\x04\0\0\0\0\x07\x68" . str_repeat("\0", 1000) . str_repeat(self::frame(), 8) . $after];
        yield 'a transport stream' => ['a.ts', self::packet("\x40\x00") . str_repeat(self::packet("\x1F\xFF"), 15) . $after];
        yield 'a movie whose first box is 60 bytes' => ['a.mp4', self::box('ftyp', str_repeat('isom', 13)) . self::box('moov', '') . $after];
        yield 'a Windows Media file' => ['a.wmv', "\x30\x26\xB2\x75\x8E\x66\xCF\x11\xA6\xD9\x00\xAA\x00\x62\xCE\x6C" . pack('PV', 500, 3) . "\x01\x02" . $after];
        yield 'an Ogg file' => ['a.opus', self::oggPage() . self::oggPage() . $after];
        yield 'a Blu-ray transport stream' => ['a.m2ts', self::bluRay("\x40\x00") . str_repeat(self::bluRay("\x1F\xFF"), 15) . $after];
        yield 'an MXF key past where mediainfo looks' => ['a.mkv', str_repeat("\0", MediaFileReferences::MXF_SEARCH_BYTES) . self::MXF];
    }

    #[DataProvider('filesMediaInfoMayRead')]
    public function testAFileThatIsTheWholeOfItselfHasNone(string $name, string $bytes): void
    {
        self::assertNull(MediaFileReferences::reason($this->file($name, $bytes)));
    }

    public function testAnMxfKeyAtTheEndOfWhereMediaInfoLooksHasAReason(): void
    {
        foreach ([16, 4, 1] as $before) {
            $file = $this->file('a.mkv', str_repeat("\0", MediaFileReferences::MXF_SEARCH_BYTES - $before) . self::KEY);

            self::assertNotNull(MediaFileReferences::reason($file), $before . ' bytes before the end');
        }
    }

    public function testAFileThatCannotBeOpenedHasNone(): void
    {
        self::assertNull(MediaFileReferences::reason($this->directory . '/missing.mkv'));
    }

    public function testOnlyWindowsIsAsked(): void
    {
        $file = $this->file('a.mkv', "#EXTM3U\nsegment.ts\n");

        self::assertNotNull(MediaFileReferences::reasonOn(HostPlatform::Windows, $file));
        self::assertNull(MediaFileReferences::reasonOn(HostPlatform::Linux, $file));
        self::assertNull(MediaFileReferences::reasonOn(HostPlatform::MacOs, $file));
    }

    private function file(string $name, string $bytes): string
    {
        $path = $this->directory . '/' . $name;
        file_put_contents($path, $bytes);

        return $path;
    }

    private static function box(string $type, string $data): string
    {
        return pack('N', strlen($data) + 8) . $type . $data;
    }

    private static function reference(string $type, int $flags): string
    {
        return self::box($type, pack('N', $flags) . 'name');
    }

    /** A movie with a track for each list of data references. */
    private static function movie(string ...$referenceLists): string
    {
        $tracks = '';
        foreach ($referenceLists as $references) {
            $list = self::box('dref', pack('NN', 0, 1) . $references);
            $tracks .= self::box('trak', self::box('tkhd', 'x') . self::box('mdia', self::box('minf', self::box('dinf', $list))));
        }

        return self::box('ftyp', 'qt  ') . self::box('moov', self::box('mvhd', 'x') . $tracks);
    }

    private static function ebml(string $documentType): string
    {
        $field = "\x42\x86\x81\x01" . "\x42\x82" . pack('C', 0x80 | strlen($documentType)) . $documentType;

        return "\x1A\x45\xDF\xA3" . pack('C', 0x80 | strlen($field)) . $field;
    }

    /** One MPEG-1 layer III frame of 128 kbit/s at 44.1 kHz. */
    private static function frame(): string
    {
        return str_pad("\xFF\xFB\x90\x64", 417, "\0");
    }

    private static function bluRay(string $identifier): string
    {
        return "\0\0\0\0" . self::packet($identifier);
    }

    private static function oggPage(): string
    {
        return "OggS\0\x02" . str_repeat("\0", 20) . "\x02\x03\x04" . 'abcdefg';
    }

    private static function packet(string $identifier): string
    {
        return str_pad('G' . $identifier . "\x10", 188, "\xFF");
    }

    /** What a file names is not known while it cannot be read, so mediainfo is not given it. */
    public function testAFileWhoseReadFailsIsRefused(): void
    {
        $path = $this->directory . '/locked.mkv';
        $this->failReads($path);

        $reason = MediaFileReferences::reason($path);
        $this->letReadsThrough();

        self::assertStringStartsWith('It could not be read: Read of ', (string) $reason);
    }
}
