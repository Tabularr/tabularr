<?php

declare(strict_types=1);

namespace Tests\Unit\Nfo\Reading;

use App\Nfo\Reading\NfoBlock;
use App\Nfo\Reading\NfoLimits;
use App\Nfo\Reading\NfoMusic;
use App\Nfo\Reading\NfoParser;
use App\Nfo\Reading\NfoProblem;
use App\Nfo\Reading\NfoState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What is read of `album.nfo` and `artist.nfo`. The forms are Kodi's, Lidarr's, and Jellyfin's. */
final class NfoMusicReaderTest extends TestCase
{
    private const string A = '11111111-1111-4111-8111-111111111111';

    private const string B = '22222222-2222-4222-8222-222222222222';

    public function testKodisAlbum(): void
    {
        $album = self::block('<album version="0"><title>First {tmdb-9} Light</title><musicbrainzalbumid>' . self::A . '</musicbrainzalbumid>'
            . '<musicbrainzreleasegroupid>' . strtoupper(self::B) . '</musicbrainzreleasegroupid><scrapedmbid>true</scrapedmbid><artistdesc>X</artistdesc>'
            . '<genre>Ambient</genre><genre>Drone / Ambient</genre><style>Dark Ambient</style><mood>Calm</mood><review>A review.</review><type>Album/Live</type>'
            . '<releasedate>2010-05-06</releasedate><originalreleasedate>2001-02-03</originalreleasedate><label>Northlight / Harbour</label><duration>2400</duration>'
            . '<rating max="10">7.5</rating><albumArtistCredits><artist>Lanternfish {tmdb-5}</artist><musicBrainzArtistID>' . self::A . '</musicBrainzArtistID></albumArtistCredits>'
            . '<releasetype>album</releasetype><track><title>One</title><year>1990</year></track></album>');

        self::assertSame(['First Light', 'A review.', '2001-02-03', 2001, ['Ambient', 'Drone'], null], [$album->title, $album->plot, $album->releaseDate, $album->year, $album->genres, $album->runtimeMinutes]);
        self::assertEquals(new NfoMusic(['Lanternfish'], ['Dark Ambient'], ['Northlight', 'Harbour'], 'Album/Live', self::A, self::B, self::A), $album->music);
        self::assertTrue($album->ids->isEmpty());
        self::assertSame([], $album->ratings, 'A rating with no name is of no known site.');
    }

    public function testKodisArtist(): void
    {
        $artist = self::block('<artist><name>Lanternfish</name><musicBrainzArtistID>' . self::A . '</musicBrainzArtistID><sortname>Lanternfish, The</sortname><type>Group</type>'
            . '<genre>Ambient</genre><style>Drone</style><born>1970 in Halifax</born><formed>1998</formed><biography>Line one.&#10;Line two.</biography><died/><disbanded>2010-06-07</disbanded>'
            . '<album><title>First Light</title><year>2001</year></album></artist>');

        self::assertSame(['Lanternfish', 'Lanternfish, The', "Line one.\nLine two.", ['Ambient'], null], [$artist->title, $artist->sortTitle, $artist->plot, $artist->genres, $artist->year]);
        self::assertEquals(new NfoMusic(styles: ['Drone'], artistId: self::A, born: '1970 in Halifax', formed: '1998', disbanded: '2010-06-07'), $artist->music);
    }

    /** Jellyfin names the album's artist by ID alone, and a track's in a tag of its own. */
    public function testAnAlbumArtistsIdComesBeforeATracks(): void
    {
        self::assertSame(self::B, self::music('<musicbrainzartistid>' . self::A . '</musicbrainzartistid><musicbrainzalbumartistid>' . self::B . '</musicbrainzalbumartistid>')->artistId);
        self::assertSame(self::A, self::music('<musicbrainzartistid>' . self::A . '</musicbrainzartistid>')->artistId);
        self::assertSame(['Band'], self::music('<artist>Guest</artist><albumartist>Band</albumartist>')->artists);
    }

    public function testAnAlbumOfSeveralArtistsHasNoArtistId(): void
    {
        $credit = static fn(string $name, string $id): string => '<albumArtistCredits><artist>' . $name . '</artist><musicBrainzArtistID>' . $id . '</musicBrainzArtistID></albumArtistCredits>';

        $music = self::music($credit('One', self::A) . $credit('Two', self::B));
        self::assertSame([['One', 'Two'], null], [$music->artists, $music->artistId]);
        self::assertNull(self::music('<artist>One</artist><artist>Two</artist><musicbrainzalbumartistid>' . self::A . '</musicbrainzalbumartistid>')->artistId);
    }

