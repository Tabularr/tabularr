<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\EpisodeTitles;
use App\Core\Files\FileNameShortener;
use App\Core\Files\LongNameMode;
use App\Core\Files\MountTable;
use App\Core\Files\NetworkShareLookup;
use App\Core\Platform\HostPlatform;
use App\Web\Config\SettingsDestination;
use App\Web\Presenters\AppLink;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/** Fitted names preserve identity tokens and satisfy both independent length budgets. */
final class FileNameShortenerTest extends TestCase
{
    use AssertsResults;

    private function reference(): string
    {
        return AppLink::html(SettingsDestination::FileNaming, setting: 'library.long_names');
    }

    public function testAnUnchangedNameReportsItsActualAndReservedSizes(): void
    {
        $fit = self::assertSucceeded((new FileNameShortener(HostPlatform::Linux))->fit('/tv', 'Show - S01E01 - Title.mkv', LongNameMode::FitFileNames, $this->reference(), sidecarSuffixes: []));
        self::assertSame('Show - S01E01 - Title.mkv', $fit->name);
        self::assertFalse($fit->shortened);
        self::assertSame(25, $fit->nameLength);
        self::assertSame(29, $fit->clientPathUnits);
        self::assertSame(10, $fit->reservedNameLength);
        self::assertSame(10, $fit->reservedPathUnits);
    }

    public function testA254ByteEpisodeReservesRoomForFutureSubtitles(): void
    {
        $name = 'Show - S01E01 - ' . str_repeat('a', 234) . '.mkv';
        self::assertSame(254, strlen($name));
        $fit = self::assertSucceeded((new FileNameShortener(HostPlatform::Linux))->fit('/tv', $name, LongNameMode::FitFileNames, $this->reference(), sidecarSuffixes: []));
        self::assertSame('Show - S01E01 - ' . str_repeat('a', 222) . '....mkv', $fit->name);
        self::assertTrue($fit->shortened);
        self::assertSame(245, $fit->nameLength);
    }

    /** @return iterable<string, array{string}> */
    public static function realEpisodes(): iterable
    {
        yield 'S01E04' => ['Interseasons Gardeners (2020) - S01E04 - 004 - [Bluray-1080p][10bit][x265][FLAC 2.0][JA] - Golden Gardens Will Sustain the Soil Out of You Even If You Say You Cant Go On Strawberry Roses Have Such Big Buds Leaves Figs and Berries that Yo... -GROUPONE.mkv'];
        yield 'S01E05' => ['Interseasons Gardeners (2020) - S01E05 - 005 - [Bluray-1080p][10bit][x265][FLAC 2.0][JA] - I Wanna Relax in a Sunbeam Roses Pretty Bed But Its Pretty Warm Speaking of Warm Let the Bees Pick Out the Perfect Mulberry Bush for a Muddy Stick... -GROUPONE.mkv'];
    }

    #[DataProvider('realEpisodes')]
    public function testTheReportedEpisodesKeepEveryProtectedToken(string $name): void
    {
        self::assertSame(254, strlen($name));
        $bumped = str_replace('.mkv', ' [CMv2].mkv', $name);
        $shortener = new FileNameShortener(HostPlatform::Linux);
        $fit = self::assertSucceeded($shortener->fit('/tv', $bumped, LongNameMode::FitFileNames, $this->reference(), sidecarSuffixes: []));
        self::assertSame(substr($name, 0, 100), substr($fit->name, 0, 100));
        self::assertStringEndsWith('... -GROUPONE [CMv2].mkv', $fit->name);
        self::assertSame(1, substr_count($fit->name, '...'));
        self::assertLessThanOrEqual(245, $fit->nameLength);
        $again = self::assertSucceeded($shortener->fit('/tv', $fit->name, LongNameMode::FitFileNames, $this->reference(), sidecarSuffixes: []));
        self::assertSame($fit->name, $again->name);
        self::assertFalse($again->shortened);
    }

    public function testAVersionBumpFromNineToTenStillFits(): void
    {
        $name = 'Show - S01E01 - ' . str_repeat('a', 221) . ' [v9].mkv';
        self::assertSame(246, strlen($name));
        $bumped = str_replace('[v9]', '[v10]', $name);
        $fit = self::assertSucceeded((new FileNameShortener(HostPlatform::Linux))->fit('/tv', $bumped, LongNameMode::FitFileNames, $this->reference(), sidecarSuffixes: []));
        self::assertSame('Show - S01E01 - ' . str_repeat('a', 216) . '... [v10].mkv', $fit->name);
    }

    public function testAUnicodeCutKeepsWholeCharactersAndTheBeginning(): void
    {
        $fit = self::assertSucceeded((new FileNameShortener(HostPlatform::Linux))->fit('/tv', 'Show - S01E01 - First' . str_repeat('語😀', 50) . ' [x265].mkv', LongNameMode::FitFileNames, $this->reference()));
        self::assertTrue(mb_check_encoding($fit->name, 'UTF-8'));
        self::assertStringStartsWith('Show - S01E01 - First語😀', $fit->name);
        self::assertStringEndsWith('... [x265].mkv', $fit->name);
        self::assertLessThanOrEqual(255, strlen($fit->name));
    }

    public function testAnExistingMarkerIsReplacedWhenTheBudgetGetsSmaller(): void
    {
        $fit = self::assertSucceeded((new FileNameShortener(HostPlatform::Linux))->fit('/tv', 'Show - S01E01 - abcdefghijklmnopqrstuvwxyz... -Group.mkv', LongNameMode::FitWindowsPaths, $this->reference(), windowsPathLimit: 45));
        self::assertSame('Show - S01E01 - abcdefghijk... -Group.mkv', $fit->name);
        self::assertSame(1, substr_count($fit->name, '...'));
    }

    public function testTheLongestExistingSidecarDeterminesBothReserves(): void
    {
        $fit = self::assertSucceeded((new FileNameShortener(HostPlatform::Linux))->fit('/tv', str_repeat('x', 260) . '.mkv', LongNameMode::FitFileNames, $this->reference(), sidecarSuffixes: ['.ja.commentary.forced.ass']));
        self::assertSame(21, $fit->reservedNameLength);
        self::assertSame(21, $fit->reservedPathUnits);
        self::assertSame(234, $fit->nameLength);
    }

