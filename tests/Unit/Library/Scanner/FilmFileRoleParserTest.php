<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Library\Scanner\FilmFileRole;
use App\Library\Scanner\FilmFileRoleParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FilmFileRoleParserTest extends TestCase
{
    private const string TITLE = '/media/Movies/Metropolis (1927)';

    #[DataProvider('roleProvider')]
    public function testRole(string $belowTitle, FilmFileRole $role): void
    {
        self::assertSame($role, (new FilmFileRoleParser())->parse(self::TITLE . '/' . $belowTitle, self::TITLE));
    }

    /** @return iterable<string, array{0: string, 1: FilmFileRole}> */
    public static function roleProvider(): iterable
    {
        yield 'the film' => ['Metropolis (1927).mkv', FilmFileRole::Feature];
        yield 'a version' => ['Metropolis (1927) - 2160p.mkv', FilmFileRole::Feature];
        yield 'a part' => ['Metropolis (1927) - cd2.mkv', FilmFileRole::Feature];
        yield 'a hyphen inside the name' => ['Spider-Man (2002).mkv', FilmFileRole::Feature];
        yield 'a hyphen before a word that is no suffix' => ['Metropolis (1927)-remastered.mkv', FilmFileRole::Feature];
        yield 'a suffix with a space before it' => ['Metropolis (1927) - trailer.mkv', FilmFileRole::Feature];
        yield 'a folder that is no extras folder' => ['Specials/Metropolis (1927).mkv', FilmFileRole::Feature];
        yield 'a whole disc image' => ['Metropolis (1927).iso', FilmFileRole::Feature];
        yield 'trailer suffix' => ['Metropolis (1927)-trailer.mkv', FilmFileRole::Trailer];
        yield 'featurette suffix' => ['Metropolis (1927)-featurette.mkv', FilmFileRole::Featurette];
        yield 'behind the scenes suffix' => ['Metropolis (1927)-behindthescenes.mkv', FilmFileRole::BehindTheScenes];
        yield 'deleted suffix' => ['Metropolis (1927)-deleted.mkv', FilmFileRole::DeletedScene];
        yield 'interview suffix' => ['Metropolis (1927)-interview.mkv', FilmFileRole::Interview];
        yield 'scene suffix' => ['Metropolis (1927)-scene.mkv', FilmFileRole::Scene];
        yield 'short suffix' => ['Metropolis (1927)-short.mkv', FilmFileRole::Short];
        yield 'other suffix' => ['Metropolis (1927)-other.mkv', FilmFileRole::OtherExtra];
        yield 'suffix in capitals' => ['Metropolis (1927)-Trailer.mkv', FilmFileRole::Trailer];
        yield 'Behind The Scenes folder' => ['Behind The Scenes/On Set.mkv', FilmFileRole::BehindTheScenes];
        yield 'Deleted Scenes folder' => ['Deleted Scenes/Robot.mkv', FilmFileRole::DeletedScene];
        yield 'Featurettes folder' => ['Featurettes/The Restoration.mkv', FilmFileRole::Featurette];
        yield 'Interviews folder' => ['Interviews/Fritz Lang.mkv', FilmFileRole::Interview];
        yield 'Scenes folder' => ['Scenes/The Flood.mkv', FilmFileRole::Scene];
        yield 'Shorts folder' => ['Shorts/A Short.mkv', FilmFileRole::Short];
        yield 'Trailers folder' => ['Trailers/Theatrical Trailer.mkv', FilmFileRole::Trailer];
        yield 'Other folder' => ['Other/Poster Gallery.mkv', FilmFileRole::OtherExtra];
        yield 'Extras folder' => ['Extras/Interview with the Restorer.mkv', FilmFileRole::OtherExtra];
        yield 'folder in lower case' => ['trailers/Teaser.mkv', FilmFileRole::Trailer];
        yield 'a subtitle in an extras folder' => ['Trailers/Theatrical Trailer.en.srt', FilmFileRole::Trailer];
        yield 'the folder wins over the suffix' => ['Trailers/Metropolis (1927)-deleted.mkv', FilmFileRole::Trailer];
        yield 'only the parent folder counts' => ['Trailers/Teasers/Teaser.mkv', FilmFileRole::Feature];
        yield 'a Blu-ray clip' => ['BDMV/STREAM/00800.m2ts', FilmFileRole::DiscMember];
        yield 'a Blu-ray navigation file' => ['BDMV/index.bdmv', FilmFileRole::DiscMember];
        yield 'a DVD object' => ['VIDEO_TS/VTS_01_1.VOB', FilmFileRole::DiscMember];
        yield 'a disc folder in lower case' => ['video_ts/vts_01_1.vob', FilmFileRole::DiscMember];
        yield 'a disc folder below an extras folder' => ['Extras/BDMV/STREAM/00001.m2ts', FilmFileRole::DiscMember];
    }

    /** A title folder that is itself named like an extras or disc folder says nothing about its files. */
    public function testTheTitleFolderItselfIsNotRead(): void
    {
        $parser = new FilmFileRoleParser();

        self::assertSame(FilmFileRole::Feature, $parser->parse('/media/Trailers/Trailers.mkv', '/media/Trailers'));
        self::assertSame(FilmFileRole::Feature, $parser->parse('/media/BDMV/BDMV.mkv', '/media/BDMV'));
    }

    /** A loose film is its own title path, so only its suffix is read. */
    public function testALooseFilmReadsItsSuffixOnly(): void
    {
        $parser = new FilmFileRoleParser();

        self::assertSame(FilmFileRole::Feature, $parser->parse('/media/Movies/Metropolis (1927).mkv', '/media/Movies/Metropolis (1927).mkv'));
        self::assertSame(FilmFileRole::Trailer, $parser->parse('/media/Movies/Metropolis (1927)-trailer.mkv', '/media/Movies/Metropolis (1927)-trailer.mkv'));
    }

    /** Windows paths read the same as their forward-slashed spelling. */
    public function testBackslashesReadAsSeparators(): void
    {
        self::assertSame(
            FilmFileRole::Featurette,
            (new FilmFileRoleParser())->parse('M:\\Movies\\Nosferatu (1922)\\Featurettes\\The Restoration.mkv', 'M:\\Movies\\Nosferatu (1922)'),
        );
    }

    /** The key is the lowercased path below the title without its extension, so a companion's key extends its extra's. */
    public function testTheExtraKey(): void
    {
        $parser = new FilmFileRoleParser();

        self::assertSame('metropolis (1927)-trailer', $parser->extraKey(self::TITLE . '/Metropolis (1927)-trailer.mkv', self::TITLE));
        self::assertSame('trailers/theatrical trailer', $parser->extraKey(self::TITLE . '/Trailers/Theatrical Trailer.mkv', self::TITLE));
        self::assertSame('trailers/theatrical trailer.en', $parser->extraKey(self::TITLE . '/Trailers/Theatrical Trailer.en.srt', self::TITLE));
        self::assertSame('ärger-trailer', $parser->extraKey('/media/Ärger-Trailer.mkv', '/media/Ärger-Trailer.mkv'));
        self::assertSame(
            'featurettes/the restoration',
            $parser->extraKey('M:\\Movies\\Nosferatu (1922)\\Featurettes\\The Restoration.mkv', 'M:\\Movies\\Nosferatu (1922)'),
        );
    }

    public function testOnlyExtraTypesAreExtras(): void
    {
        self::assertFalse(FilmFileRole::Feature->isExtra());
        self::assertFalse(FilmFileRole::DiscMember->isExtra());
        self::assertTrue(FilmFileRole::Trailer->isExtra());
        self::assertTrue(FilmFileRole::OtherExtra->isExtra());
    }

    public function testExtrasThatDifferInAByteHaveKeysOfTheirOwn(): void
    {
        $parser = new FilmFileRoleParser();

        self::assertNotSame(
            $parser->extraKey(self::TITLE . "/Trailers/Th\xE8me.mkv", self::TITLE),
            $parser->extraKey(self::TITLE . "/Trailers/Th\xE9me.mkv", self::TITLE),
        );
    }
}
