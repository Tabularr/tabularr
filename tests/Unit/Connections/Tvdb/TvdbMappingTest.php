<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Tvdb;

use App\Config\Model\MediaKind;
use App\Connections\Tvdb\TvdbCountries;
use App\Connections\Tvdb\TvdbEpisodeMapper;
use App\Connections\Tvdb\TvdbLocale;
use App\Connections\Tvdb\TvdbTitleMapper;
use App\Core\Utils\Cast;
use App\Core\Utils\LanguageUtils;
use App\MetadataProvider\Models\EpisodeOrder;
use App\MetadataProvider\Models\MetadataProviderEpisodeOrder;
use App\MetadataProvider\Models\MetadataProviderLocale;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** TheTVDB's season types, country and language codes, pages and remote ids, read into the app's models. */
final class TvdbMappingTest extends TestCase
{
    /** All seven season types TheTVDB lists at `/seasons/types`, in a series record's order. */
    public function testEachSeasonTypeMapsOntoAnOrderWithAiredFirst(): void
    {
        $orders = TvdbEpisodeMapper::orders(['seasonTypes' => [
            ['type' => 'dvd', 'name' => 'DVD Order', 'alternateName' => null],
            ['type' => 'official', 'name' => 'Aired Order', 'alternateName' => null],
            ['type' => 'absolute', 'name' => 'Absolute Order', 'alternateName' => null],
            ['type' => 'alternate', 'name' => 'Alternate Order', 'alternateName' => 'Netflix'],
            ['type' => 'regional', 'name' => 'Regional Order', 'alternateName' => null],
            ['type' => 'altdvd', 'name' => 'Alternate DVD Order', 'alternateName' => ''],
            ['type' => 'alttwo', 'name' => 'Third Order', 'alternateName' => 'Joined Order'],
        ]]);

        self::assertSame(
            [
                ['aired', 'Aired', ''], ['dvd', 'DVD', ''], ['absolute', 'Absolute', ''],
                ['alternate', 'Netflix', 'alternate'], ['alternate', 'Regional Order', 'regional'],
                ['alternate', 'Alternate DVD Order', 'altdvd'], ['alternate', 'Joined Order', 'alttwo'],
            ],
            array_map(static fn(MetadataProviderEpisodeOrder $order): array => [$order->order->value, $order->name, $order->id], $orders),
        );
        self::assertSame(['official', 'dvd', 'absolute', 'alternate', 'regional', 'altdvd', 'alttwo'], array_map(TvdbEpisodeMapper::seasonType(...), $orders));
    }

    public function testARecordWithoutSeasonTypesStillOffersAired(): void
    {
        $orders = TvdbEpisodeMapper::orders(['seasons' => [['number' => 1, 'type' => ['type' => 'official']], ['number' => 1, 'type' => ['type' => 'dvd']]]]);

        self::assertSame(['aired', 'dvd'], array_map(static fn(MetadataProviderEpisodeOrder $order): string => $order->order->value, $orders));
        self::assertSame([['aired', 'Aired']], array_map(static fn(MetadataProviderEpisodeOrder $order): array => [$order->order->value, $order->name], TvdbEpisodeMapper::orders([])));
    }

    public function testSeasonNumbersAreTheAiredOrdersAlone(): void
    {
        self::assertSame([0, 1, 2], TvdbEpisodeMapper::seasonNumbers(['seasons' => [
            ['number' => 2, 'type' => ['type' => 'official']],
            ['number' => 0, 'type' => ['type' => 'official']],
            ['number' => 1, 'type' => ['type' => 'official']],
            ['number' => 5, 'type' => ['type' => 'dvd']],
        ]]));
    }

    public function testThePageCountComesFromTheTotalAndThePageSize(): void
    {
        self::assertSame(2, TvdbEpisodeMapper::pageCount(['links' => ['total_items' => 890, 'page_size' => 500]]));
        self::assertSame(1, TvdbEpisodeMapper::pageCount(['links' => ['total_items' => 4, 'page_size' => 500]]));
        self::assertSame(1, TvdbEpisodeMapper::pageCount([]));
    }