    /** @return iterable<string, array{0: string, 1: string|null, 2: string|null}> */
    public static function releases(): iterable
    {
        yield 'both' => ['<musicbrainzreleasegroupid>' . self::A . '</musicbrainzreleasegroupid><musicbrainzalbumid>' . self::B . '</musicbrainzalbumid>', self::A, self::B];
        yield 'a group alone' => ['<musicbrainzreleasegroupid>' . self::A . '</musicbrainzreleasegroupid>', self::A, null];
        yield 'a release alone, which an old Lidarr wrote a group in' => ['<musicbrainzalbumid>' . self::B . '</musicbrainzalbumid>', null, null];
        yield 'two groups that differ' => ['<musicbrainzreleasegroupid>' . self::A . '</musicbrainzreleasegroupid><musicbrainzreleasegroupid>' . self::B . '</musicbrainzreleasegroupid>', null, null];
        yield 'no UUID' => ['<musicbrainzreleasegroupid>1234</musicbrainzreleasegroupid>', null, null];
        yield 'a UUID and more' => ['<musicbrainzreleasegroupid>' . self::A . "\n" . self::B . '</musicbrainzreleasegroupid>', null, null];
    }

    #[DataProvider('releases')]
    public function testTheReleaseAndItsGroup(string $tags, ?string $group, ?string $release): void
    {
        $music = self::music($tags);

        self::assertSame([$group, $release], [$music->releaseGroupId, $music->releaseId]);
    }

    /** @return iterable<string, array{0: string, 1: string|null, 2: int|null}> */
    public static function dates(): iterable
    {
        yield 'a date' => ['<releasedate>2001-02-03</releasedate>', '2001-02-03', 2001];
        yield 'a year in place of a date' => ['<releasedate>2001</releasedate>', null, 2001];
        yield 'a month' => ['<originalreleasedate>2001-02</originalreleasedate><releasedate>2010-01-01</releasedate>', null, 2001];
        yield 'a year, and an edition\'s date' => ['<originalreleasedate>2001</originalreleasedate><releasedate>2010-01-01</releasedate>', null, 2001];
        yield 'a year, and a date in it' => ['<originalreleasedate>2001</originalreleasedate><releasedate>2001-09-09</releasedate>', '2001-09-09', 2001];
        yield 'an edition\'s date, and then the album\'s' => ['<originalreleasedate>2001</originalreleasedate><premiered>2010-01-01</premiered><releasedate>2001-09-09</releasedate>', '2001-09-09', 2001];
        yield 'a year that is another than the date\'s' => ['<year>2001</year><releasedate>2010-01-01</releasedate>', null, 2001];
        yield 'a year, and Lidarr 3\'s date of another' => ['<year>2001</year><releasedate>10/25/2010</releasedate>', null, 2001];
        yield 'Lidarr 3 on a German host' => ['<releasedate>25.10.1967</releasedate>', '1967-10-25', 1967];
        yield 'Lidarr 3 on a Dutch host' => ['<releasedate>25-10-1967</releasedate>', '1967-10-25', 1967];
        yield 'Lidarr 3 on a Japanese host' => ['<releasedate>1967/10/25</releasedate>', '1967-10-25', 1967];
        yield 'Lidarr 3 on a host of dots, either' => ['<releasedate>03.01.1969</releasedate>', null, 1969];
        yield 'two separators in one date' => ['<releasedate>25.10/1967</releasedate>', null, null];
        yield 'an edition of another year' => ['<year>2010</year><originalreleasedate>2001-02-03</originalreleasedate>', '2001-02-03', 2001];
        yield 'Lidarr 3, month first' => ['<releasedate>10/25/1967</releasedate>', '1967-10-25', 1967];
        yield 'Lidarr 3, day first' => ['<releasedate>25/10/1967</releasedate>', '1967-10-25', 1967];
        yield 'Lidarr 3, either' => ['<releasedate>03/01/1969</releasedate>', null, 1969];
        yield 'Lidarr 3, the same either way' => ['<releasedate>05/05/1969</releasedate>', '1969-05-05', 1969];
        yield 'no such day' => ['<releasedate>02/30/1969</releasedate>', null, 1969];
        yield 'a year that is none' => ['<releasedate>0001-01-01</releasedate>', null, null];
    }

    #[DataProvider('dates')]
    public function testTheDateAndTheYear(string $tags, ?string $date, ?int $year): void
    {
        $album = self::block('<album>' . $tags . '</album>');

        self::assertSame([$date, $year], [$album->releaseDate, $album->year]);
    }