    public function testByteAndUnitReservesCanComeFromDifferentSidecars(): void
    {
        $fit = self::assertSucceeded((new FileNameShortener(HostPlatform::Linux))->fit('/tv', 'video.mkv', LongNameMode::FitFileNames, $this->reference(), sidecarSuffixes: ['.語語語語.srt']));
        self::assertSame(13, $fit->reservedNameLength);
        self::assertSame(10, $fit->reservedPathUnits);
        self::assertSame(9, $fit->nameLength);
    }

    public function testAMovieKeepsItsYearTagsAndGroup(): void
    {
        $fit = self::assertSucceeded((new FileNameShortener(HostPlatform::Linux))->fit('/movies', str_repeat('Movie ', 50) . '(2020) [x265] -Group.mkv', LongNameMode::FitFileNames, $this->reference()));
        self::assertStringEndsWith('... (2020) [x265] -Group.mkv', $fit->name);
        self::assertStringStartsWith('Movie Movie Movie Movie Movie ', $fit->name);
        self::assertLessThanOrEqual(255, $fit->nameLength);
    }

    /** @return iterable<string, array{string, string}> */
    public static function radarrMovies(): iterable
    {
        yield 'edition' => ['Once Were Brothers Robbie Robertson and The Band (2020) {tmdb-617771} {imdb-tt10334456} {edition-Extended Cut Remastered} [Bluray-1080p] -YOL0W.mkv', 'Once Were Brothers Robbie Robertson and... (2020) {tmdb-617771} {imdb-tt10334456} {edition-Extended Cut Remastered} [Bluray-1080p] -YOL0W.mkv'];
        yield 'apostrophe' => ['Stella Luna Hikari Lunara the Movie Part I Beginnings (2012) {tmdb-900042} {imdb-tt2205948} {edition-Director\'s Cut Theatrical} [WEBDL-1080p][x265].mkv', 'Stella Luna Hikari Lunara the Movie Part I Be... (2012) {tmdb-900042} {imdb-tt2205948} {edition-Director\'s Cut Theatrical} [WEBDL-1080p][x265].mkv'];
    }

    #[DataProvider('radarrMovies')]
    public function testRadarrBraceTokensAreNeverCut(string $name, string $expected): void
    {
        $fit = self::assertSucceeded((new FileNameShortener(HostPlatform::Linux))->fit('/movies', $name, LongNameMode::FitWindowsPaths, $this->reference(), windowsPathLimit: strlen($name) + 3));
        self::assertSame($expected, $fit->name);
    }

    public function testAReleaseGroupJoinedToTheLastTagIsProtected(): void
    {
        $fit = self::assertSucceeded((new FileNameShortener(HostPlatform::Linux))->fit('/tv', 'Show - S01E01 - ' . str_repeat('a', 240) . ' [WEBDL-1080p]-GroupName.mkv', LongNameMode::FitFileNames, $this->reference()));
        self::assertStringEndsWith('... [WEBDL-1080p]-GroupName.mkv', $fit->name);
        $short = self::assertSucceeded((new FileNameShortener(HostPlatform::Linux))->fit('/tv', 'Show - S01E01 - Pilot Episode [WEBDL-1080p]-SubsPleaseGroupHEVC.mkv', LongNameMode::FitWindowsPaths, $this->reference(), windowsPathLimit: 66));
        self::assertSame('Show - S01E01 - Pilot... [WEBDL-1080p]-SubsPleaseGroupHEVC.mkv', $short->name);
    }

    public function testAnUnstructuredNameIsCutAtTheEndOfItsStem(): void
    {
        $fit = self::assertSucceeded((new FileNameShortener(HostPlatform::Linux))->fit('/music', 'abc' . str_repeat('x', 260) . '.flac', LongNameMode::FitFileNames, $this->reference()));
        self::assertSame('abc' . str_repeat('x', 244) . '....flac', $fit->name);
        self::assertSame(0, $fit->reservedNameLength);
    }

    public function testAMultiEpisodeMarkerAndAbsoluteNumberAreProtected(): void
    {
        $fit = self::assertSucceeded((new FileNameShortener(HostPlatform::Linux))->fit('/tv', 'Series - S01E04E05 - 004 - ' . str_repeat('a', 260) . ' [tag].mkv', LongNameMode::FitFileNames, $this->reference()));
        self::assertStringStartsWith('Series - S01E04E05 - 004 - ', $fit->name);
        self::assertStringEndsWith('... [tag].mkv', $fit->name);
    }

    public function testAnAbsoluteEpisodeNumberIsProtected(): void
    {
        $fit = self::assertSucceeded((new FileNameShortener(HostPlatform::Linux))->fit('/tv', 'Series - 004 - ' . str_repeat('a', 260) . '.mkv', LongNameMode::FitFileNames, $this->reference()));
        self::assertStringStartsWith('Series - 004 - ', $fit->name);
    }

    public function testAConfiguredLayoutLocatesTitleBeforeTheEpisodeNumber(): void
    {
        $fit = self::assertSucceeded((new FileNameShortener(HostPlatform::Linux))->fit('/tv', 'Series - ' . str_repeat('a', 260) . ' - S01E01 [tag].mkv', LongNameMode::FitFileNames, $this->reference(), namingFormat: '{Series Title} - {Episode Title} - S{season:00}E{episode:00} [{Quality Full}]'));
        self::assertStringStartsWith('Series - aaaaa', $fit->name);
        self::assertStringEndsWith('... - S01E01 [tag].mkv', $fit->name);
    }

