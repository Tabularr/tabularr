<?php

declare(strict_types=1);

namespace Tests\Unit\Presets;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PresetSite\Accounts\Address;
use PresetSite\Accounts\Limit;
use PresetSite\Accounts\SignIn;
use PresetSite\Catalog\Entry;
use PresetSite\Catalog\Kind;
use PresetSite\Catalog\Published;
use PresetSite\Catalog\Query;
use PresetSite\Catalog\Sort;
use PresetSite\Http\WebRequest;
use PresetSite\Ratings\Downloads;
use PresetSite\Ratings\Score;
use PresetSite\Reports\Report;
use PresetSite\Reports\ReportReason;
use PresetSite\Submissions\License;
use PresetSite\View\GalleryView;
use PresetSite\View\Pager;
use PresetSite\View\ShareView;
use PresetSite\View\Stars;
use Site\Http\Request;

/**
 * Holds what people do on the preset website to its rules, without a database: whose address counts as one,
 * how scores sort, what counts as a download, and what a report takes.
 */
final class PresetCommunityTest extends TestCase
{
    /** @return iterable<string, array{string, string, string}> */
    public static function addresses(): iterable
    {
        yield 'IPv4' => ['203.0.113.7', '203.0.113.7', '203.0.113.7'];
        yield 'IPv4 written as IPv6' => ['::ffff:203.0.113.7', '203.0.113.7', '203.0.113.7'];
        yield 'one address of a network' => ['2001:db8:1:2:3:4:5:6', '2001:db8:1:2::', '2001:db8:1::'];
        yield 'another of the same network' => ['2001:db8:1:2:ffff::1', '2001:db8:1:2::', '2001:db8:1::'];
        yield 'another network of the same customer' => ['2001:db8:1:fff::1', '2001:db8:1:fff::', '2001:db8:1::'];
        yield 'another customer' => ['2001:db8:2:2::1', '2001:db8:2:2::', '2001:db8:2::'];
        yield 'with a zone' => ['fe80::1%eth0', 'fe80::', 'fe80::'];
        yield 'no address' => ['', '', ''];
    }

    #[DataProvider('addresses')]
    public function testAnAddressCountsAsItsNetwork(string $address, string $network, string $customer): void
    {
        self::assertSame($network, Address::counted($address, Limit::Page->prefix()));
        self::assertSame($customer, Address::counted($address, Limit::Report->prefix()));
        self::assertSame($customer, Address::counted($address, Limit::Download->prefix()));
        self::assertSame($customer, Address::counted($address, Limit::Save->prefix()));
    }

    public function testEachLimitIsWhatThePagesSay(): void
    {
        $limits = [];
        foreach (Limit::cases() as $limit) {
            $limits[$limit->value] = [$limit->most(), $limit->seconds()];
            self::assertSame(0, 86_400 % $limit->seconds());
        }
        self::assertSame(['sign-in' => [10, 3_600], 'preview' => [30, 3_600], 'submission' => [3, 86_400], 'collection' => [3, 86_400], 'rating' => [60, 86_400], 'used' => [60, 86_400], 'report' => [5, 86_400], 'page' => [120, 60], 'download' => [1, 86_400], 'save' => [1, 86_400]], $limits);
    }

    public function testARatingShowsFromFiveOn(): void
    {
        self::assertFalse((new Score(0, 4, 20))->isShown());
        self::assertTrue((new Score(0, 5, 20))->isShown());
        self::assertSame('4.6', (new Score(0, 12, 55))->average());
        self::assertSame('', (new Score())->average());
        self::assertSame(['0 downloads', '1 download', '1,234 downloads'], array_map(static fn(int $downloads): string => (new Score($downloads))->downloadsText(), [0, 1, 1_234]));
    }

