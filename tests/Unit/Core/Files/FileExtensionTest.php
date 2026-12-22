<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\FileExtension;
use App\Core\Files\TempDirectoryNames;
use App\Core\Files\TrashDirectoryNames;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A file's extension as its format is named: the one before the ending a waiting name or a trashed
 * name adds, and the last one of any other name.
 */
#[CoversClass(FileExtension::class)]
final class FileExtensionTest extends TestCase
{
    /** @return iterable<string, array{string, string, string}> */
    public static function names(): iterable
    {
        yield 'a library file' => ['/media/Movies/Dune (2021)/Dune (2021).mkv', 'mkv', '/media/Movies/Dune (2021)/Dune (2021).mkv'];
        yield 'an extension in capitals keeps them' => ['Dune (2021).MKV', 'MKV', 'Dune (2021).MKV'];
        yield 'a staged output' => ['/media/Movies/Dune (2021)/.tmp/.Dune (2021).a1b2c3d4.en.srt' . TempDirectoryNames::WAITING_ENDING, 'srt', '/media/Movies/Dune (2021)/.tmp/.Dune (2021).a1b2c3d4.en.srt'];
        yield 'a staged copy to another disk' => ['.Dune (2021).mkv.a1b2c3d4' . TempDirectoryNames::WAITING_ENDING, 'a1b2c3d4', '.Dune (2021).mkv.a1b2c3d4'];
        yield 'a trash copy' => ['/media/.trash/Movies/Dune (2021).en.ASS' . TrashDirectoryNames::SUFFIX, 'ASS', '/media/.trash/Movies/Dune (2021).en.ASS'];
        yield 'a trash copy of a file that waited' => ['.Dune.a1b2c3d4.mkv' . TempDirectoryNames::WAITING_ENDING . TrashDirectoryNames::SUFFIX, 'mkv', '.Dune.a1b2c3d4.mkv'];
        yield 'a Windows path' => ['C:\\Media\\.tmp\\.Dune.a1b2c3d4.mp4' . TempDirectoryNames::WAITING_ENDING, 'mp4', 'C:\\Media\\.tmp\\.Dune.a1b2c3d4.mp4'];
        yield 'a name with no extension' => ['README', '', 'README'];
        yield 'a trashed name with no extension' => ['README' . TrashDirectoryNames::SUFFIX, '', 'README'];
        yield 'a folder with a dot above a file with none' => ['/media/Mr. Robot/README', '', '/media/Mr. Robot/README'];
        yield 'a waiting name with several dots' => ['/media/Mr. Robot (2015)/.tmp/.Mr. Robot - S01E01 - eps1.0_hellofriend.mov.a1b2c3d4.en.forced.srt' . TempDirectoryNames::WAITING_ENDING, 'srt', '/media/Mr. Robot (2015)/.tmp/.Mr. Robot - S01E01 - eps1.0_hellofriend.mov.a1b2c3d4.en.forced.srt'];
        yield 'a trash copy of a waiting file, the endings the other way round' => ['.Dune.a1b2c3d4.mkv' . TrashDirectoryNames::SUFFIX . TempDirectoryNames::WAITING_ENDING, 'mkv', '.Dune.a1b2c3d4.mkv'];
        // Tabularr writes its endings in lower case, so an ending in capitals is the file's own extension.
        yield 'an ending in capitals is the extension' => ['Dune.mkv.TRASHED', 'TRASHED', 'Dune.mkv.TRASHED'];
        // A name that is only an ending names no format, whatever the folder above it is named.
        yield 'a name that is only the waiting ending' => ['/media/Show.S01/' . TempDirectoryNames::WAITING_ENDING, '', '/media/Show.S01/'];
        yield 'a name that is only the trash ending' => ['/media/.trash/Movies.old/' . TrashDirectoryNames::SUFFIX, '', '/media/.trash/Movies.old/'];
        yield 'a Windows name that is only the trash ending' => ['C:\\Media\\Movies.old\\' . TrashDirectoryNames::SUFFIX, '', 'C:\\Media\\Movies.old\\'];
    }

    #[DataProvider('names')]
    public function testTheExtensionIsTheOneTheFormatIsNamedBy(string $path, string $extension, string $realName): void
    {
        self::assertSame($extension, FileExtension::of($path));
        self::assertSame($realName, FileExtension::realName($path));
    }
}