    /**
     * A name of 255 bytes leaves 37 bytes beside the titles in these cases, or 40 with a third
     * episode. Sonarr 5.0.0.3119's `FileNameBuilder.GetEpisodeTitle` keeps the first and the last
     * title around `...` when both fit, else the first title before `...`, else a cut of the first
     * title, so two titles never keep the first and the last, because those two with the dots
     * are as long as the joined titles.
     *
     * @return iterable<string, array{string, string, string}>
     */
    public static function sonarrTitleCuts(): iterable
    {
        $format = '{Series Title} - S{season:00}E{episode:00} - {Episode Title} [{Quality Full}]';
        $first = 'The First Title ' . str_repeat('a', 100);
        yield 'two titles keep the first' => [
            $format,
            'Series - S01E01E02 - ' . $first . ' + ' . str_repeat('b', 120) . ' [HDTV-720p].mkv',
            'Series - S01E01E02 - ' . $first . '... [HDTV-720p].mkv',
        ];
        yield 'three titles keep the first and the last' => [
            $format,
            'Series - S01E01E02E03 - Alpha ' . str_repeat('a', 80) . ' + ' . str_repeat('b', 130) . ' + Gamma End [HDTV-720p].mkv',
            'Series - S01E01E02E03 - Alpha ' . str_repeat('a', 80) . '...Gamma End [HDTV-720p].mkv',
        ];
        yield 'a first title too long alone is cut' => [
            $format,
            'Series - S01E01-E02 - ' . str_repeat('c', 230) . ' + Second [HDTV-720p].mkv',
            'Series - S01E01-E02 - ' . str_repeat('c', 214) . '... [HDTV-720p].mkv',
        ];
        yield 'clean titles are joined with and' => [
            '{Series Title} - S{season:00}E{episode:00} - {Episode CleanTitle} [{Quality Full}]',
            'Series - S01E01E02 - ' . $first . ' and ' . str_repeat('b', 120) . ' [HDTV-720p].mkv',
            'Series - S01E01E02 - ' . $first . '... [HDTV-720p].mkv',
        ];
        yield 'an anime double keeps the first' => [
            '{Series Title} - {absolute:000} - {Episode Title} [{Quality Full}]',
            'Series - 107-108 - ' . $first . ' + ' . str_repeat('b', 125) . ' [HDTV-720p].mkv',
            'Series - 107-108 - ' . $first . '... [HDTV-720p].mkv',
        ];
        yield 'two clean titles, the first holding and, keep the first whole' => [
            '{Series Title} - S{season:00}E{episode:00} - {Episode CleanTitle} [{Quality Full}]',
            'Series - S01E01E02 - Pride and Prejudice ' . str_repeat('a', 100) . ' and Second ' . str_repeat('b', 120) . ' [HDTV-720p].mkv',
            'Series - S01E01E02 - Pride and Prejudice ' . str_repeat('a', 100) . ' and Second ' . str_repeat('b', 83) . '... [HDTV-720p].mkv',
        ];
        yield 'one episode whose title starts with a number range is cut at its end' => [
            '{Series Title} - S{season:00}E{episode:00} - {Episode CleanTitle} [{Quality Full}]',
            'Series - S02E03 - 1-800-Collect and ' . str_repeat('w', 240) . ' [HDTV-720p].mkv',
            'Series - S02E03 - 1-800-Collect and ' . str_repeat('w', 200) . '... [HDTV-720p].mkv',
        ];
        yield 'three episodes of a range keep the first and the last' => [
            $format,
            'Series - S01E01-E03 - Alpha ' . str_repeat('a', 80) . ' + ' . str_repeat('b', 130) . ' + Gamma End [HDTV-720p].mkv',
            'Series - S01E01-E03 - Alpha ' . str_repeat('a', 80) . '...Gamma End [HDTV-720p].mkv',
        ];
        yield 'one episode whose title holds a plus is cut at its end' => [
            $format,
            'Series - S01E01 - Love + ' . str_repeat('w', 240) . ' [HDTV-720p].mkv',
            'Series - S01E01 - Love + ' . str_repeat('w', 211) . '... [HDTV-720p].mkv',
        ];
    }

    #[DataProvider('sonarrTitleCuts')]
    public function testATemplateNamedFileOfSeveralEpisodesIsCutAsSonarrCutsIt(string $format, string $name, string $expected): void
    {
        $fit = self::assertSucceeded((new FileNameShortener(HostPlatform::Linux))->fit('/tv', $name, LongNameMode::FitFileNames, $this->reference(), namingFormat: $format));

        self::assertSame($expected, $fit->name);
        self::assertTrue($fit->shortened);
    }