    /** An absolute number is kept only in Absolute order, and specials carry none. */
    public function testOnlyAbsoluteOrderKeepsAbsoluteNumbers(): void
    {
        $page = ['data' => ['episodes' => [
            ['id' => 11, 'seasonNumber' => 1, 'number' => 1, 'absoluteNumber' => 1, 'name' => 'One', 'aired' => '2020-01-02', 'runtime' => 24],
            ['id' => 12, 'seasonNumber' => 0, 'number' => 1, 'absoluteNumber' => 0, 'name' => 'Special', 'aired' => '2020-01-01', 'runtime' => 0],
            ['id' => 13, 'seasonNumber' => null, 'number' => 2, 'name' => 'Unplaced'],
        ]]];

        $aired = TvdbEpisodeMapper::list([$page], new MetadataProviderEpisodeOrder(EpisodeOrder::Aired, 'Aired'));
        $absolute = TvdbEpisodeMapper::list([$page], new MetadataProviderEpisodeOrder(EpisodeOrder::Absolute, 'Absolute'));

        self::assertSame([[0, 1, null], [1, 1, null]], array_map(static fn($episode): array => [$episode->seasonNumber, $episode->episodeNumber, $episode->absoluteNumber], $aired->episodes));
        self::assertSame([[0, 1, null], [1, 1, 1]], array_map(static fn($episode): array => [$episode->seasonNumber, $episode->episodeNumber, $episode->absoluteNumber], $absolute->episodes));
        self::assertNull($aired->episodes[0]->durationSeconds, 'A runtime of 0 is unknown.');
        self::assertSame(24 * 60.0, $aired->episodes[1]->durationSeconds);
    }

    public function testCountriesMapBetweenAlpha3AndAlpha2(): void
    {
        self::assertSame('PH', TvdbCountries::alpha2('phl'));
        self::assertSame('GB', TvdbCountries::alpha2('GBR'));
        self::assertSame('', TvdbCountries::alpha2('xyz'));
        self::assertSame('usa', TvdbCountries::alpha3('US'));
        self::assertSame('deu', TvdbCountries::alpha3('de'));
        self::assertSame('', TvdbCountries::alpha3('ZZ'));
    }

    /**
     * TheTVDB names Kosovo `xkx`, the code the European Union and the World Bank use, which ISO
     * leaves to its users and ICU does not list, and TMDB names it `XK`. Its ratings and releases
     * read, and a person whose country is Kosovo asks TheTVDB for `xkx`.
     */
    public function testKosovoReadsAsXkAndIsAskedAsXkx(): void
    {
        self::assertSame('XK', TvdbCountries::alpha2('xkx'));
        self::assertSame('xkx', TvdbCountries::alpha3('XK'));

        $links = TvdbTitleMapper::links(['contentRatings' => [['country' => 'xkx', 'name' => '15', 'description' => '']]], true);
        self::assertSame([['country' => 'XK', 'rating' => '15', 'description' => '']], $links->ratings);
        self::assertSame(['XK'], TvdbTitleMapper::title(['id' => 1, 'name' => 'Film', 'originalCountry' => 'xkx'], MediaKind::Movie, 'eng', 'usa')->originCountries);
    }

    /**
     * Every alpha-3 code ICU lists for one country of today reads as that country, so the table
     * holds every ISO 3166-1 code TheTVDB can send. ICU's codes for groups, such as `sun` and
     * `quu` for the European Union, and its private-use codes, such as `xaa`, name no single
     * country and stay out.
     */
    public function testEveryAlpha3CodeOfOneCountryReads(): void
    {
        $metadata = \ResourceBundle::create('metadata', 'ICUDATA', true);
        self::assertInstanceOf(\ResourceBundle::class, $metadata);
        $alias = $metadata->get('alias');
        self::assertInstanceOf(\ResourceBundle::class, $alias);
        $aliases = $alias->get('territory');
        self::assertInstanceOf(\ResourceBundle::class, $aliases);
        $missing = [];
        foreach ($aliases as $code => $entry) {
            $replacement = $entry instanceof \ResourceBundle ? Cast::toString($entry->get('replacement')) : '';
            if (!is_string($code) || preg_match('/\A[a-z]{3}\z/i', $code) !== 1 || preg_match('/\A[A-Z]{2}\z/', $replacement) !== 1
                || preg_match('/\A(AA|EU|EZ|UN|Q[M-Z]|X[A-Z]|ZZ)\z/', $replacement) === 1) {
                continue;
            }
            if (TvdbCountries::alpha2($code) !== $replacement) {
                $missing[] = $code . ' => ' . $replacement;
            }
        }

        self::assertSame([], $missing);
    }