    /** @return iterable<string, array{0: string, 1: list<string>}> */
    public static function labels(): iterable
    {
        yield 'one' => ['Charly Records', ['Charly Records']];
        yield 'one twice, as Lidarr 3 writes it' => ['International ArtistsInternational Artists', ['International Artists']];
        yield 'one three times' => ['NorthNorthNorth', ['North']];
        yield 'a short one that repeats itself' => ['BoBo', ['BoBo']];
        yield 'two, as Lidarr writes them since' => ['Northlight / Harbour', ['Northlight', 'Harbour']];
    }

    /** Lidarr writes no style, and a style may repeat itself. */
    public function testAStyleThatRepeatsItselfIsItself(): void
    {
        self::assertSame(['BoomBoom'], self::music('<style>BoomBoom</style>')->styles);
    }

    /** A file may credit 100 artists of any length, and one text holds them all. */
    public function testMoreArtistsOrLabelsThanOneTextHoldsAreNone(): void
    {
        $long = static fn(string $tag, int $count): string => implode('', array_map(static fn(int $number): string => '<' . $tag . '>' . str_repeat('x', 98) . sprintf('%02d', $number) . '</' . $tag . '>', range(1, $count)));

        $fits = self::music($long('artist', 4) . $long('label', 4));
        self::assertSame([409, 409], [mb_strlen($fits->artist() ?? ''), mb_strlen($fits->recordLabel() ?? '')]);
        $music = self::music($long('artist', 6) . $long('label', 6));
        self::assertSame([null, null], [$music->artist(), $music->recordLabel()]);
        self::assertSame([null, null], [self::music('')->artist(), self::music('')->recordLabel()]);
    }

    /** @param list<string> $labels */
    #[DataProvider('labels')]
    public function testTheLabels(string $text, array $labels): void
    {
        self::assertSame($labels, self::music('<label>' . $text . '</label>')->labels);
    }

    /** Kodi writes `album` as the release type where it knows none. */
    public function testTheTypeOfAnAlbum(): void
    {
        self::assertSame('EP', self::music('<type>EP</type><releasetype>album</releasetype>')->albumType);
        self::assertSame('single', self::music('<releasetype>single</releasetype>')->albumType);
        self::assertNull(self::music('<releasetype>album</releasetype>')->albumType);
    }

    public function testATagOfAnotherRootIsNotRead(): void
    {
        $album = self::block('<album><title>A</title><actor><name>X</name></actor><uniqueid type="tmdb">5</uniqueid><set>S</set><season>3</season><mpaa>R</mpaa></album>');

        self::assertSame([[], true, null, null, []], [$album->actors, $album->ids->isEmpty(), $album->setName, $album->seasonNumber, $album->certifications]);
        self::assertNull(self::block('<movie><title>A</title><style>X</style><label>Y</label></movie>')->music);
    }

    public function testTheBoundsHold(): void
    {
        self::assertSame(NfoProblem::SeveralBlocks, NfoParser::parse('<album/><album/>')->problem);
        self::assertSame(NfoProblem::Doctype, NfoParser::parse('<!DOCTYPE artist [<!ENTITY x SYSTEM "file:///etc/passwd">]><artist><name>&x;</name></artist>')->problem);
        self::assertSame(NfoState::WrongRoot, NfoParser::parse('<musicvideo><title>A</title></musicvideo>')->state);
        $many = implode('', array_map(static fn(int $i): string => '<style>s' . $i . '</style><artist>a' . $i . '</artist><label>l' . $i . '</label>', range(1, 200)));
        $music = self::music($many . '<born>' . str_repeat('x', NfoLimits::SHORT_TEXT + 1) . '</born>');
        self::assertSame([NfoLimits::LIST_ENTRIES, NfoLimits::LIST_ENTRIES, NfoLimits::LIST_ENTRIES], [count($music->styles), count($music->artists), count($music->labels)]);
        self::assertNull(self::block('<artist><biography>' . str_repeat('x', NfoLimits::LONG_TEXT + 1) . '</biography></artist>')->plot);
        self::assertNull(self::block('<artist><born>' . str_repeat('x', NfoLimits::SHORT_TEXT + 1) . '</born></artist>')->music?->born);
        self::assertSame("Evil\u{0041}", self::block("<artist><name>Ev\u{202E}il\u{200B}A</name></artist>")->title, 'What is not seen is dropped.');
    }

    private static function music(string $tags): NfoMusic
    {
        $music = self::block('<album>' . $tags . '</album>')->music;
        self::assertNotNull($music);

        return $music;
    }

    private static function block(string $bytes): NfoBlock
    {
        $document = NfoParser::parse($bytes);
        self::assertSame(NfoState::Read, $document->state);
        self::assertCount(1, $document->blocks);

        return $document->blocks[0];
    }
}
