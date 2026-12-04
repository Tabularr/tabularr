<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Process\DesktopFileTypes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** On Linux the opener opens video, audio, image, plain text, subtitle and folder types, and nothing else. */
final class DesktopFileTypesTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function openable(): iterable
    {
        yield 'Matroska' => ['video/x-matroska'];
        yield 'a transport stream' => ['video/mp2t'];
        yield 'FLAC' => ['audio/flac'];
        yield 'an ASX playlist' => ['audio/x-ms-asx'];
        yield 'JPEG' => ['image/jpeg'];
        yield 'plain text' => ['text/plain'];
        yield 'an NFO' => ['text/x-nfo'];
        yield 'a log' => ['text/x-log'];
        yield 'SubRip' => ['application/x-subrip'];
        yield 'SubStation Alpha' => ['text/x-ssa'];
        yield 'WebVTT' => ['text/vtt'];
        yield 'MicroDVD' => ['text/x-microdvd'];
        yield 'LRC lyrics, as shared-mime-info 2.5 types a .lrc' => ['text/x-lrc'];
        yield 'RealMedia' => ['application/vnd.rn-realmedia'];
        yield 'ASF' => ['application/vnd.ms-asf'];
        yield 'Ogg' => ['application/ogg'];
        yield 'a folder' => ['inode/directory'];
        yield 'capitals' => ['Video/X-Matroska'];
    }

    #[DataProvider('openable')]
    public function testAListedTypeOpens(string $type): void
    {
        self::assertTrue(DesktopFileTypes::opens($type));
    }

    /** @return iterable<string, array{?string}> */
    public static function refused(): iterable
    {
        yield 'a web page' => ['text/html'];
        yield 'XHTML' => ['application/xhtml+xml'];
        yield 'XML' => ['application/xml'];
        yield 'XML as text' => ['text/xml'];
        yield 'SVG' => ['image/svg+xml'];
        yield 'compressed SVG' => ['image/svg+xml-compressed'];
        yield 'EPS' => ['image/x-eps'];
        yield 'SMIL, the type a SAMI subtitle gets' => ['application/smil+xml'];
        yield 'a Qt translation, the type a .ts gets by name' => ['text/vnd.trolltech.linguist'];
        yield 'a program' => ['application/x-executable'];
        yield 'a shared library' => ['application/x-sharedlib'];
        yield 'a shell script' => ['application/x-shellscript'];
        yield 'a desktop entry' => ['application/x-desktop'];
        yield 'a Windows program' => ['application/x-ms-dos-executable'];
        yield 'unknown bytes' => ['application/octet-stream'];
        yield 'an empty file' => ['application/x-zerosize'];
        yield 'a PDF' => ['application/pdf'];
        yield 'a family with no subtype' => ['video/'];
        yield 'a bare family name' => ['image'];
        yield 'nothing' => [''];
        yield 'no answer' => [null];
    }

    #[DataProvider('refused')]
    public function testAnyOtherTypeIsRefused(?string $type): void
    {
        self::assertFalse(DesktopFileTypes::opens($type));
    }

    /** @return iterable<string, array{?string, bool}> */
    public static function recognition(): iterable
    {
        yield 'unknown bytes, as GIO and mimetype give a PGS .sup' => ['application/octet-stream', true];
        yield 'no answer, where no lookup could be asked' => [null, false];
        yield 'capitals' => ['Application/Octet-Stream', true];
        yield 'a web page' => ['text/html', false];
        yield 'SAMI' => ['application/x-sami', false];
        yield 'SMIL, the type a SAMI subtitle gets' => ['application/smil+xml', false];
        yield 'TTML and DFXP' => ['application/xml', false];
        yield 'an empty file' => ['application/x-zerosize', false];
        yield 'Matroska' => ['video/x-matroska', false];
    }

    /** A file the desktop types as unknown bytes goes to the picker, and no listed or refused type does. */
    #[DataProvider('recognition')]
    public function testOnlyUnknownBytesIsUnrecognized(?string $type, bool $unrecognized): void
    {
        self::assertSame($unrecognized, DesktopFileTypes::unrecognized($type));
    }

    public function testNoScriptableTypeIsListed(): void
    {
        self::assertSame([], array_values(array_intersect(DesktopFileTypes::SCRIPTABLE, DesktopFileTypes::TYPES)));
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function mirroredLists(): iterable
    {
        yield 'families' => ['OPENABLE_TYPE_FAMILIES', DesktopFileTypes::FAMILIES];
        yield 'scriptable images' => ['SCRIPTABLE_TYPES', DesktopFileTypes::SCRIPTABLE];
        yield 'other types' => ['OPENABLE_TYPES', DesktopFileTypes::TYPES];
        yield 'unrecognized types' => ['UNRECOGNIZED_TYPES', DesktopFileTypes::UNRECOGNIZED];
    }

    /** @param list<string> $expected */
    #[DataProvider('mirroredLists')]
    public function testTheDesktopWindowOpensTheSameTypes(string $constant, array $expected): void
    {
        $source = file_get_contents(dirname(__DIR__, 4) . '/desktop/src/program_files.rs');
        self::assertIsString($source);
        preg_match('/pub const ' . $constant . ': &\[&str\] = &\[(.*?)\];/s', $source, $list);
        $body = $list[1] ?? '';
        self::assertNotSame('', $body, 'program_files.rs declares ' . $constant . ' as one constant.');
        preg_match_all('/"([^"]+)"/', $body, $names);

        self::assertSame($expected, $names[1]);
    }
}