    /** ICU lists `zar` and `bur` beside today's `cod` and `mmr`, and the request never names a retired code. */
    public function testARetiredAlpha3CodeReadsButIsNeverAsked(): void
    {
        self::assertSame('MM', TvdbCountries::alpha2('bur'));
        self::assertSame('mmr', TvdbCountries::alpha3('MM'));
        self::assertSame('cod', TvdbCountries::alpha3('CD'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function languages(): iterable
    {
        yield 'English' => ['en-US', 'eng'];
        yield 'German' => ['de', 'deu'];
        yield 'Brazilian Portuguese' => ['pt-BR', 'pt'];
        yield 'European Portuguese' => ['pt-PT', 'por'];
        yield 'Traditional Chinese' => ['zh-TW', 'zhtw'];
        yield 'Traditional Chinese by script' => ['zh-Hant-HK', 'zhtw'];
        yield 'Simplified Chinese' => ['zh-CN', 'zho'];
        yield 'an unknown tag' => ['xx-YY', 'eng'];
    }

    #[DataProvider('languages')]
    public function testTheLocaleLanguageIsTheCodeTheTvdbUses(string $tag, string $expected): void
    {
        self::assertSame($expected, (new TvdbLocale(new LanguageUtils()))->language(new MetadataProviderLocale($tag, 'US')));
    }

    public function testARemoteIdConvertsOnlyWhenItNamesOneTitleOfTheKind(): void
    {
        $one = ['data' => [['series' => ['id' => 121361]], ['movie' => ['id' => 9]]]];
        $two = ['data' => [['series' => ['id' => 1]], ['series' => ['id' => 2]]]];

        self::assertSame('121361', TvdbTitleMapper::remoteIdMatch($one, MediaKind::Series));
        self::assertSame('9', TvdbTitleMapper::remoteIdMatch($one, MediaKind::Movie));
        self::assertSame('', TvdbTitleMapper::remoteIdMatch($two, MediaKind::Series));
        self::assertSame('', TvdbTitleMapper::remoteIdMatch(['data' => []], MediaKind::Series));
    }

    public function testASearchResultKeepsTheSlugItsAddressesUse(): void
    {
        $answer = ['data' => [
            ['tvdb_id' => '334824', 'name' => 'Dark', 'year' => '2017', 'primary_language' => 'deu', 'slug' => 'dark'],
            ['tvdb_id' => '1', 'name' => 'Untitled'],
        ]];

        $candidates = TvdbTitleMapper::candidates($answer, MediaKind::Series, 'eng');

        self::assertSame(['dark', ''], [$candidates[0]->slug, $candidates[1]->slug]);
    }

    public function testATitleRecordKeepsTheSlugItsEditPageUses(): void
    {
        $record = ['id' => 2187, 'name' => 'Heat', 'year' => '1995', 'slug' => ' heat '];

        self::assertSame('heat', TvdbTitleMapper::title($record, MediaKind::Movie, 'eng', 'usa')->slug);
        self::assertSame('', TvdbTitleMapper::title(['id' => 1, 'name' => 'Untitled'], MediaKind::Series, 'eng', 'usa')->slug);
    }

    /** A title reads in the requested language, keeps the record name as its original, and an unknown status is none. */
    public function testATitleReadsItsTranslationAndItsMovieStatus(): void
    {
        $record = [
            'id' => 5, 'name' => 'Ang Probinsyano', 'year' => '2015', 'originalLanguage' => 'tgl', 'originalCountry' => 'phl',
            'translations' => ['nameTranslations' => [['language' => 'eng', 'name' => 'The Provincial']]],
            'status' => ['name' => 'Announced'], 'runtime' => 0,
        ];

        $movie = TvdbTitleMapper::title($record, MediaKind::Movie, 'eng', 'usa');
        $series = TvdbTitleMapper::title($record, MediaKind::Series, 'deu', 'usa');

        self::assertSame(['The Provincial', 'Ang Probinsyano', 'tgl', ['PH'], 'announced', null], [$movie->title, $movie->originalTitle, $movie->originalLanguageCode, $movie->originCountries, $movie->status, $movie->durationSeconds]);
        self::assertSame(['Ang Probinsyano', ''], [$series->title, $series->status]);
    }

    /**
     * A poster or a banner in the asked language comes first and a textless one next, while a
     * backdrop prefers no text at all. Among equals the higher score wins, then the lower id.
     */
    public function testArtworkPrefersTheRightLanguageThenTheScore(): void
    {
        $artworks = [
            ['id' => 1, 'type' => 2, 'image' => '/banners/posters/de.jpg', 'language' => 'deu', 'score' => 900],
            ['id' => 2, 'type' => 2, 'image' => '/banners/posters/none.jpg', 'language' => null, 'score' => 800],
            ['id' => 3, 'type' => 2, 'image' => '/banners/posters/en-low.jpg', 'language' => 'eng', 'score' => 10],
            ['id' => 4, 'type' => 2, 'image' => 'https://artworks.thetvdb.com/banners/posters/en-high.jpg', 'language' => 'eng', 'score' => 20],
            ['id' => 5, 'type' => 3, 'image' => '/banners/fanart/en.jpg', 'language' => 'eng', 'score' => 99],
            ['id' => 6, 'type' => 3, 'image' => '/banners/fanart/none.jpg', 'language' => '', 'score' => 1],
            ['id' => 7, 'type' => 1, 'image' => 'https://evil.example/banners/x.jpg', 'language' => 'eng', 'score' => 99],
        ];

        self::assertSame('/banners/posters/en-high.jpg', TvdbTitleMapper::artwork($artworks, 2, ['eng', '']));
        self::assertSame('/banners/posters/none.jpg', TvdbTitleMapper::artwork($artworks, 2, ['fra', '']));
        self::assertSame('/banners/fanart/none.jpg', TvdbTitleMapper::artwork($artworks, 3, ['', 'eng']));
        self::assertSame('', TvdbTitleMapper::artwork($artworks, 1, ['eng', '']), 'An image on another host is no image.');
    }

    /**
     * A series takes the record's poster and ranks its backdrop and banner from its artwork,
     * and reads its people only when asked. A movie falls back to its artwork for the poster.
     */
    public function testATitleCarriesItsArtworkAndItsPeopleOnlyWhenAsked(): void
    {
        $record = [
            'id' => 9, 'name' => 'Example', 'image' => 'https://artworks.thetvdb.com/banners/posters/9-1.jpg',
            'artworks' => [
                ['id' => 1, 'type' => 3, 'image' => '/banners/fanart/9.jpg', 'language' => null, 'score' => 1],
                ['id' => 2, 'type' => 1, 'image' => '/banners/graphical/9.jpg', 'language' => 'eng', 'score' => 1],
                ['id' => 3, 'type' => 14, 'image' => '/banners/movies/9/posters/9.jpg', 'language' => 'eng', 'score' => 1],
            ],
            'characters' => [['peopleType' => 'Actor', 'peopleId' => 1, 'personName' => 'Ann Lee', 'name' => 'Ruth', 'sort' => 1]],
        ];

        $series = TvdbTitleMapper::title($record, MediaKind::Series, 'eng', 'usa');
        $people = TvdbTitleMapper::title($record, MediaKind::Series, 'eng', 'usa', true);
        $movie = TvdbTitleMapper::title(['image' => ''] + $record, MediaKind::Movie, 'eng', 'usa');

        self::assertSame(['/banners/posters/9-1.jpg', '/banners/fanart/9.jpg', '/banners/graphical/9.jpg', null], [$series->posterPath, $series->backdropPath, $series->bannerPath, $series->credits]);
        self::assertSame(['Ann Lee'], array_map(static fn($credit): string => $credit->name, $people->credits ?? []));
        self::assertSame(['/banners/movies/9/posters/9.jpg', '', ''], [$movie->posterPath, $movie->backdropPath, $movie->bannerPath]);
        self::assertSame('true', TvdbTitleMapper::titleQuery(MediaKind::Series)['short']);
        self::assertSame('false', TvdbTitleMapper::titleQuery(MediaKind::Series, true)['short']);
        self::assertSame('true', TvdbTitleMapper::titleQuery(MediaKind::Movie, true)['short'], 'A movie answers its people whatever short says.');
    }

    /**
     * The actors come in TheTVDB's sort order, a guest is left out, a person billed twice keeps
     * both characters, and the crew follows with each photo the person's own or else the role's.
     */
    public function testThePeopleKeepTheBillingAndLeaveOutGuests(): void
    {
        $credits = TvdbTitleMapper::credits([
            ['id' => 10, 'peopleType' => 'Actor', 'peopleId' => 2, 'personName' => 'Ben Cho', 'name' => 'Max', 'sort' => 2, 'personImgURL' => 'https://artworks.thetvdb.com/banners/person/2/primary.jpg'],
            ['id' => 11, 'peopleType' => 'Actor', 'peopleId' => 1, 'personName' => 'Ann Lee', 'name' => 'Ruth', 'sort' => 1, 'image' => '/banners/characters/11.jpg'],
            ['id' => 12, 'peopleType' => 'Actor', 'peopleId' => 1, 'personName' => 'Ann Lee', 'name' => 'Old Ruth', 'sort' => 5],
            ['id' => 13, 'peopleType' => 'Actor', 'peopleId' => 3, 'personName' => 'Guest Star', 'name' => 'Cop', 'sort' => 0, 'episodeId' => 99],
            ['id' => 14, 'peopleType' => 'Director', 'peopleId' => 4, 'personName' => 'Dee Ray', 'sort' => 0],
            ['id' => 15, 'peopleType' => 'Guest Star', 'peopleId' => 5, 'personName' => 'Not Read', 'sort' => 0],
        ]);

        self::assertSame([
            ['1', 'Ann Lee', 'actor', 'Ruth / Old Ruth', '/banners/characters/11.jpg'],
            ['2', 'Ben Cho', 'actor', 'Max', '/banners/person/2/primary.jpg'],
            ['4', 'Dee Ray', 'director', '', ''],
        ], array_map(static fn($credit): array => [$credit->personId, $credit->name, $credit->role, $credit->character, $credit->photoPath], $credits));
    }

    /** Each order's seasons take the poster the record names for that season type and number. */
    public function testEachOrdersSeasonsTakeTheirOwnPosters(): void
    {
        $record = ['seasons' => [
            ['number' => 1, 'type' => ['type' => 'official'], 'image' => 'https://artworks.thetvdb.com/banners/seasons/aired-1.jpg'],
            ['number' => 1, 'type' => ['type' => 'dvd'], 'image' => '/banners/seasons/dvd-1.jpg'],
            ['number' => 2, 'type' => ['type' => 'official']],
        ]];
        $orders = TvdbEpisodeMapper::orders($record);
        $page = ['data' => ['episodes' => [
            ['id' => 7, 'seasonNumber' => 1, 'number' => 1, 'image' => '/banners/episodes/9/7.jpg'],
            ['id' => 8, 'seasonNumber' => 2, 'number' => 1, 'image' => null],
        ]]];

        $aired = TvdbEpisodeMapper::list([$page], $orders[0]);
        $dvd = TvdbEpisodeMapper::list([$page], $orders[1]);

        self::assertSame(['/banners/seasons/aired-1.jpg', ''], array_map(static fn($season): string => $season->posterPath, $aired->seasons));
        self::assertSame('/banners/seasons/dvd-1.jpg', $dvd->seasons[0]->posterPath);
        self::assertSame(['/banners/episodes/9/7.jpg', ''], array_map(static fn($episode): string => $episode->stillPath, $aired->episodes));
    }
}