    /**
     * Names Sonarr 5.0.0.2742 wrote for files of two and three episodes whose titles hold " and ",
     * as a rename that wrote the name knows them, with no room kept for subtitles, as Sonarr keeps none.
     * Each expected name is the name Sonarr wrote, byte for byte (private verify/review-seven-picks-2026-12-16).
     *
     * @return iterable<string, array{string, list<string>, string, string}>
     */
    public static function namesSonarrWrote(): iterable
    {
        $format = '{Series TitleYear} - S{season:00}E{episode:00} - {[Custom Formats]}{[Quality Full]}{[MediaInfo VideoDynamicRangeType]}'
            . '{[Mediainfo AudioCodec}{ Mediainfo AudioChannels]}{[MediaInfo VideoCodec]} - {Episode CleanTitle} {-Release Group}';
        $first = 'Pride and Prejudice of the Very Long First Episode Title That Goes On and On Without Any End in Sight at All';
        yield 'two titles, the first holding and' => [
            $format,
            [$first, 'The Second Episode Title Which Is Also Rather Long and Wordy So That the Two Together Do Not Fit'],
            '56 Days (2026) - S01E01-E02 - [AMZN][WEBDL-1080p][EAC3 Atmos 5.1][x265] - %s -FLUX.mkv',
            '56 Days (2026) - S01E01-E02 - [AMZN][WEBDL-1080p][EAC3 Atmos 5.1][x265] - ' . $first . '... -FLUX.mkv',
        ];
        $first = 'The First Episode Title Which Is Rather Long and Goes On for Quite a While Before It Stops Here';
        yield 'two titles, both holding and' => [
            $format,
            [$first, 'The Second Episode Title Which Is Also Very Long and Wordy So the Joined Titles Do Not Fit At All'],
            '9-1-1 - Nashville (2025) - S01E01-E02 - [DSNP][WEBDL-1080p][EAC3 5.1][x265] - %s -NTb.mkv',
            '9-1-1 - Nashville (2025) - S01E01-E02 - [DSNP][WEBDL-1080p][EAC3 5.1][x265] - ' . $first . '... -NTb.mkv',
        ];
        $titles = ['Alpha the Beginning of the Long Story', 'Beta the Middle Part of the Story That Is Very Long Indeed and Has Many Words in It to Be Long Enough for the Cut', 'Gamma the End'];
        yield 'three titles that fit' => [
            $format,
            $titles,
            '19-2 (2014) - S01E01-E03 - [AMZN CMv1][WEBDL-1080p][EAC3 5.1][x265] - %s -AJP69.mkv',
            '19-2 (2014) - S01E01-E03 - [AMZN CMv1][WEBDL-1080p][EAC3 5.1][x265] - ' . implode(' and ', $titles) . ' -AJP69.mkv',
        ];
        yield 'three titles in Japanese' => [
            $format,
            ['進撃の巨人という名前のとても長い作品の第一話です', '二番目の話はとても長い題名を持っていて、全体の名前の長さを超えるためにさらに長くなっています。さらに長くなっています。', '最終回の題名'],
            '7th Heaven (1996) - S01E01-E03 - [CMv2][SDTV][HE-AAC 2.0][x265] - %s.mkv',
            '7th Heaven (1996) - S01E01-E03 - [CMv2][SDTV][HE-AAC 2.0][x265] - 進撃の巨人という名前のとても長い作品の第一話です...最終回の題名.mkv',
        ];
        yield 'one title too long alone' => [
            $format,
            ['A First Title So Long That It Alone Does Not Fit in the Name of the File Because It Has So Many Words in It That Sonarr Must Cut It Somewhere in the Middle of All of These Words Here', 'Second'],
            '2 Broke Girls (2011) - S01E01-E02 - [CMv1][HDTV-1080p][AC3 5.1][x265] - %s.mkv',
            '2 Broke Girls (2011) - S01E01-E02 - [CMv1][HDTV-1080p][AC3 5.1][x265] - A First Title So Long That It Alone Does Not Fit in the Name of the File Because It Has So Many Words in It That Sonarr Must Cut It Somewhere in the Middle of All of These Word....mkv',
        ];
        yield 'three titles, the first and the second holding and' => [
            $format,
            ['Law and Order ' . str_repeat('a', 60), 'Salt and Pepper ' . str_repeat('b', 120), 'Rock and Roll'],
            'Series (2020) - S01E01-E03 - [HDTV-720p] - %s -GRP.mkv',
            'Series (2020) - S01E01-E03 - [HDTV-720p] - Law and Order ' . str_repeat('a', 60) . '...Rock and Roll -GRP.mkv',
        ];
        yield 'two titles holding a plus, written by a template of its own' => [
            '',
            ['Love + Hate ' . str_repeat('a', 100), 'War + Peace ' . str_repeat('b', 120)],
            'Show S01E01E02 %s.mkv',
            'Show S01E01E02 Love + Hate ' . str_repeat('a', 100) . '....mkv',
        ];
    }

    /**
     * A name of several episodes whose titles hold the joiner is cut as Sonarr cuts it when the
     * rename that writes it knows the titles, and a name with no titles known is cut at its end as before.
     *
     * @param list<string> $titles
     */
    #[DataProvider('namesSonarrWrote')]
    public function testANameOfSeveralEpisodesIsCutByTheTitlesTheRenameKnows(string $format, array $titles, string $layout, string $expected): void
    {
        $joiner = str_contains($layout, 'Show S01') ? ' + ' : ' and ';
        $name = sprintf($layout, implode($joiner, $titles));
        $known = $joiner === ' + ' ? new EpisodeTitles($titles, []) : new EpisodeTitles([], $titles);

        $fit = self::assertSucceeded((new FileNameShortener(HostPlatform::Linux))->fit('/tv/Series/Season 01', $name, LongNameMode::FitFileNames, $this->reference(), namingFormat: $format, episodeTitles: $known));

        self::assertSame($expected, $fit->name);
    }

    /** A name holding the titles of other episodes than the rename knows is cut as if it knew none. */
    public function testTitlesTheNameDoesNotHoldAreNotUsed(): void
    {
        $format = '{Series Title} - S{season:00}E{episode:00} - {Episode CleanTitle} [{Quality Full}]';
        $name = 'Series - S01E01E02 - Pride and Prejudice ' . str_repeat('a', 100) . ' and Second ' . str_repeat('b', 120) . ' [HDTV-720p].mkv';
        $shortener = new FileNameShortener(HostPlatform::Linux);

        $without = self::assertSucceeded($shortener->fit('/tv', $name, LongNameMode::FitFileNames, $this->reference(), namingFormat: $format));
        $other = self::assertSucceeded($shortener->fit('/tv', $name, LongNameMode::FitFileNames, $this->reference(), namingFormat: $format, episodeTitles: new EpisodeTitles([], ['Other', 'Titles'])));

        self::assertSame($without->name, $other->name);
    }

    public function testAMovieLayoutCanLocateTheTitleAfterTheYear(): void
    {
        $fit = self::assertSucceeded((new FileNameShortener(HostPlatform::Linux))->fit('/movies', '(2020) - ' . str_repeat('a', 260) . ' [tag].mkv', LongNameMode::FitFileNames, $this->reference(), namingFormat: '({Release Year}) - {Movie Title} [{Quality Full}]'));
        self::assertStringStartsWith('(2020) - aaaaa', $fit->name);
        self::assertStringEndsWith('... [tag].mkv', $fit->name);
    }

    private const string SONARR_LAYOUT = '{Series TitleYear} - S{season:00}E{episode:00} - {[Custom Formats]}{[Quality Full]}{[MediaInfo VideoDynamicRangeType]}{[Mediainfo AudioCodec}{ Mediainfo AudioChannels]}{[MediaInfo VideoCodec]} - {Episode CleanTitle} {-Release Group}';

