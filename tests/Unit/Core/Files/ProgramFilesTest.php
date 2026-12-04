<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\ProgramFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A file is a program by its last extension, and a folder by its bundle extension or class id. */
final class ProgramFilesTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function programs(): iterable
    {
        yield 'a Windows program' => ['setup.exe'];
        yield 'a batch file in capitals' => ['RUN.CMD'];
        yield 'a batch file' => ['run.bat'];
        yield 'a PowerShell script' => ['profile.ps1'];
        yield 'a script host file' => ['x.vbs'];
        yield 'an HTML application' => ['x.hta'];
        yield 'a shortcut' => ['Film.lnk'];
        yield 'an installer' => ['x.msi'];
        yield 'a screen saver' => ['x.scr'];
        yield 'a shell script' => ['fix.sh'];
        yield 'a macOS Terminal command' => ['x.command'];
        yield 'a Linux launcher' => ['player.desktop'];
        yield 'a Python script' => ['tool.py'];
        yield 'a macOS app bundle' => ['Player.app'];
        yield 'a macOS installer package' => ['x.pkg'];
        yield 'an Automator workflow' => ['x.workflow'];
        yield 'a Windows app package' => ['x.msixbundle'];
        yield 'a compiled help file' => ['x.chm'];
        yield 'a troubleshooting pack' => ['x.diagcab'];
        yield 'a script component' => ['x.sct'];
        yield 'a saved search' => ['x.search-ms'];
        yield 'a settings shortcut' => ['x.settingcontent-ms'];
        yield 'an Excel add-in' => ['x.xll'];
        yield 'a program after a media extension' => ['Film.mkv.exe'];
        yield 'a trailing dot Windows drops' => ['run.cmd.'];
        yield 'trailing spaces Windows drops' => ['run.cmd  '];
        yield 'the data stream of a program' => ['run.cmd::$DATA'];
        yield 'a colon before the extension' => ['a:b.cmd'];
    }

    #[DataProvider('programs')]
    public function testAProgramIsOne(string $name): void
    {
        self::assertTrue(ProgramFiles::isProgram($name));
    }

    /** @return iterable<string, array{string}> */
    public static function files(): iterable
    {
        yield 'a video' => ['Film.mkv'];
        yield 'a subtitle' => ['Film.en.srt'];
        yield 'artwork' => ['poster.jpg'];
        yield 'a program extension inside the name' => ['The.exe.Files.2020.mkv'];
        yield 'a name that only ends like one' => ['Flash.mp4'];
        yield 'no extension' => ['README'];
        yield 'a hidden file' => ['.bashrc'];
        yield 'a stream of a video' => ['Film.mkv:Zone.Identifier'];
        yield 'nothing' => [''];
    }

    #[DataProvider('files')]
    public function testAnOrdinaryFileIsNotOne(string $name): void
    {
        self::assertFalse(ProgramFiles::isProgram($name));
    }

    public function testTheListIsLowerCaseAndHoldsEachExtensionOnce(): void
    {
        foreach (ProgramFiles::EXTENSIONS as $extension) {
            self::assertSame(strtolower($extension), $extension);
            self::assertStringNotContainsString('.', $extension);
        }
        self::assertSame(ProgramFiles::EXTENSIONS, array_values(array_unique(ProgramFiles::EXTENSIONS)));
    }

    /** @return iterable<string, array{string}> */
    public static function programFolders(): iterable
    {
        yield 'a macOS app bundle' => ['Player.app'];
        yield 'a bundle in capitals' => ['PLAYER.APP'];
        yield 'an installer package' => ['x.pkg'];
        yield 'a metapackage' => ['x.mpkg'];
        yield 'an Automator workflow' => ['x.workflow'];
        yield 'a preference pane' => ['x.prefPane'];
        yield 'a trailing dot Windows drops' => ['Player.app.'];
        yield 'a Windows class id folder' => ['x.{ED7BA470-8E54-465E-825C-99712043E01C}'];
        yield 'a class id in lower case' => ['x.{ed7ba470-8e54-465e-825c-99712043e01c}'];
    }

    #[DataProvider('programFolders')]
    public function testAProgramFolderIsOne(string $name): void
    {
        self::assertTrue(ProgramFiles::isProgramFolder($name));
    }

    /** @return iterable<string, array{string}> */
    public static function folders(): iterable
    {
        yield 'a season' => ['Season 1'];
        yield 'a film with its year' => ['Dune (2021)'];
        yield 'a dot inside the name' => ['Mr. Robot'];
        yield 'braces that hold no class id' => ['x.{2019}'];
        yield 'a short class id' => ['x.{ED7BA470-8E54-465E}'];
        yield 'a folder named like a video' => ['Movies.mkv'];
        yield 'nothing' => [''];
    }

    #[DataProvider('folders')]
    public function testAnOrdinaryFolderIsNotOne(string $name): void
    {
        self::assertFalse(ProgramFiles::isProgramFolder($name));
    }

    public function testEachReadingOfANameGivesItsExtension(): void
    {
        self::assertSame(['', 'mkv', 'mkv'], ProgramFiles::extensions('Film.MKV.'));
        self::assertSame(['identifier', 'identifier', 'mkv'], ProgramFiles::extensions('Film.mkv:Zone.Identifier'));
        self::assertSame(['', '', ''], ProgramFiles::extensions('README'));
    }

    public function testTheDesktopWindowRefusesTheSameFolders(): void
    {
        $source = file_get_contents(dirname(__DIR__, 4) . '/desktop/src/program_files.rs');
        self::assertIsString($source);
        preg_match('/pub const BUNDLE_EXTENSIONS: &\[&str\] = &\[(.*?)\];/s', $source, $list);
        $body = $list[1] ?? '';
        self::assertNotSame('', $body, 'program_files.rs declares its folder list as one BUNDLE_EXTENSIONS constant.');
        preg_match_all('/"([^"]+)"/', $body, $names);

        self::assertSame(ProgramFiles::BUNDLE_EXTENSIONS, $names[1]);
    }
}
