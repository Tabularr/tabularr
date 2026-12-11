<?php

declare(strict_types=1);

namespace Tests\Unit\Config;

use App\Config\LibraryPathOverlap;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The refusal of a library path that overlaps another says which path holds which, in the Add
 * Library Path dialog's words and in the words of a save of every library.
 */
final class LibraryPathOverlapTest extends TestCase
{
    /** @return iterable<string, array{string, string, string}> */
    public static function relations(): iterable
    {
        yield 'inside' => ['S:/Media/Foreign Shows/Extras', 'S:/Media/Foreign Shows', 'This path is inside "S:\Media\Foreign Shows", which is already a library path, and one library path cannot hold another.'];
        yield 'holds' => ['S:/Media', 'S:/Media/Foreign Shows', 'This path holds "S:\Media\Foreign Shows", which is already a library path, and one library path cannot hold another.'];
        yield 'the same folder' => ['/media/old', '/media/old', 'This path is already a library path, and one folder can be a library path only once.'];
        yield 'a case apart' => ['/media/Old', '/media/old', 'This path differs only by case from "/media/old", which is already a library path, and Tabularr reads two paths that differ only by case as one folder.'];
        yield 'inside by another case' => ['/media/OLD/child', '/media/old', 'This path is inside "/media/old", which is already a library path, and one library path cannot hold another.'];
    }

    #[DataProvider('relations')]
    public function testTheDialogSaysWhichPathHoldsWhich(string $path, string $other, string $expected): void
    {
        self::assertSame($expected, LibraryPathOverlap::refusal($path, $other)->text());
    }

    public function testASaveOfEveryLibraryNamesBothPathsAndTheirLibraries(): void
    {
        self::assertSame(
            'The path "/media/films/4K" of the library "Films" is inside "/media/films", which is already a path of the library "Movies", and one library path cannot hold another.',
            LibraryPathOverlap::refusal('/media/films/4K', '/media/films', 'Films', 'Movies')->text(),
        );
        self::assertSame(
            'The path "/media/films" of the library "Films" is already a path of the library "Movies", and one folder can be a library path only once.',
            LibraryPathOverlap::refusal('/media/films', '/media/films', 'Films', 'Movies')->text(),
        );
    }

    /** The answer spells each path itself, as the Libraries page shows it. */
    public function testTheAnswerSpellsEachPath(): void
    {
        self::assertSame(
            'The path "Z:\Shows\Anime" of the library "Anime" is inside "Z:\Shows", which is already a path of the library "Shows", and one library path cannot hold another.',
            LibraryPathOverlap::refusal('/srv/media/Shows/Anime', '/srv/media/Shows', 'Anime', 'Shows')
                ->spelled(static fn(string $path): string => str_replace(['/srv/media', '/'], ['Z:', '\\'], $path)),
        );
    }
}