    /** @return iterable<string, array{string, int, string}> */
    public static function sonarrLayoutNames(): iterable
    {
        yield 'no release group' => ['Chicago P.D. (2014) - S04E16 - [HDTV-1080p][EAC3 5.1][x265] - Emotional Proximity.mkv', 75, 'Chicago P.D. (2014) - S04E16 - [HDTV-1080p][EAC3 5.1][x265] - Emotio....mkv'];
        yield 'release group' => ['Monk (2002) - S02E12 - [HDTV-1080p][AAC 2.0][x265] - Mr. Monk and the T.V. Star -GRP.mkv', 75, 'Monk (2002) - S02E12 - [HDTV-1080p][AAC 2.0][x265] - Mr. Monk a... -GRP.mkv'];
    }

    #[DataProvider('sonarrLayoutNames')]
    public function testADecoratedLayoutTokenAndItsSeparatorAreOptional(string $name, int $limit, string $expected): void
    {
        $shortener = new FileNameShortener(HostPlatform::Linux);
        $layout = self::assertSucceeded($shortener->fit('', $name, LongNameMode::FitWindowsPaths, $this->reference(), windowsPathLimit: $limit, namingFormat: self::SONARR_LAYOUT));
        $scan = self::assertSucceeded($shortener->fit('', $name, LongNameMode::FitWindowsPaths, $this->reference(), windowsPathLimit: $limit));
        self::assertSame($expected, $layout->name);
        self::assertSame($scan->name, $layout->name);
    }

    public function testTheLayoutTitleTakesEveryWordBeforeTheReleaseGroup(): void
    {
        $name = 'Show (2020) - S01E01 - [WEBDL-1080p] - Alpha Beta Gamma Delta -GRP.mkv';
        $fit = self::assertSucceeded((new FileNameShortener(HostPlatform::Linux))->fit('', $name, LongNameMode::FitWindowsPaths, $this->reference(), windowsPathLimit: strlen($name) - 3, namingFormat: self::SONARR_LAYOUT));
        self::assertSame('Show (2020) - S01E01 - [WEBDL-1080p] - Alpha Beta Gamma... -GRP.mkv', $fit->name);
    }

    public function testAMismatchedLayoutFallsBackToProtectedTokens(): void
    {
        $fit = self::assertSucceeded((new FileNameShortener(HostPlatform::Linux))->fit('/tv', 'Series - S01E01 - ' . str_repeat('a', 260) . '.mkv', LongNameMode::FitFileNames, $this->reference(), namingFormat: '{Episode Title} impossible {Series Title}'));
        self::assertStringStartsWith('Series - S01E01 - ', $fit->name);
    }

    public function testWindowsPathsUseClientFolderAndUtf16Units(): void
    {
        $fit = self::assertSucceeded((new FileNameShortener(HostPlatform::Linux))->fit('/server/very/long/mount', str_repeat('語😀', 30) . '.mkv', LongNameMode::FitWindowsPaths, $this->reference(), windowsPathLimit: 30, clientFolder: 'Z:/tv'));
        self::assertSame('語😀語😀語😀語😀語😀語....mkv', $fit->name);
        self::assertSame(29, $fit->clientPathUnits);
    }

    public function testNameOnlyAndRefuseModesIgnoreTheWindowsLimit(): void
    {
        foreach ([LongNameMode::FitFileNames, LongNameMode::Refuse] as $mode) {
            $fit = self::assertSucceeded((new FileNameShortener(HostPlatform::Linux))->fit('/' . str_repeat('d', 400), 'short.mkv', $mode, $this->reference(), windowsPathLimit: 10));
            self::assertSame('short.mkv', $fit->name);
        }
    }

    public function testTheNameLimitStillAppliesWithAnEnlargedWindowsLimit(): void
    {
        $fit = self::assertSucceeded((new FileNameShortener(HostPlatform::Linux))->fit('/tv', str_repeat('a', 300) . '.mkv', LongNameMode::FitWindowsPaths, $this->reference(), windowsPathLimit: 32767));
        self::assertSame(255, $fit->nameLength);
    }

    public function testRefuseModeNamesTheSizeLimitAndSettingsLink(): void
    {
        $result = (new FileNameShortener(HostPlatform::Linux))->fit('/tv', str_repeat('a', 252) . '.mkv', LongNameMode::Refuse, $this->reference());
        self::assertTrue($result->isFileSystemFailure());
        self::assertStringContainsString('256 UTF-8 bytes', $result->getMessage());
        self::assertStringContainsString('255 bytes', $result->getMessage());
        self::assertStringContainsString($this->reference(), $result->getMessage());
    }

    /** @return iterable<string, array{string, string, int}> */
    public static function minimumNames(): iterable
    {
        yield 'episode' => ['Show - S01E01 - abcdefghijklmnop.mkv', 'Show - S01E01 - abcde....mkv', 32];
        yield 'movie' => [str_repeat('a', 40) . ' (2020).mkv', str_repeat('a', 30) . '... (2020).mkv', 48];
        yield 'unstructured' => ['abcdefghijk.flac', 'a....flac', 13];
    }

    #[DataProvider('minimumNames')]
    public function testTheMinimumFitsAndOneLessIsRefused(string $name, string $expected, int $limit): void
    {
        $shortener = new FileNameShortener(HostPlatform::Linux);
        $fit = self::assertSucceeded($shortener->fit('/tv', $name, LongNameMode::FitWindowsPaths, $this->reference(), windowsPathLimit: $limit));
        self::assertSame($expected, $fit->name);
        $result = $shortener->fit('/tv', $name, LongNameMode::FitWindowsPaths, $this->reference(), windowsPathLimit: $limit - 1);
        self::assertTrue($result->isFileSystemFailure());
        self::assertStringContainsString('minimum title', $result->getMessage());
        self::assertStringContainsString('folder is 3 UTF-16 units', $result->getMessage());
        self::assertStringContainsString($this->reference(), $result->getMessage());
    }

    public function testProtectedTokensAloneCanExhaustTheNameBudget(): void
    {
        $result = (new FileNameShortener(HostPlatform::Linux))->fit('/tv', 'Series - S01E01 - Title [' . str_repeat('x', 255) . '].mkv', LongNameMode::FitFileNames, $this->reference());
        self::assertTrue($result->isFileSystemFailure());
        self::assertStringContainsString('protected tokens', $result->getMessage());
    }