    /** A card that reads 4.0 is in 4 stars and up, and one that reads 3.9 is not, whatever the digits after. */
    public function testTheRatingFilterTakesTheAverageACardShows(): void
    {
        foreach ([[new Score(0, 25, 99), '4.0', true, true], [new Score(0, 20, 79), '4.0', true, true], [new Score(0, 25, 98), '3.9', false, true], [new Score(0, 25, 74), '3.0', false, true], [new Score(0, 25, 73), '2.9', false, false]] as [$score, $shown, $isFour, $isThree]) {
            self::assertSame($shown, $score->average());
            self::assertSame([$isFour, $isThree, false], [GalleryView::rates($score, '4'), GalleryView::rates($score, '3'), GalleryView::rates($score, 'none')], $shown);
        }
        self::assertTrue(GalleryView::rates(new Score(0, 4, 20), 'none'));
    }

    public function testOneOfFiveStarsDoesNotBeatFortyOfNearlyFive(): void
    {
        $mean = 4.0;
        $many = new Score(0, 40, 188);
        $five = new Score(0, 5, 25);
        self::assertGreaterThan($five->weighted($mean), $many->weighted($mean));
        self::assertEqualsWithDelta((10 * 4.0 + 188) / 50, $many->weighted($mean), 0.0001);
        self::assertSame($mean, (new Score(0, 4, 20))->weighted($mean), 'A rating that does not show moves a preset.');
        self::assertLessThan($mean, (new Score(0, 5, 5))->weighted($mean));
    }

    public function testEachOrder(): void
    {
        $entries = [
            new Entry('00000001', Kind::Filter, 'b', 'Video', new Score(3, 5, 25), true, '2026-11-01 00:00:00', '2026-11-20 00:00:00'),
            new Entry('00000002', Kind::Filter, 'A', 'Video', new Score(9, 5, 5), true, '2026-11-02 00:00:00', '2026-11-02 00:00:00'),
            new Entry('00000003', Kind::Filter, 'c10', 'Audio'),
            new Entry('00000004', Kind::Filter, 'c9', 'Video', new Score(3)),
        ];
        $names = static fn(Sort $sort): array => array_map(static fn(Entry $entry): string => $entry->name, $sort->apply($entries, 3.0));
        self::assertSame(['A', 'b', 'c9', 'c10'], $names(Sort::Name));
        self::assertSame(['c10', 'A', 'b', 'c9'], $names(Sort::Category));
        self::assertSame(['b', 'c9', 'c10', 'A'], $names(Sort::Rated));
        self::assertSame(['A', 'b', 'c9', 'c10'], $names(Sort::Downloads));
        self::assertSame(['A', 'b', 'c9', 'c10'], $names(Sort::Newest));
        self::assertSame(['b', 'A', 'c9', 'c10'], $names(Sort::Updated));
    }

    public function testStarsAreGoldFromFiveRatingsAndAHalfStarIsDrawnHalf(): void
    {
        self::assertSame('<span class="ps-few">No ratings yet</span>', Stars::starsHtml(new Score()));
        self::assertSame('<span class="ps-few">Under 5 ratings</span>', Stars::starsHtml(new Score(0, 4, 20)));
        $stars = Stars::starsHtml(new Score(0, 10, 42));
        self::assertStringContainsString('aria-label="4.2 of 5, from 10 ratings"', $stars);
        self::assertSame(['on', 'on', 'on', 'on', 'off'], self::starClasses($stars), 'Stars round to the nearest half.');
        self::assertSame(['on', 'on', 'on', 'on', 'half'], self::starClasses(Stars::starsHtml(new Score(0, 10, 43))));
        self::assertSame(['on', 'on', 'on', 'on', 'half'], self::starClasses(Stars::starsHtml(new Score(0, 10, 45))));
        self::assertSame(['on', 'off', 'off', 'off', 'off'], self::starClasses(Stars::starsHtml(new Score(0, 5, 5))));
        self::assertStringContainsString('<b aria-hidden="true">4.5</b><span aria-hidden="true">(10)</span>', Stars::starsHtml(new Score(0, 10, 45)));
    }

