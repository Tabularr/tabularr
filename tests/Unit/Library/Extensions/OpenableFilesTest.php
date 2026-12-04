<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Extensions;

use App\Core\Files\ProgramFiles;
use App\Library\Extensions\FileTypeService;
use App\Library\Extensions\OpenableFiles;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The desktop opener opens a folder and a media, subtitle, image or text file, and nothing else. */
final class OpenableFilesTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function openable(): iterable
    {
        yield 'a video' => ['Film.mkv'];
        yield 'a video in capitals' => ['FILM.MKV'];
        yield 'audio' => ['Song.flac'];
        yield 'a subtitle' => ['Film.en.srt'];
        yield 'artwork' => ['poster.jpg'];
        yield 'an NFO' => ['movie.nfo'];
        yield 'a text file' => ['notes.txt'];
        yield 'a program extension inside the name' => ['The.exe.Files.2020.mkv'];
        yield 'a stream named like a video' => ['Film.mkv:x.mkv'];
    }

    #[DataProvider('openable')]
    public function testAListedTypeOpens(string $name): void
    {
        self::assertTrue(OpenableFiles::isOpenableFile($name));
    }

    /** @return iterable<string, array{string}> */
    public static function refused(): iterable
    {
        yield 'a Windows program' => ['setup.exe'];
        yield 'a batch file' => ['RUN.CMD'];
        yield 'a compiled help file' => ['x.chm'];
        yield 'a troubleshooting pack' => ['x.diagcab'];
        yield 'no extension' => ['README'];
        yield 'an extensionless program' => ['run'];
        yield 'a hidden file' => ['.bashrc'];
        yield 'a program after a media extension' => ['Film.mkv.exe'];
        yield 'a trailing dot Linux and macOS keep' => ['Film.mkv.'];
        yield 'trailing spaces Linux and macOS keep' => ['Film.mkv  '];
        yield 'the data stream of a program' => ['run.cmd::$DATA'];
        yield 'a program stream of a video' => ['Film.mkv:x.cmd'];
        yield 'a stream of a video' => ['Film.mkv:Zone.Identifier'];
        yield 'a web page' => ['page.html'];
        yield 'a vector image that can hold script' => ['x.svg'];
        yield 'a class id name' => ['x.{ED7BA470-8E54-465E-825C-99712043E01C}'];
        yield 'nothing' => [''];
    }

    #[DataProvider('refused')]
    public function testAnyOtherFileIsRefused(string $name): void
    {
        self::assertFalse(OpenableFiles::isOpenableFile($name));
    }

    public function testAnOrdinaryFolderOpensAndAProgramFolderDoesNot(): void
    {
        self::assertTrue(OpenableFiles::isOpenableFolder('Season 1'));
        self::assertTrue(OpenableFiles::isOpenableFolder(''));
        self::assertFalse(OpenableFiles::isOpenableFolder('Player.app'));
        self::assertFalse(OpenableFiles::isOpenableFolder('x.{ED7BA470-8E54-465E-825C-99712043E01C}'));
    }

    public function testTheListIsTheScannersMediaSubtitleImageAndTextTypes(): void
    {
        foreach (OpenableFiles::extensions() as $extension) {
            self::assertContains(FileTypeService::getCategory($extension), OpenableFiles::CATEGORIES, $extension);
        }
        foreach ([...FileTypeService::primaryMediaExtensions(), ...SubtitleFormat::EXTENSIONS, 'nfo', 'txt'] as $extension) {
            self::assertContains($extension, OpenableFiles::extensions());
        }
    }

    public function testNoOpenableTypeIsAProgram(): void
    {
        self::assertSame([], array_values(array_intersect(OpenableFiles::extensions(), ProgramFiles::EXTENSIONS)));
    }

    public function testTheDesktopWindowOpensTheSameTypes(): void
    {
        $source = file_get_contents(dirname(__DIR__, 4) . '/desktop/src/program_files.rs');
        self::assertIsString($source);
        preg_match('/pub const OPENABLE_EXTENSIONS: &\[&str\] = &\[(.*?)\];/s', $source, $list);
        $body = $list[1] ?? '';
        self::assertNotSame('', $body, 'program_files.rs declares its list as one OPENABLE_EXTENSIONS constant.');
        preg_match_all('/"([^"]+)"/', $body, $names);

        self::assertSame(OpenableFiles::extensions(), $names[1]);
    }
}
