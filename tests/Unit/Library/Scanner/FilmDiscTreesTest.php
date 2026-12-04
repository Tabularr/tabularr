<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Config\Model\MediaKind;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Scanner\FilmDiscTrees;
use App\Library\Scanner\FilmFileRoleParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FilmDiscTreesTest extends TestCase
{
    private const string TITLE = '/media/Movies/The Kid (1921)';

    /** @return iterable<string, array{string, bool}> */
    public static function moviePaths(): iterable
    {
        yield 'a Blu-ray clip' => ['BDMV/STREAM/00800.m2ts', true];
        yield 'a Blu-ray playlist' => ['BDMV/PLAYLIST/00800.mpls', true];
        yield 'a DVD title set' => ['VIDEO_TS/VTS_01_1.VOB', true];
        yield 'a lowercased disc folder' => ['bdmv/STREAM/00800.m2ts', true];
        yield 'the feature' => ['The Kid (1921).mkv', false];
        yield 'a whole-disc image' => ['The Kid (1921).iso', false];
        yield 'a trailer' => ['Trailers/Teaser.mkv', false];
    }

    #[DataProvider('moviePaths')]
    public function testAMovieFileIsADiscFileOnlyInsideADiscFolder(string $belowTitle, bool $expected): void
    {
        self::assertSame($expected, $this->trees(MediaKind::Movie)->holds(self::TITLE . '/' . $belowTitle, self::TITLE));
    }

    public function testADiscFolderOutsideAMovieLibraryIsNotAFilmsDisc(): void
    {
        $path = '/media/TV/Show/Season 01/BDMV/STREAM/00001.m2ts';

        self::assertFalse($this->trees(MediaKind::Series)->holds($path, '/media/TV/Show'));
        self::assertFalse($this->trees(null)->holds($path, '/media/TV/Show'));
    }

    public function testAPathWithNoTitleIsNeverADiscFile(): void
    {
        self::assertFalse($this->trees(MediaKind::Movie)->holds('/elsewhere/BDMV/STREAM/00800.m2ts', ''));
    }

    private function trees(?MediaKind $kind): FilmDiscTrees
    {
        $classifier = self::createStub(MediaTypeClassifier::class);
        $classifier->method('getMediaKind')->willReturn($kind);

        return new FilmDiscTrees($classifier, new FilmFileRoleParser());
    }
}