    public function testACardSaysWhenItWasUpdatedForTwoWeeksAndThenItsVersion(): void
    {
        $now = (int) strtotime('2026-12-01 19:00:00 UTC');
        self::assertSame('Updated today', Stars::when('2026-12-01 08:00:00', 3, $now));
        self::assertSame('Updated yesterday', Stars::when('2026-11-30 12:00:00', 3, $now));
        self::assertSame('Updated 14 days ago', Stars::when('2026-11-17 12:00:00', 3, $now));
        self::assertSame('Version 3', Stars::when('2026-11-16 12:00:00', 3, $now));
        self::assertSame('Version 1', Stars::when('', 1, $now));
    }

    /**
     * @return list<string>
     */
    private static function starClasses(string $html): array
    {
        preg_match_all('~<span class="(on|half|off)" aria-hidden="true">~', $html, $m);

        return $m[1];
    }

    public function testAVisitorIsOfferedWhatTheySee(): void
    {
        self::assertSame([Sort::Name, Sort::Category], Sort::offered(false));
        self::assertSame(['Best rated', 'Most downloaded', 'Newest', 'Recently updated', 'Name', 'Category'], array_map(static fn(Sort $sort): string => $sort->label(), Sort::offered(true)));
        $request = new Request('GET', '/', ['sort' => 'rated', 'works' => '1', 'q' => 'b a b', 'rating' => '4', 'updated' => 'week']);
        self::assertSame('/?q=b%20a%20b', Query::parse($request)->url(), 'Without people’s list there is Tabularr’s own alone, by name.');
        self::assertSame('/?q=b%20a%20b&rating=4&updated=week&works=1', Query::parse($request, true)->url(), 'Best rated is people’s own order.');
        self::assertSame('/?q=b%20a%20b&from=tabularr', Query::parse($request, true)->withList(false)->url());
        self::assertSame('/?q=b%20a%20b&from=tabularr&sort=category', Query::parse(new Request('GET', '/', ['from' => 'tabularr', 'sort' => 'category', 'q' => 'b a b']), true)->url());
        self::assertSame('/?q=b%20a%20b&from=tabularr', Query::parse(new Request('GET', '/', ['from' => 'tabularr', 'sort' => 'rated', 'rating' => '4', 'q' => 'b a b']), true)->url(), 'Tabularr’s own are never ranked.');
        self::assertSame(['b', 'a'], Query::parse($request)->words);
        self::assertSame('/?q=b%20a%20b&rating=4&updated=week', Query::parse($request, true)->withWorks(false)->url());
        self::assertCount(12, Query::parse(new Request('GET', '/', ['q' => implode(' ', range(10, 40))]))->words);
    }