    public function testAPairedSidecarIsRefusedWithoutBeingCut(): void
    {
        $name = str_repeat('a', 250) . '.en.forced.srt';
        $result = (new FileNameShortener(HostPlatform::Linux))->fit('/tv', $name, LongNameMode::FitFileNames, $this->reference(), pairedSidecar: true);
        self::assertTrue($result->isFileSystemFailure());
        self::assertStringContainsString('Shorten the video\'s name', $result->getMessage());
        self::assertStringContainsString($name, $result->getMessage());
        self::assertStringContainsString($this->reference(), $result->getMessage());
    }

    public function testAPairedSidecarUnder255BytesCanStillExceedThePathLimit(): void
    {
        $result = (new FileNameShortener(HostPlatform::Linux))->fit('/tv', 'paired.en.forced.srt', LongNameMode::FitWindowsPaths, $this->reference(), windowsPathLimit: 10, pairedSidecar: true);
        self::assertTrue($result->isFileSystemFailure());
        self::assertStringContainsString('UTF-16 units', $result->getMessage());
        self::assertStringContainsString($this->reference(), $result->getMessage());
    }

    public function testAFittingPairedSidecarKeepsAllExtensions(): void
    {
        $fit = self::assertSucceeded((new FileNameShortener(HostPlatform::Linux))->fit('/tv', 'paired.en.forced.srt', LongNameMode::FitFileNames, $this->reference(), pairedSidecar: true));
        self::assertSame('paired.en.forced.srt', $fit->name);
        self::assertFalse($fit->shortened);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidNames(): iterable
    {
        yield 'empty' => [''];
        yield 'slash' => ['a/b.mkv'];
        yield 'nul' => ["a\0b.mkv"];
    }

    #[DataProvider('invalidNames')]
    public function testInvalidNamesAreRefused(string $name): void
    {
        $result = (new FileNameShortener(HostPlatform::Linux))->fit('/tv', $name, LongNameMode::FitFileNames, $this->reference());
        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertStringContainsString($this->reference(), $result->getMessage());
    }

    public function testANonpositivePathLimitIsRefused(): void
    {
        self::assertTrue((new FileNameShortener(HostPlatform::Linux))->fit('/tv', 'name.mkv', LongNameMode::FitWindowsPaths, $this->reference(), windowsPathLimit: 0)->isInvalidArgumentFailure());
    }

    public function testALiteralBackslashInAPosixFileNameIsPreserved(): void
    {
        $fit = self::assertSucceeded((new FileNameShortener(HostPlatform::Linux))->fit('/music', 'artist\\title.flac', LongNameMode::FitFileNames, $this->reference()));
        self::assertSame('artist\\title.flac', $fit->name);
        self::assertFalse($fit->shortened);
    }

    public function testAOneUnitPathLimitIsValidForAOneCharacterName(): void
    {
        $fit = self::assertSucceeded((new FileNameShortener(HostPlatform::Linux))->fit('', 'a', LongNameMode::FitWindowsPaths, $this->reference(), windowsPathLimit: 1));
        self::assertSame(1, $fit->clientPathUnits);
    }

    public function testThe255ByteBoundaryIsInclusive(): void
    {
        $name = str_repeat('a', 251) . '.mkv';
        $fit = self::assertSucceeded((new FileNameShortener(HostPlatform::Linux))->fit('/tv', $name, LongNameMode::Refuse, $this->reference()));
        self::assertSame($name, $fit->name);
        self::assertSame(255, $fit->nameLength);
    }

    public function testSidecarsDetermineTheWindowsPathBudgetBeforeTheNameBudget(): void
    {
        $fit = self::assertSucceeded((new FileNameShortener(HostPlatform::Linux))->fit('/tv', 'abcdefghijklmno.mkv', LongNameMode::FitWindowsPaths, $this->reference(), sidecarSuffixes: [], windowsPathLimit: 25));
        self::assertSame('abcd....mkv', $fit->name);
        self::assertSame(15, $fit->clientPathUnits);
        self::assertSame(10, $fit->reservedPathUnits);
    }

    public function testAllSidecarsContributeToTheirOwnMeasurement(): void
    {
        $fit = self::assertSucceeded((new FileNameShortener(HostPlatform::Linux))->fit('/tv', 'video.mkv', LongNameMode::FitFileNames, $this->reference(), sidecarSuffixes: ['.語語語語語語語.srt', '.english.commentary.srt']));
        self::assertSame(22, $fit->reservedNameLength);
        self::assertSame(19, $fit->reservedPathUnits);
    }

    public function testAnExtensionLongerThanTheSidecarNeedsNoReserve(): void
    {
        $fit = self::assertSucceeded((new FileNameShortener(HostPlatform::Linux))->fit('/tv', 'video.verylongextension', LongNameMode::FitFileNames, $this->reference(), sidecarSuffixes: []));
        self::assertSame(0, $fit->reservedNameLength);
        self::assertSame(0, $fit->reservedPathUnits);
    }

    public function testAVideoWithoutAnExtensionReservesTheWholeSuffix(): void
    {
        $fit = self::assertSucceeded((new FileNameShortener(HostPlatform::Linux))->fit('', str_repeat('a', 254), LongNameMode::FitFileNames, $this->reference(), sidecarSuffixes: []));
        self::assertSame(str_repeat('a', 238) . '...', $fit->name);
        self::assertSame(14, $fit->reservedNameLength);
        self::assertSame(14, $fit->reservedPathUnits);
    }

    public function testAnEpisodeCutsTheSeriesAfterTheEpisodeMinimum(): void
    {
        $series = str_repeat('s', 232);
        $fit = self::assertSucceeded((new FileNameShortener(HostPlatform::Linux))->fit('/tv', $series . ' - S01E01 - Episode title.mkv', LongNameMode::FitFileNames, $this->reference()));
        self::assertSame(str_repeat('s', 228) . '... - S01E01 - Episo....mkv', $fit->name);
        $lowercase = self::assertSucceeded((new FileNameShortener(HostPlatform::Linux))->fit('/tv', $series . ' - s01e01 - Episode title.mkv', LongNameMode::FitFileNames, $this->reference()));
        self::assertSame(str_repeat('s', 228) . '... - s01e01 - Episo....mkv', $lowercase->name);
    }

    public function testLowercaseEpisodeMarkersKeepTheEpisodeMinimum(): void
    {
        $fit = self::assertSucceeded((new FileNameShortener(HostPlatform::Linux))->fit('/tv', 'Show - s01e01 - abcdefghijklmnop.mkv', LongNameMode::FitWindowsPaths, $this->reference(), windowsPathLimit: 32));
        self::assertSame('Show - s01e01 - abcde....mkv', $fit->name);
        self::assertTrue((new FileNameShortener(HostPlatform::Linux))->fit('/tv', 'Show - s01e01 - abcdefghijklmnop.mkv', LongNameMode::FitWindowsPaths, $this->reference(), windowsPathLimit: 31)->isFileSystemFailure());
    }

    public function testUnicodeEpisodeMinimumCountsCharactersRatherThanBytes(): void
    {
        $shortener = new FileNameShortener(HostPlatform::Linux);
        $fit = self::assertSucceeded($shortener->fit('/tv', 'Show - S01E01 - ' . str_repeat('語', 20) . '.mkv', LongNameMode::FitWindowsPaths, $this->reference(), windowsPathLimit: 32));
        self::assertSame('Show - S01E01 - 語語語語語....mkv', $fit->name);
        self::assertTrue($shortener->fit('/tv', 'Show - S01E01 - ' . str_repeat('語', 20) . '.mkv', LongNameMode::FitWindowsPaths, $this->reference(), windowsPathLimit: 31)->isFileSystemFailure());
    }

    public function testTheCutTrimsSeparatorsBeforeTheMarker(): void
    {
        $fit = self::assertSucceeded((new FileNameShortener(HostPlatform::Linux))->fit('', 'abcde _- fghijklmnop.mkv', LongNameMode::FitWindowsPaths, $this->reference(), windowsPathLimit: 16));
        self::assertSame('abcde....mkv', $fit->name);
    }

    public function testATitleShorterThanItsMinimumCannotBeShortenedFurther(): void
    {
        $result = (new FileNameShortener(HostPlatform::Linux))->fit('/tv', 'Show - S01E01 - 語語語.mkv', LongNameMode::FitWindowsPaths, $this->reference(), windowsPathLimit: 26);
        self::assertTrue($result->isFileSystemFailure());
    }

    /** @return iterable<string, array{string, string, int, string}> */
    public static function configuredMinimums(): iterable
    {
        yield 'episode' => ['{Series Title} - {Episode Title} - {season:00}', 'Series - abcdefghijklmnopqrstuvwxyz - 01.mkv', 30, 'Series - abcde... - 01.mkv'];
        yield 'clean episode' => ['{Series Title} - {episode cleantitle} - {season:00}', 'Series - abcdefghijklmnopqrstuvwxyz - 01.mkv', 30, 'Series - abcde... - 01.mkv'];
        yield 'movie' => ['{Movie Title} - {Release Year}', str_repeat('a', 40) . ' - 2020.mkv', 48, str_repeat('a', 30) . '... - 2020.mkv'];
    }

    #[DataProvider('configuredMinimums')]
    public function testConfiguredTokensSelectTheCorrectMinimum(string $format, string $name, int $limit, string $expected): void
    {
        $shortener = new FileNameShortener(HostPlatform::Linux);
        $fit = self::assertSucceeded($shortener->fit('/tv', $name, LongNameMode::FitWindowsPaths, $this->reference(), windowsPathLimit: $limit, namingFormat: $format));
        self::assertSame($expected, $fit->name);
        self::assertTrue($shortener->fit('/tv', $name, LongNameMode::FitWindowsPaths, $this->reference(), windowsPathLimit: $limit - 1, namingFormat: $format)->isFileSystemFailure());
    }

    public function testProtectedTagsInsideAConfiguredTitleSurvive(): void
    {
        $fit = self::assertSucceeded((new FileNameShortener(HostPlatform::Linux))->fit('/tv', 'Series - ' . str_repeat('a', 270) . ' [tag] tail - S01E01.mkv', LongNameMode::FitFileNames, $this->reference(), namingFormat: '{Series Title} - {Episode Title} - S{season:00}E{episode:00}'));
        self::assertStringEndsWith('... [tag] tail - S01E01.mkv', $fit->name);
    }

    public function testTheDefaultWindowsLimitLeavesRoomForTheTerminatingNul(): void
    {
        $fit = self::assertSucceeded((new FileNameShortener(HostPlatform::Linux))->fit('/1234567', str_repeat('a', 247) . '.mkv', LongNameMode::FitWindowsPaths, $this->reference()));
        self::assertSame(259, $fit->clientPathUnits);
        self::assertSame(str_repeat('a', 243) . '....mkv', $fit->name);
    }

    /** A client path that lands on the limit with its sidecar reserve is kept, and one unit more is cut. */
    public function testTheWindowsPathLimitIsInclusive(): void
    {
        $name = 'Show - S01E01 - ' . str_repeat('abcdefghij', 3) . '.mkv';
        $limit = strlen('/tv/' . $name) + 10;
        $shortener = new FileNameShortener(HostPlatform::Linux);

        $fit = self::assertSucceeded($shortener->fit('/tv', $name, LongNameMode::FitWindowsPaths, $this->reference(), sidecarSuffixes: [], windowsPathLimit: $limit));
        self::assertSame($name, $fit->name);
        self::assertFalse($fit->shortened);

        $cut = self::assertSucceeded($shortener->fit('/tv', $name, LongNameMode::FitWindowsPaths, $this->reference(), sidecarSuffixes: [], windowsPathLimit: $limit - 1));
        self::assertSame('Show - S01E01 - abcdefghijabcdefghijabcdef....mkv', $cut->name);
    }

    /** @return iterable<string, array{string}> */
    public static function extensionCases(): iterable
    {
        yield 'lower case' => ['.mkv'];
        yield 'upper case' => ['.MKV'];
        yield 'mixed case' => ['.Mp4'];
    }

    /** Uploaders ship extensions in either case, and the cut keeps each one whole. */
    #[DataProvider('extensionCases')]
    public function testAnExtensionInAnyCaseIsKeptWhole(string $extension): void
    {
        $fit = self::assertSucceeded((new FileNameShortener(HostPlatform::Linux))->fit('/tv', 'Show - S01E01 - ' . str_repeat('abcdefghij', 3) . ' -GRP' . $extension, LongNameMode::FitWindowsPaths, $this->reference(), sidecarSuffixes: [], windowsPathLimit: 50));
        self::assertSame('Show - S01E01 - abcdefgh... -GRP' . $extension, $fit->name);
    }

    public function testALeadingAbsoluteNumberIsProtected(): void
    {
        $fit = self::assertSucceeded((new FileNameShortener(HostPlatform::Linux))->fit('/tv', '004 - ' . str_repeat('a', 260) . '.mkv', LongNameMode::FitFileNames, $this->reference()));
        self::assertStringStartsWith('004 - aaaaa', $fit->name);
    }

    public function testDotSeparatorsDoNotCountTowardTheEpisodeMinimum(): void
    {
        $fit = self::assertSucceeded((new FileNameShortener(HostPlatform::Linux))->fit('/tv', 'Show.S01E01.abcdefghijklmnop.mkv', LongNameMode::FitWindowsPaths, $this->reference(), windowsPathLimit: 28));
        self::assertSame('Show.S01E01.abcde....mkv', $fit->name);
    }

    public function testLargeProtectedTagsStillLeaveTheTitleAvailableForFitting(): void
    {
        $tag = '[' . str_repeat('x', 200) . ']';
        $fit = self::assertSucceeded((new FileNameShortener(HostPlatform::Linux))->fit('/movies', str_repeat('a', 100) . ' (2020) ' . $tag . '.mkv', LongNameMode::FitFileNames, $this->reference()));
        self::assertStringEndsWith('... (2020) ' . $tag . '.mkv', $fit->name);
        self::assertSame(255, $fit->nameLength);
    }

    public function testALeadingProtectedTagCannotBeCutEvenWhenItExceedsTheLimit(): void
    {
        $result = (new FileNameShortener(HostPlatform::Linux))->fit('/tv', '[' . str_repeat('x', 255) . '] Title.mkv', LongNameMode::FitFileNames, $this->reference());
        self::assertTrue($result->isFileSystemFailure());
    }

    public function testRefusalMeasurementsIncludeBothSidecarReserves(): void
    {
        $result = (new FileNameShortener(HostPlatform::Linux))->fit('/tv', '[' . str_repeat('a', 248) . '].mkv', LongNameMode::FitWindowsPaths, $this->reference(), sidecarSuffixes: []);
        self::assertTrue($result->isFileSystemFailure());
        self::assertStringContainsString('264 UTF-8 bytes', $result->getMessage());
        self::assertStringContainsString('268 UTF-16 units', $result->getMessage());
        self::assertStringContainsString('The destination folder is 3 UTF-16 units long.', $result->getMessage());
    }

    /** A mode that never checks the path names only the byte budget, so the reason is the one that applies. */
    public function testARefusalUnderAModeThatIgnoresThePathNamesOnlyTheBytes(): void
    {
        foreach ([LongNameMode::Refuse, LongNameMode::FitFileNames] as $mode) {
            $result = (new FileNameShortener(HostPlatform::Linux))->fit('/tv', '[' . str_repeat('a', 248) . '].mkv', $mode, $this->reference(), sidecarSuffixes: []);
            self::assertTrue($result->isFileSystemFailure());
            self::assertStringContainsString('264 UTF-8 bytes', $result->getMessage());
            self::assertStringNotContainsString('UTF-16', $result->getMessage(), $mode->value);
        }
    }

    public function testANameThatIsNotUtf8IsWrittenAsItIsWhenItFitsAndNeverCut(): void
    {
        $fit = self::assertSucceeded((new FileNameShortener(HostPlatform::Linux))->fit('/tv', "Film \xe9.mkv", LongNameMode::FitFileNames, $this->reference(), sidecarSuffixes: []));
        self::assertSame("Film \xe9.mkv", $fit->name);

        $long = (new FileNameShortener(HostPlatform::Linux))->fit('/tv', str_repeat('a', 260) . "\xe9.mkv", LongNameMode::FitFileNames, $this->reference(), sidecarSuffixes: []);
        self::assertTrue($long->isFailure());
        self::assertStringContainsString('A name that is not UTF-8 text is never shortened.', $long->getMessage());
        self::assertStringContainsString($this->reference(), $long->getMessage());
    }

    /**
     * A Windows host counts a name on a network share in bytes and a name on a local drive in
     * UTF-16 units, so a Cyrillic name of 200 letters is kept on the local drive, is cut to 255
     * bytes on the share, and is refused there by name in bytes when it may not be cut.
     */
    public function testOnWindowsANameOnANetworkShareIsCountedInBytes(): void
    {
        $name = str_repeat('Ж', 196) . '.mkv';
        $shortener = new FileNameShortener(HostPlatform::Windows, new NetworkShareLookup(new MountTable(), HostPlatform::Windows, static fn(string $root): int => 3));

        self::assertSame($name, self::assertSucceeded($shortener->fit('C:/tv', $name, LongNameMode::FitFileNames, $this->reference()))->name);
        $cut = self::assertSucceeded($shortener->fit('//nas/tv', $name, LongNameMode::FitFileNames, $this->reference()));
        self::assertLessThanOrEqual(255, strlen($cut->name));
        self::assertSame(strlen($cut->name), $cut->nameLength);
        $refused = $shortener->fit('//nas/tv', $name, LongNameMode::Refuse, $this->reference());
        self::assertTrue($refused->isFailure());
        self::assertStringContainsString('The name needs 396 UTF-8 bytes including sidecars. Its limit is 255 bytes.', $refused->getMessage());
    }
}
