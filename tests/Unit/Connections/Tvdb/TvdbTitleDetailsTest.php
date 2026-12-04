<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Tvdb;

use App\Config\Model\MediaKind;
use App\Connections\Tvdb\TvdbTitleDetails;
use App\MetadataProvider\Details\DetailRole;
use App\MetadataProvider\Details\LinkSite;
use App\MetadataProvider\Details\ProviderRelease;
use App\MetadataProvider\Details\ProviderTrailer;
use App\MetadataProvider\Models\MetadataProviderCredit;
use PHPUnit\Framework\TestCase;

/**
 * TheTVDB's Detailed fields read from made-up records: the four people roles, a link that is no
 * address, a release in a country TheTVDB codes by alpha-3, and the people of one episode.
 */
final class TvdbTitleDetailsTest extends TestCase
{
    public function testTheFourRolesComeFromTheLongRecordInSortOrderEachOnceARole(): void
    {
        $record = ['characters' => [
            ['id' => 9, 'peopleId' => 3, 'personName' => 'Host Person', 'peopleType' => 'Host', 'sort' => 4, 'personImgURL' => 'https://artworks.thetvdb.com/banners/person/3/a.jpg'],
            ['id' => 2, 'peopleId' => 1, 'personName' => 'Creator Person', 'peopleType' => 'Creator', 'sort' => 1],
            ['id' => 3, 'peopleId' => 1, 'personName' => 'Creator Person', 'peopleType' => 'Showrunner', 'sort' => 2],
            ['id' => 4, 'peopleId' => 1, 'personName' => 'Creator Person', 'peopleType' => 'Creator', 'sort' => 3],
            ['id' => 5, 'peopleId' => 2, 'personName' => 'Producer Person', 'peopleType' => 'Executive Producer', 'sort' => 5],
            ['id' => 6, 'peopleId' => 4, 'personName' => 'Guest Host', 'peopleType' => 'Host', 'sort' => 0, 'episodeId' => 77],
            ['id' => 7, 'peopleId' => 5, 'personName' => 'An Actor', 'peopleType' => 'Actor', 'sort' => 0],
            ['id' => 8, 'peopleId' => 0, 'personName' => 'No Id', 'peopleType' => 'Creator', 'sort' => 0],
        ]];

        $people = TvdbTitleDetails::read($record, MediaKind::Series, 'Show', true)->people;

        self::assertSame(
            ['1 creator', '1 showrunner', '3 host', '2 executive_producer'],
            array_map(static fn(MetadataProviderCredit $credit): string => $credit->personId . ' ' . $credit->role, $people),
        );
        self::assertSame(DetailRole::Host->value, $people[2]->role);
        self::assertNotSame('', $people[2]->photoPath);
        self::assertSame([], TvdbTitleDetails::read($record, MediaKind::Series, 'Show', false)->people);
    }

    public function testATrailerKeepsItsLinkOnlyWhenItIsAnAddress(): void
    {
        $record = ['trailers' => [
            ['name' => 'Official Trailer', 'url' => 'https://www.youtube.com/watch?v=abc', 'language' => 'ENG'],
            ['name' => 'Script', 'url' => 'javascript:alert(1)', 'language' => 'eng'],
            ['name' => 'Spaced', 'url' => 'https://example.com/a b', 'language' => 'eng'],
            ['name' => 'No Link', 'language' => 'eng'],
        ]];

        self::assertEquals(
            [new ProviderTrailer('Official Trailer', 'https://www.youtube.com/watch?v=abc', 'eng')],
            TvdbTitleDetails::read($record, MediaKind::Series, 'Show', false)->trailers,
        );
    }

    public function testAReleaseNamesItsCountryByTheAlpha2CodeAndAnUnknownCountryIsLeftOut(): void
    {
        $record = ['releases' => [
            ['country' => 'usa', 'date' => '2001-02-03', 'detail' => 'Festival'],
            ['country' => 'global', 'date' => '2001-01-01'],
            ['country' => 'zzz', 'date' => '2001-01-01'],
            ['country' => 'gbr', 'date' => 'soon'],
        ]];

        self::assertEquals(
            [new ProviderRelease('US', '2001-02-03', null, 'Festival'), new ProviderRelease('', '2001-01-01')],
            TvdbTitleDetails::read($record, MediaKind::Movie, 'Film', false)->releases,
        );
        self::assertSame([], TvdbTitleDetails::read($record, MediaKind::Series, 'Show', false)->releases);
    }

    public function testEachSiteKeepsItsFirstAddressAndABareAccountBecomesOne(): void
    {
        $record = ['remoteIds' => [
            ['id' => 'GameOfThrones', 'sourceName' => 'Facebook'],
            ['id' => 'https://www.facebook.com/other', 'sourceName' => 'Facebook'],
            ['id' => 'not a site', 'sourceName' => 'Official Website'],
            ['id' => '@GoT', 'sourceName' => 'Twitter'],
            ['id' => 'tt0944947', 'sourceName' => 'IMDB'],
        ]];

        self::assertSame(
            [LinkSite::Facebook->value => 'https://www.facebook.com/GameOfThrones', LinkSite::Twitter->value => 'https://x.com/GoT'],
            TvdbTitleDetails::read($record, MediaKind::Series, 'Show', false)->links,
        );
    }

    /**
     * The source names and values below are what TheTVDB answered on 2026-11-29: it names X as
     * "X (Twitter)" and YouTube as "Youtube", and a YouTube handle keeps its "@", because
     * youtube.com/@name is the handle's page and youtube.com/name is another address.
     */
    public function testTheSourceNamesTheTvdbAnswersFindTheirSitesAndAYouTubeHandleKeepsItsAt(): void
    {
        $record = ['remoteIds' => [
            ['id' => 'DowntonAbbey', 'sourceName' => 'X (Twitter)', 'type' => 6],
            ['id' => '@LastWeekTonight', 'sourceName' => 'Youtube', 'type' => 11],
            ['id' => 'SuccessionTV', 'sourceName' => 'Reddit', 'type' => 7],
        ]];

        self::assertSame(
            [
                LinkSite::Twitter->value => 'https://x.com/DowntonAbbey',
                LinkSite::YouTube->value => 'https://www.youtube.com/@LastWeekTonight',
                LinkSite::Reddit->value  => 'https://www.reddit.com/r/SuccessionTV',
            ],
            TvdbTitleDetails::read($record, MediaKind::Series, 'Show', false)->links,
        );
    }
}