    /** @return iterable<string, array{array<string, string>, string, bool}> */
    public static function downloads(): iterable
    {
        yield 'a browser' => [['user-agent' => 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 Chrome/140.0 Safari/537.36', 'sec-fetch-site' => 'same-origin'], 'GET', true];
        yield 'an address typed in' => [['user-agent' => 'Mozilla/5.0', 'sec-fetch-site' => 'none'], 'GET', true];
        yield 'a browser that says neither' => [[], 'GET', true];
        yield 'a phone by its maker' => [['user-agent' => 'Mozilla/5.0 (Linux; Android 11; CUBOT NOTE) Chrome/140.0'], 'GET', true];
        yield 'another site’s page' => [['sec-fetch-site' => 'cross-site'], 'GET', false];
        yield 'another host of the domain' => [['sec-fetch-site' => 'same-site'], 'GET', false];
        yield 'a look without the file' => [[], 'HEAD', false];
        foreach (['Googlebot/2.1 (+http://www.google.com/bot.html)', 'Mozilla/5.0 (compatible; bingbot/2.0)', 'GPTBot/1.1', 'CCBot/2.0', 'Baiduspider/2.0', 'Yahoo! Slurp', 'facebookexternalhit/1.1', 'ia_archiver', 'SomeCrawler/1'] as $agent) {
            yield $agent => [['user-agent' => $agent], 'GET', false];
        }
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('downloads')]
    public function testADownloadIsAPersons(array $headers, string $method, bool $counts): void
    {
        self::assertSame($counts, Downloads::counts(new WebRequest(new Request($method, '/p/00000001/x.json'), [], [], $headers)));
    }

    /** @return iterable<string, array{array<string, string>, string|null}> */
    public static function reports(): iterable
    {
        yield 'a reason alone' => [['reason' => 'spam'], null];
        yield 'with everything' => [['reason' => 'other', 'said' => "It sells.\r\nTwice.", 'email' => 'person@example.com'], null];
        yield 'no reason' => [['said' => 'It sells.'], 'Choose what is wrong.'];
        yield 'another reason' => [['reason' => 'none'], 'Choose what is wrong.'];
        yield 'something else without a word' => [['reason' => 'other', 'said' => ' '], 'Say what is wrong in the text.'];
        yield 'too long' => [['reason' => 'spam', 'said' => str_repeat('ä', 1_001)], 'The text takes at most 1,000 characters.'];
        yield 'as long as it takes' => [['reason' => 'spam', 'said' => str_repeat('ä', 1_000)], null];
        yield 'no email address' => [['reason' => 'spam', 'email' => 'person at example'], 'That is no email address. It can be left out.'];
        yield 'two lines of email' => [['reason' => 'spam', 'email' => "person@example.com\nBcc: x@example.com"], 'That is no email address. It can be left out.'];
        yield 'a long email address' => [['reason' => 'spam', 'email' => str_repeat('a', 60) . '@' . str_repeat('b.', 110) . 'example'], 'That is no email address. It can be left out.'];
    }

    /**
     * @param array<string, string> $fields
     */
    #[DataProvider('reports')]
    public function testWhatAReportTakes(array $fields, ?string $problem): void
    {
        self::assertSame($problem, Report::fromRequest(new WebRequest(new Request('POST', '/report/00000001'), $fields))->problem());
    }

    public function testTheListSaysWhereAnAuthorsNameIsFrom(): void
    {
        self::assertSame('tabularr-team on GitHub', new Published('tabularr-team', License::Zero, 1)->author(), 'A name that anyone can choose reads as the project’s.');
        self::assertSame('a former user', new Published('', License::Zero, 1)->author());
    }

    public function testEachReasonHasItsOwnSentence(): void
    {
        $sentences = array_map(static fn(ReportReason $reason): string => $reason->sentence(), ReportReason::cases());
        self::assertSame($sentences, array_unique($sentences));
    }

    public function testASignInLeadsBackToAPreset(): void
    {
        self::assertSame('/p/0123abcd', SignIn::leadsTo('/p/0123abcd'));
        foreach (['/p/0123abcd/name', '/p/0123abc', '/p/0123abcd?x=1', '//p/0123abcd', '/report/0123abcd'] as $path) {
            self::assertSame('/account', SignIn::leadsTo($path));
        }
    }

    public function testALongListLinksToThePagesAroundTheOneShown(): void
    {
        $labels = static fn(int $page, int $found): array => array_map(static fn(array $link): string => $link['label'], (new Pager('/x', $page, $found, 50))->links());
        self::assertSame([], $labels(1, 50));
        self::assertSame(['1', '2'], $labels(1, 51));
        self::assertSame(['1', '7', '8', '9', '10', '11', '12', '13', '100'], $labels(10, 5_000));
    }

    public function testALinkToTheListSaysWhatItIs(): void
    {
        self::assertSame(['https://presets.tabularr.com/', ''], [ShareView::site('x')->url, ShareView::site('x')->picture]);
    }
}
