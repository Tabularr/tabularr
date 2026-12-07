<?php

declare(strict_types=1);

namespace Tests\Integration\Presets;

use PHPUnit\Framework\Attributes\DataProvider;
use PresetSite\Accounts\Limit;
use PresetSite\Accounts\Limits;
use PresetSite\Accounts\Person;
use PresetSite\Api\PublicApi;
use PresetSite\Backup\Dump;
use PresetSite\Backup\WeeklyExport;
use PresetSite\Catalog\Catalog;
use PresetSite\Database\Database;
use PresetSite\Database\Schema;
use PresetSite\Drawings\DrawClient;
use PresetSite\Fetch\OpenedDump;
use PresetSite\Host\Hourly;
use PresetSite\Host\Nightly;
use PresetSite\Host\SiteLog;
use PresetSite\Host\Switches;
use PresetSite\Host\Weekly;
use PresetSite\Ratings\RateRefusal;
use PresetSite\Ratings\Ratings;
use PresetSite\Ratings\Scores;
use PresetSite\Ratings\Voids;
use PresetSite\Reviews\Blocks;
use Site\Http\Response;
use Tests\Support\Presets\CollectingMailSender;
use Tests\Support\Presets\MariaDbTestCase;
use Tests\Support\Presets\PresetHost;
use Tests\Unit\Presets\PresetPrivacyTest;

/**
 * Holds what people do with public presets over MariaDB: ratings, downloads, the list's orders, reports,
 * bursts, the limits, and what the host's jobs delete, dump, and export.
 *
 * The presets are rows of the test's own, because none of this depends on how one was drawn.
 */
final class CommunityOverMariaDbTest extends MariaDbTestCase
{
    /** One of Tabularr's own in the catalog of the tests. */
    private const string OWN = '00000002';

    private const string ONE = 'aaaa0001';
    private const string TWO = 'aaaa0002';

    protected function setUp(): void
    {
        parent::setUp();
        $this->host->open = true;
        $this->host->be('stranger');
        $this->publish(self::ONE, 'Filter One', 2002);
    }

    public function testARatingNeedsADownloadAndShowsFromFiveOn(): void
    {
        $this->host->be('operator-example');
        $page = $this->host->get($this->url());
        self::assertStringContainsString('I Use This in Tabularr', $page->body);
        self::assertStringNotContainsString('name="stars"', $page->body);
        self::assertStringContainsString('Copy or download it while you are signed in, or say that you use it in Tabularr', $this->rate('5')->body, 'A rating was taken without a download.');
        self::assertSame(0, $this->rowsIn('ratings'));

        $this->download();
        self::assertStringContainsString('name="stars"', $this->host->get($this->url())->body);
        self::assertSame($this->url(), $this->rate('4')->headers['Location'] ?? '');
        self::assertSame(['1001 aaaa0001 aaaa0001 4 2026-12-01 19:00:00'], $this->column("SELECT CONCAT_WS(' ', person, preset, community, stars, rated_at) FROM ratings"));
        self::assertStringContainsString('value="4" required checked', $this->host->get($this->url())->body);
        self::assertStringContainsString('Fewer than 5 ratings, so none shows', $this->host->get($this->url())->body);

        foreach (range(1, 3) as $number) {
            $this->rating($number, self::ONE, 5);
        }
        $this->countAgain(self::ONE);
        self::assertStringContainsString('Fewer than 5 ratings', $this->host->get($this->url())->body);
        $this->rating(4, self::ONE, 5);
        $this->countAgain(self::ONE);
        self::assertStringContainsString('4.8 of 5, from 5 ratings', $this->host->get($this->url())->body);
        self::assertStringContainsString('<b aria-hidden="true">4.8</b><span aria-hidden="true">(5)</span>', $this->host->get('/')->body);

        // It can be changed, and taken back.
        $this->rate('1');
        self::assertSame(['1'], $this->column('SELECT stars FROM ratings WHERE person = 1001'));
        self::assertSame(['5 21'], $this->column("SELECT CONCAT_WS(' ', ratings, stars) FROM totals"));
        $this->rate('');
        self::assertSame([], $this->column('SELECT stars FROM ratings WHERE person = 1001'));
        self::assertSame(['4 20'], $this->column("SELECT CONCAT_WS(' ', ratings, stars) FROM totals"));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function refusedRatings(): iterable
    {
        yield 'one’s own' => ['stranger', '', 'You cannot rate your own preset.'];
        yield 'a young GitHub account' => ['newcomer', '', 'Your GitHub account is younger than 30 days'];
        yield 'a blocked account' => ['operator-example', "INSERT INTO blocks VALUES (1001, '2026-11-01', 'spam', '')", 'This account cannot rate presets.'];
        yield 'a voided account' => ['operator-example', "INSERT INTO voids VALUES (1001, '2026-11-01')", 'Ratings of this account do not count.'];
    }

    public function testIUseThisInTabularrOpensTheRatingAndCountsNothing(): void
    {
        $this->host->be('operator-example');
        $page = $this->host->get($this->url() . '?from=tabularr')->body;
        self::assertStringContainsString('<b>You came from Tabularr.</b>', $page);
        self::assertStringNotContainsString('You came from Tabularr', $this->host->get($this->url())->body);

        self::assertSame(403, $this->host->post('/used/' . self::ONE, ['form' => 'not-the-token'])->status);
        self::assertSame(0, $this->rowsIn('person_downloads'));
        $used = $this->host->post('/used/' . self::ONE, ['form' => $this->host->formToken()]);
        self::assertSame([303, $this->url() . '#rating'], [$used->status, $used->headers['Location'] ?? '']);
        self::assertSame(1, $this->rowsIn('person_downloads'));
        self::assertSame(0, $this->downloads(), 'The app counted the save already.');
        $page = $this->host->get($this->url())->body;
        self::assertStringContainsString('name="stars"', $page);
        self::assertStringNotContainsString('I Use This in Tabularr', $page);
        self::assertSame(303, $this->rate('4')->status);
        self::assertSame(303, $this->host->post('/used/' . self::ONE, ['form' => $this->host->formToken()])->status, 'Saying it twice changes nothing.');
        self::assertSame(1, $this->rowsIn('person_downloads'));

        // Only who may rate it may say so: not its author, not of Tabularr's own, and not from a young account.
        $this->host->be('stranger');
        self::assertStringContainsString('You cannot rate your own preset.', $this->host->post('/used/' . self::ONE, ['form' => $this->host->formToken()])->body);
        self::assertStringContainsString('Presets that come with Tabularr are part of it', $this->host->post('/used/' . self::OWN, ['form' => $this->host->formToken()])->body);
        $this->host->be('newcomer');
        self::assertStringContainsString('younger than 30 days', $this->host->post('/used/' . self::ONE, ['form' => $this->host->formToken()])->body);
        self::assertSame(1, $this->rowsIn('person_downloads'));
    }

    #[DataProvider('refusedRatings')]
    public function testWhoCannotRate(string $login, string $sql, string $sentence): void
    {
        $this->host->be($login);
        $this->download();
        if ($sql !== '') {
            $this->admin->exec($sql);
        }
        self::assertStringContainsString($sentence, $this->host->get($this->url())->body);
        $answer = $this->rate('5');
        self::assertSame(422, $answer->status);
        self::assertStringContainsString($sentence, $answer->body);
        self::assertSame(0, $this->rowsIn('ratings'));
    }

    public function testAYoungAccountRatesOnceItIsThirtyDaysOld(): void
    {
        $this->host->be('newcomer');
        $this->download();
        $this->admin->exec("UPDATE people SET github_since = '2026-11-01' WHERE github_id = 3003");
        self::assertSame(303, $this->rate('5')->status);
        $this->admin->exec("UPDATE people SET github_since = '2026-11-02' WHERE github_id = 3003");
        self::assertSame(422, $this->rate('4')->status);
    }

    public function testAPresetOfTabularrsIsNeitherRatedNorCounted(): void
    {
        $this->host->be('operator-example');
        self::assertSame(200, $this->host->get('/p/' . self::OWN . '/filter-preset-a-template.json')->status);
        $this->host->post('/copied/' . self::OWN);
        self::assertStringContainsString('Presets that come with Tabularr are part of it, so they are not rated.', $this->rate('3', self::OWN)->body);
        self::assertSame([0, 0, 0], [$this->rowsIn('totals'), $this->rowsIn('ratings'), $this->rowsIn('person_downloads')]);
        $page = $this->host->get('/p/' . self::OWN . '/a-template')->body;
        foreach (['Your rating', 'ratings', 'Rate it', 'I Use This', 'ps-stars', 'Send to My Tabularr'] as $text) {
            self::assertStringNotContainsString($text, $page, $text);
        }
        self::assertDoesNotMatchRegularExpression('~\d downloads?\b~', $page);
        self::assertStringContainsString('Report this preset', $page, 'A report is about what a preset holds.');
    }

    public function testTheStepOfVersionSixDropsWhatTheWebsiteHeldOfTabularrsOwn(): void
    {
        $this->person(3003);
        $this->admin->exec("INSERT INTO ratings (person, preset, community, stars, rated_at) VALUES (3003, '" . self::OWN . "', NULL, 4, '2026-11-20'), (3003, '" . self::ONE . "', '" . self::ONE . "', 5, '2026-11-20')");
        $this->admin->exec("INSERT INTO person_downloads (person, preset, community) VALUES (3003, '" . self::OWN . "', NULL), (3003, '" . self::ONE . "', '" . self::ONE . "')");
        $this->admin->exec("INSERT INTO totals (preset, community, downloads, ratings, stars) VALUES ('" . self::OWN . "', NULL, 4, 1, 4), ('" . self::ONE . "', '" . self::ONE . "', 1, 1, 5)");
        $this->admin->exec("INSERT INTO bursts (kind, preset, community, author, found_at) VALUES ('preset', '" . self::OWN . "', NULL, NULL, '2026-11-20'), ('preset', '" . self::ONE . "', '" . self::ONE . "', NULL, '2026-11-20'), ('author', NULL, NULL, 2002, '2026-11-20')");
        $this->admin->exec("INSERT INTO reports (preset, community, made_at, reason, state) VALUES ('" . self::OWN . "', NULL, '2026-11-20', 'broken', 'open')");
        foreach (MariaDbTestCase::statements((string) file_get_contents(self::ROOT . '/presets/database/006-tabularrs-own-unrated.sql')) as $statement) {
            if (!str_starts_with($statement, 'INSERT INTO schema_versions')) {
                $this->admin->exec($statement);
            }
        }

        foreach (['ratings', 'person_downloads', 'totals'] as $table) {
            self::assertSame([self::ONE], $this->column("SELECT preset FROM {$table}"), $table);
        }
        self::assertSame(['author', 'preset'], $this->column('SELECT kind FROM bursts ORDER BY kind'));
        self::assertSame(1, $this->rowsIn('reports'));
    }

    public function testOnlyAFormOfTheSessionRates(): void
    {
        $this->host->be('operator-example');
        $this->download();
        $token  = $this->host->formToken();
        $before = $this->everything();
        self::assertSame(403, $this->host->post('/rate/' . self::ONE, ['stars' => '5'])->status);
        self::assertSame(403, $this->host->post('/rate/' . self::ONE, ['stars' => '5', 'form' => $token], ['origin' => 'https://evil.example'])->status);
        foreach (['0', '6', '5.0', '-1', 'x', ' 5'] as $stars) {
            self::assertSame(422, $this->host->post('/rate/' . self::ONE, ['stars' => $stars, 'form' => $token])->status, $stars);
        }
        self::assertSame(405, $this->host->get('/rate/' . self::ONE)->status);
        self::assertSame(404, $this->host->post('/rate/ffffffff', ['stars' => '5', 'form' => $token])->status);
        $this->host->be('');
        self::assertSame(403, $this->host->post('/rate/' . self::ONE, ['stars' => '5', 'form' => $token])->status);
        self::assertSame($before, $this->everything());
    }

    public function testSixtyRatingsADay(): void
    {
        $this->host->be('operator-example');
        $this->download();
        $token = $this->host->formToken();
        for ($i = 0; $i < 60; $i++) {
            self::assertSame(303, $this->host->post('/rate/' . self::ONE, ['stars' => (string) ($i % 5 + 1), 'form' => $token])->status);
        }
        $this->host->wait(60);
        self::assertStringContainsString('You rated 60 presets today.', $this->host->post('/rate/' . self::ONE, ['stars' => '1', 'form' => $token])->body);
        self::assertSame(['5'], $this->column('SELECT stars FROM ratings'));
        $this->host->wait(5 * 3_600);
        self::assertSame(303, $this->host->post('/rate/' . self::ONE, ['stars' => '1', 'form' => $token])->status);
    }

    /** The day of I Use This ends at midnight UTC, as its refusal says, and not a day after the first. */
    public function testSixtyIUseThisADayUntilMidnightUtc(): void
    {
        $ids = [];
        for ($i = 1; $i <= 61; $i++) {
            $ids[] = sprintf('aaab%04d', $i);
            $this->publish($ids[$i - 1], 'Filter ' . $i, 2002);
        }
        $this->host->be('operator-example');
        $token = $this->host->formToken();
        $this->host->wait(4 * 3_600 + 59 * 60);
        foreach (array_slice($ids, 0, 60) as $id) {
            self::assertSame(303, $this->host->post('/used/' . $id, ['form' => $token])->status);
        }
        $this->host->wait(59);
        self::assertSame('23:59:59', gmdate('H:i:s', $this->host->now));
        $refused = $this->host->post('/used/' . $ids[60], ['form' => $token]);
        self::assertSame(429, $refused->status);
        self::assertStringContainsString('after midnight UTC', $refused->body);
        $this->host->wait(1);
        self::assertSame(303, $this->host->post('/used/' . $ids[60], ['form' => $token])->status);
    }

    /**
     * Only the first I Use This of a preset counts toward the 60 of a day, because a second one, or one of a preset the
     * person can rate already, changes nothing.
     */
    public function testOnlyTheFirstIUseThisOfAPresetCountsTowardTheDay(): void
    {
        $this->publish(self::TWO, 'Filter Two', 2002);
        $this->host->be('operator-example');
        $token = $this->host->formToken();
        $this->download();
        for ($i = 0; $i < 61; $i++) {
            self::assertSame(303, $this->host->post('/used/' . self::ONE, ['form' => $token])->status, 'A download of it came first.');
        }
        self::assertSame([], $this->column("SELECT hits FROM limits WHERE what = 'used'"));

        // A minute later, so that the 120 pages a minute of an address are not what refuses.
        $this->host->wait(60);
        for ($i = 0; $i < 61; $i++) {
            self::assertSame(303, $this->host->post('/used/' . self::TWO, ['form' => $token])->status);
        }
        self::assertSame(['1'], $this->column("SELECT hits FROM limits WHERE what = 'used'"));
        self::assertSame(2, $this->rowsIn('person_downloads'));
    }

    public function testADownloadCountsOnceADayForEachAndIsRememberedForAPerson(): void
    {
        $this->host->be('');
        foreach (range(1, 3) as $ignored) {
            self::assertSame(200, $this->download()->status);
        }
        self::assertSame(1, $this->downloads());
        $this->host->address = '203.0.113.8';
        $this->download();
        self::assertSame(2, $this->downloads());
        // Every address of one IPv6 network is one.
        foreach (['2001:db8::1', '2001:db8::2:1', '2001:db8:0:0:ffff::1'] as $address) {
            $this->host->address = $address;
            $this->download();
        }
        self::assertSame(3, $this->downloads());
        self::assertSame(0, $this->rowsIn('person_downloads'));

        $this->host->be('operator-example');
        $this->host->address = '203.0.113.98';
        $this->download();
        self::assertSame(4, $this->downloads());
        $this->host->address = '203.0.113.99';
        $this->download();
        $this->copied();
        self::assertSame(4, $this->downloads(), 'A person counted at two addresses.');
        self::assertSame(['1001 aaaa0001'], $this->column("SELECT CONCAT_WS(' ', person, preset) FROM person_downloads"));
        $this->host->wait(86_400);
        $this->download();
        self::assertSame(5, $this->downloads());
        self::assertStringNotContainsString('203.0.113', $this->everything(), 'An address is kept as it is.');
    }

    public function testWhatIsNoDownload(): void
    {
        $this->host->be('');
        $this->host->agent = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';
        $this->download();
        $this->copied();
        $this->host->agent = 'Mozilla/5.0';
        $this->host->from  = 'cross-site';
        $this->download();
        $this->host->from = 'same-origin';
        self::assertSame(403, $this->host->post('/copied/' . self::ONE, [], ['origin' => 'https://evil.example'])->status);
        self::assertSame(403, $this->host->post('/copied/' . self::ONE, [], ['content-type' => 'text/plain'])->status);
        self::assertSame(404, $this->host->post('/copied/ffffffff')->status);
        $this->host->get($this->url());
        self::assertSame(0, $this->rowsIn('totals'));

        self::assertSame(204, $this->copied()->status);
        self::assertSame(200, $this->host->get('/p/' . self::ONE . '/1.json')->status);
        self::assertSame(1, $this->downloads(), 'A copy and a version are one download of a day.');
        $this->host->switches = new Switches(readOnly: true);
        $this->host->address  = '203.0.113.50';
        self::assertSame(200, $this->download()->status, 'Read only hands out no file.');
        self::assertSame(1, $this->downloads());
        self::assertSame('', $this->host->log(), 'Read only was left to the database.');
    }

    public function testADownloadThatCannotBeCountedIsADownload(): void
    {
        $this->admin->exec('RENAME TABLE totals TO totals_gone');
        $this->host->be('');
        self::assertSame(200, $this->download()->status);
        self::assertStringContainsString('A download was not counted. The database answered error 1146.', $this->host->log());
        self::assertSame(200, $this->host->get($this->url())->status);
    }

    public function testTheTwoListsSortNarrowAndSearch(): void
    {
        $this->publish(self::TWO, 'Another Filter', 2002, 'calm words', '2026-11-20 00:00:00');
        $this->publish('aaaa0003', 'Third Filter', 3003, 'loud', '2026-11-10 00:00:00');
        $this->admin->exec("UPDATE versions SET decided_at = '2026-11-25 00:00:00' WHERE preset = '" . self::ONE . "'");
        $this->admin->exec("INSERT INTO totals (preset, community, downloads, ratings, stars) VALUES ('aaaa0001', 'aaaa0001', 3, 5, 20), ('aaaa0002', 'aaaa0002', 9, 5, 5), ('aaaa0003', 'aaaa0003', 1, 4, 20)");
        $this->host->be('');

        // People's list is the one a visitor lands on, best rated first. Four ratings stand at the site's mean.
        self::assertSame(['Filter One', 'Third Filter', 'Another Filter'], $this->names('/'));
        self::assertSame(['Another Filter', 'Filter One', 'Third Filter'], $this->names('/?sort=downloads'));
        self::assertSame(['Another Filter', 'Third Filter', 'Filter One'], $this->names('/?sort=newest'));
        self::assertSame(['Filter One', 'Another Filter', 'Third Filter'], $this->names('/?sort=updated'));
        self::assertSame(['Another Filter', 'Filter One', 'Third Filter'], $this->names('/?sort=name'));

        // Tabularr's own are a list apart, by name or category alone, never ranked.
        self::assertSame(['A Template', 'A Template', 'A Template'], $this->names('/?from=tabularr'));
        self::assertSame(['A Template', 'A Template', 'A Template'], $this->names('/?from=tabularr&sort=rated&rating=4'));
        $own = $this->host->get('/?from=tabularr')->body;
        foreach (['Best rated', 'Most downloaded', '>Rating<', '>Updated<', 'ps-stars', 'ps-card-foot'] as $text) {
            self::assertStringNotContainsString($text, $own, $text);
        }

        self::assertSame(['Another Filter'], $this->names('/?q=WORDS+calm'));
        self::assertSame([], $this->names('/?q=calm+loud'));
        self::assertSame(['Third Filter'], $this->names('/?q=loud'));
        self::assertSame([], $this->names('/?q=%25'), 'A sign counts as any word.');
        $list = $this->host->get('/')->body;
        foreach (['and 3 that people made', '>From people <span>3</span>', '>Tabularr’s own <span>3</span>', '>Filters <span>3</span>', '>Styles <span>0</span>', '3 presets<', '>person-3003</a>', '>4 stars and up <span>1</span>', '>Not rated yet <span>1</span>', '>This week <span>1</span>', '>This month <span>3</span>'] as $text) {
            self::assertStringContainsString($text, $list);
        }
        self::assertStringContainsString('>Tabularr’s own <span>0</span>', $this->host->get('/?q=loud')->body, 'Each list is counted with the words.');
        self::assertStringContainsString('>Audio <span>1</span>', $this->withCategory('aaaa0003', 'Audio', '/'));

        // Rating and Updated narrow people's list, and a chip takes each away again.
        self::assertSame(['Filter One'], $this->names('/?rating=4'));
        self::assertSame(['Filter One'], $this->names('/?rating=3'));
        self::assertSame(['Third Filter'], $this->names('/?rating=none'));
        self::assertSame(['Filter One'], $this->names('/?updated=week'));
        self::assertSame(['Filter One', 'Third Filter', 'Another Filter'], $this->names('/?updated=month'));
        self::assertMatchesRegularExpression('~<a class="ps-chip" href="/" data-search>4 stars and up~', $this->host->get('/?rating=4')->body);
        self::assertMatchesRegularExpression('~<a class="ps-chip" href="/\?rating=4" data-search>Updated this week~', $this->host->get('/?rating=4&updated=week')->body);

        // What the release shown does not take whole drops out.
        self::assertStringContainsString('href="/?works=1" data-search>Tabularr 0.1.0-beta', $this->host->get('/')->body);
        $this->admin->exec("INSERT INTO release_results (preset, number, drawn_with, result, notes, facts, made_at) VALUES ('aaaa0001', 1, '0.1.0-beta', 'loses', '[]', '', '2026-12-01'), ('aaaa0002', 1, '0.1.0-beta', 'same', '[]', '', '2026-12-01'), ('aaaa0003', 1, '0.2.0', 'refused', '[]', '', '2026-12-01')");
        self::assertSame(['Another Filter', 'Third Filter'], $this->names('/?works=1&sort=name'));
        self::assertSame(['Another Filter', 'Filter One', 'Third Filter'], $this->names('/?sort=name'));
        self::assertStringContainsString('<input type="hidden" name="works" value="1">', $this->host->get('/?works=1')->body);
    }

    public function testAnAuthorsPageHoldsEverythingTheyShareAndNothingElse(): void
    {
        $this->publish(self::TWO, 'Another Filter', 2002, since: '2026-08-14 00:00:00');
        $this->publish('aaaa0003', 'Third Filter', 3003);
        $this->admin->exec("INSERT INTO totals (preset, community, downloads, ratings, stars) VALUES ('aaaa0001', 'aaaa0001', 3, 5, 20), ('aaaa0002', 'aaaa0002', 9, 5, 25), ('aaaa0003', 'aaaa0003', 40, 9, 45)");
        $this->host->be('');

        $page = $this->host->get('/by/stranger')->body;
        foreach (['<h1>stranger</h1>', '<b>2 presets</b>', '12 downloads', '4.5 average of 10 ratings', 'Sharing since August 2026'] as $text) {
            self::assertStringContainsString($text, $page);
        }
        self::assertSame(['Another Filter', 'Filter One'], $this->names('/by/stranger'));
        self::assertSame(['Another Filter', 'Filter One'], $this->names('/by/stranger?sort=name'));
        foreach (['/by/person-2004', '/by/strangers', '/by/stranger%0A', '/by/str%2Fanger', '/by/' . str_repeat('a', 40), '/by/%3Cb%3E', '/by/'] as $path) {
            self::assertSame(404, $this->host->get($path)->status, $path);
        }
        $this->admin->exec("UPDATE presets SET hidden_at = '2026-11-30' WHERE author = 3003");
        self::assertSame(404, $this->host->get('/by/person-3003')->status, 'A page with nothing public is none.');
    }

    /**
     * GitHub gives a login that a person gave up to someone else, and the website keeps the login it last saw. Of two
     * accounts that held one, the page is that of the one who signed in last, and never adds the two together.
     */
    public function testAnAuthorsPageIsOneAccountWhenTwoHeldItsLogin(): void
    {
        $this->publish(self::TWO, 'Another Filter', 3003);
        $this->admin->exec("UPDATE people SET last_day = '2026-06-01' WHERE github_id = 2002");
        $this->admin->exec("UPDATE people SET login = 'stranger' WHERE github_id = 3003");
        $this->host->be('');

        self::assertSame(['Another Filter'], $this->names('/by/stranger'));
        self::assertStringContainsString('<b>1 preset</b>', $this->host->get('/by/stranger')->body);
    }

    /**
     * An account whose login a later sign-in of another account took, in any case, is a former user on the cards, its
     * preset's page, its file, and the list for the app, so that nothing names the other person as its author.
     */
    public function testAnAccountWhoseLoginAnotherAccountTookIsAFormerUser(): void
    {
        $this->publish(self::TWO, 'Another Filter', 3003);
        $this->admin->exec("UPDATE people SET last_day = '2026-06-01' WHERE github_id = 2002");
        $this->admin->exec("UPDATE people SET login = 'Stranger' WHERE github_id = 3003");
        $this->host->be('');

        $gallery = $this->host->get('/')->body;
        self::assertStringContainsString('<span class="ps-by">by <a href="/by/Stranger">Stranger</a></span>', $gallery);
        self::assertStringContainsString('<span class="ps-by">by a former user</span>', $gallery);
        self::assertStringNotContainsString('/by/stranger', $gallery);
        $page = $this->host->get($this->url())->body;
        self::assertStringContainsString('<span>by a former user</span>', $page);
        self::assertStringNotContainsString('href="/by/', $page);
        $file = json_decode($this->download()->body, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('a former user', is_array($file) && is_array($file['source'] ?? null) ? $file['source']['author'] ?? null : null);
        $list = json_decode($this->host->get(PublicApi::LIST)->body, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($list);
        self::assertIsArray($list['presets']);
        self::assertSame([self::ONE => '', self::TWO => 'Stranger'], array_column($list['presets'], 'login', 'id'));
        self::assertSame([self::ONE => 'a former user', self::TWO => 'Stranger on GitHub'], array_column($list['presets'], 'author', 'id'));

        // Once the account signs in again with a login of its own, it is named again.
        $this->admin->exec("UPDATE people SET login = 'renamed-stranger', last_day = '2026-12-01' WHERE github_id = 2002");
        self::assertStringContainsString('by <a href="/by/renamed-stranger">renamed-stranger</a>', $this->host->get('/')->body);
    }

    /**
     * GitHub logins ignore case, so an author's address finds the login in any case, and leads to the address with the
     * login as GitHub writes it, which keeps one address for each account's page.
     */
    public function testAnAuthorsAddressInAnotherCaseLeadsToTheLoginAsGitHubWritesIt(): void
    {
        $this->host->be('');
        foreach (['/by/Stranger' => '/by/stranger', '/by/STRANGER?sort=name' => '/by/stranger?sort=name', '/by/sTrAnGeR?sort=nonsense' => '/by/stranger'] as $path => $to) {
            $answer = $this->host->get($path);
            self::assertSame([302, $to], [$answer->status, $answer->headers['Location'] ?? ''], $path);
        }
        self::assertSame(200, $this->host->get('/by/stranger')->status);

        $this->admin->exec("UPDATE people SET login = 'StRanger' WHERE github_id = 2002");
        self::assertSame([302, '/by/StRanger'], [$this->host->get('/by/stranger')->status, $this->host->get('/by/stranger')->headers['Location'] ?? '']);
        self::assertStringContainsString('<h1>StRanger</h1>', $this->host->get('/by/StRanger')->body);
        self::assertSame(404, $this->host->get('/by/strangers')->status);

        // Of two accounts that held the login in different cases, the address leads to the one that signed in last.
        $this->publish(self::TWO, 'Another Filter', 3003);
        $this->admin->exec("UPDATE people SET login = 'stranger', last_day = '2026-12-02' WHERE github_id = 3003");
        self::assertSame('/by/stranger', $this->host->get('/by/StRanger')->headers['Location'] ?? '');
        self::assertSame(['Another Filter'], $this->names('/by/stranger'));
    }

    public function testNothingOfItShowsWhileAccountsAreClosed(): void
    {
        $this->admin->exec("INSERT INTO totals (preset, community, downloads, ratings, stars) VALUES ('aaaa0001', 'aaaa0001', 3, 5, 25)");
        $this->host->be('operator-example');
        $operator             = $this->host->cookies;
        $this->host->open     = false;
        $this->host->cookies  = [];
        foreach (['/', '/?sort=rated', $this->url()] as $path) {
            self::assertDoesNotMatchRegularExpression('~downloads|rating|Report this|/report/|/copied/|Best rated~i', (string) preg_replace('~<(?:header|footer|meta).*?(?:</(?:header|footer)>|>)~s', '', $this->host->get($path)->body), $path);
        }
        self::assertSame(404, $this->host->get('/report/' . self::ONE)->status);
        self::assertSame(404, $this->host->post('/report/' . self::ONE, ['reason' => 'spam'])->status);
        self::assertSame(404, $this->host->post('/copied/' . self::ONE)->status);
        $this->download();
        self::assertSame(3, $this->downloads());

        $this->host->cookies = $operator;
        self::assertStringContainsString('Report this preset', $this->host->get($this->url())->body);
        self::assertSame(200, $this->host->get('/report/' . self::ONE)->status);
        self::assertStringContainsString('Best rated', $this->host->get('/')->body);
    }

    public function testAReportNeedsNoAccountAndThreeFromDifferentPeopleHide(): void
    {
        $this->host->be('');
        self::assertStringContainsString('href="/report/aaaa0001" rel="nofollow"', $this->host->get($this->url())->body);
        self::assertStringContainsString('What is wrong', $this->host->get('/report/' . self::ONE)->body);
        self::assertStringContainsString('It was reported', $this->report('203.0.113.1', ['reason' => 'spam', 'said' => 'It <sells>.', 'email' => 'person@example.com'])->body);
        self::assertStringContainsString('It was reported before', $this->report('203.0.113.1')->body);
        $this->report('203.0.113.2');
        // Two networks of one customer, and the same address written another way, are one.
        $this->report('2001:db8:1:1::1');
        self::assertSame(404, $this->host->get($this->url())->status, 'Three reports hide nothing.');
        $this->admin->exec("UPDATE presets SET hidden_at = NULL; DELETE FROM reports WHERE id > 1; ");
        $this->report('2001:db8:1:1::1');
        $this->report('2001:db8:1:2::1');
        $this->report('::ffff:203.0.113.1');
        self::assertSame(2, $this->rowsIn('reports'));
        self::assertSame(200, $this->host->get($this->url())->status, 'One person hid a preset.');

        $this->report('203.0.113.3');
        $hidden = $this->host->get($this->url());
        self::assertSame(404, $hidden->status);
        self::assertStringContainsString('This preset is hidden for now', $hidden->body);
        foreach (['/p/' . self::ONE . '/filter-preset-filter-one.json', '/p/' . self::ONE . '/1.json', '/preview/' . self::ONE . '/table'] as $path) {
            self::assertSame(404, $this->host->get($path)->status, $path);
        }
        self::assertStringNotContainsString('Filter One', $this->host->get('/')->body . $this->host->get('/?q=filter')->body);
        $database = new Database($this->host->config());
        $scores   = new Scores($database);
        $ratings  = new Ratings($database, $this->host->catalog(), $scores, new Voids($database, $scores, $this->host->now), new Blocks($database, $this->host->now), new Limits($database, $this->host->now), $this->host->now);
        self::assertSame(RateRefusal::Gone, $ratings->rate(new Person(1001, 'operator-example', '2015-03-04', '2026-12-01', '2026-12-01'), self::ONE, 5), 'A hidden preset is rated, whatever the page before it found.');
        self::assertSame(['2026-12-01 19:00:00'], $this->column('SELECT hidden_at FROM presets'));
        $this->host->be('operator-example');
        self::assertSame(404, $this->host->post('/rate/' . self::ONE, ['stars' => '5', 'form' => $this->host->formToken()])->status);
        $this->host->be('stranger');
        self::assertStringContainsString('It is hidden for now.', $this->host->get('/yours/' . self::ONE)->body);
        self::assertStringContainsString('Hidden for now', $this->host->get('/yours')->body);
        self::assertStringContainsString('"state": "hidden"', $this->host->get('/account/export.json')->body);
    }

    public function testAReportKeepsNoAddressAndLosesTheEmailWhenItIsClosed(): void
    {
        $this->host->be('');
        $this->report('203.0.113.1', ['reason' => 'logo', 'said' => 'Whose?', 'email' => 'person@example.com']);
        self::assertStringNotContainsString('203.0.113.1', $this->everything());
        self::assertSame(1, $this->rowsIn('report_keys'));
        $this->host->be('operator-example');
        $queue = $this->host->get('/review/reports')->body;
        foreach (['Filter One', 'It uses a company’s name or logo', 'Whose?', 'person@example.com', 'Remove every version', 'name="fine"'] as $text) {
            self::assertStringContainsString($text, $queue);
        }
        self::assertStringContainsString('>Review <span class="ps-count">1</span>', $this->host->get('/')->body);
        self::assertSame('/review/reports', $this->dismiss()->headers['Location'] ?? '');
        self::assertSame(['dismissed 2026-12-01 19:00:00 logo [] []'], $this->column("SELECT CONCAT(state, ' ', closed_at, ' ', reason, ' [', email, '] [', reporter, ']') FROM reports"), 'The email address or the scrambled address stayed.');
        self::assertSame(0, $this->rowsIn('report_keys'), 'The key that tells people apart stayed.');
        self::assertSame(['dismiss'], $this->column('SELECT what FROM decisions'));
        self::assertStringContainsString('Nothing is reported.', $this->host->get('/review/reports')->body);
    }

    public function testDismissingShowsAPresetAgainAndMarkingItKeepsIt(): void
    {
        $this->host->be('');
        $this->report('203.0.113.1');
        $this->report('203.0.113.2');
        $this->host->be('operator-example');
        $seen = $this->upTo();
        $this->report('203.0.113.3');
        self::assertStringContainsString('>Hidden</span>', $this->host->get('/review/reports')->body);
        self::assertSame(404, $this->report('203.0.113.4')->status);
        $this->dismiss($seen);
        self::assertSame(['dismissed', 'dismissed', 'open'], $this->column('SELECT state FROM reports ORDER BY id'), 'A report nobody read was closed.');
        $this->host->be('');
        self::assertSame(200, $this->host->get($this->url())->status, 'A dismissed preset is still hidden.');

        $this->host->be('operator-example');
        $this->dismiss(fields: ['fine' => '1']);
        self::assertSame(['1'], $this->column('SELECT is_fine FROM presets'));
        self::assertSame(['dismiss', 'dismiss', 'fine'], $this->column('SELECT what FROM decisions ORDER BY id'));
        $this->host->be('');
        foreach (['203.0.113.11', '203.0.113.12', '203.0.113.13', '203.0.113.14'] as $address) {
            $this->report($address);
        }
        self::assertSame(200, $this->host->get($this->url())->status, 'Reports hid a preset that was marked as fine.');
        $this->host->be('operator-example');
        self::assertStringContainsString('Marked as fine', $this->host->get('/review/reports')->body);
        $this->host->post('/review/reports/' . self::ONE . '/not-fine', ['form' => $this->host->formToken()]);
        self::assertSame(['0'], $this->column('SELECT is_fine FROM presets'));
        self::assertSame(422, $this->host->post('/review/reports/ffffffff/dismiss', ['form' => $this->host->formToken(), 'up_to' => '99'])->status);
        $this->host->be('');
        $this->report('203.0.113.15');
        self::assertSame(404, $this->host->get($this->url())->status);
    }

    public function testRemovingUpholdsTheReportsAndTheThirdBlocks(): void
    {
        foreach ([self::TWO, 'aaaa0003', 'aaaa0004'] as $id) {
            $this->publish($id, 'Filter ' . $id, 2002);
        }
        foreach ([self::ONE, self::TWO, 'aaaa0003'] as $index => $id) {
            $this->host->be('');
            $this->report('203.0.113.1', preset: $id);
            $this->host->be('operator-example');
            $ask = $this->host->get("/review/{$id}/remove")->body;
            self::assertStringContainsString('Its open report is upheld with it.', $ask);
            self::assertSame($index === 2, str_contains($ask, 'so the account is blocked'));
            self::assertSame(0, $this->rowsIn('blocks'));
            $this->host->post("/review/{$id}/remove", ['form' => $this->host->formToken(), 'reason' => 'copy', 'note' => 'Of mine.']);
        }
        self::assertSame(['upheld', 'upheld', 'upheld'], $this->column('SELECT state FROM reports'));
        self::assertSame(['uphold', 'uphold', 'uphold', 'block'], $this->column('SELECT what FROM decisions ORDER BY id'));
        self::assertSame(['2002 reports'], $this->column("SELECT CONCAT_WS(' ', person, reason) FROM blocks"));
        self::assertStringContainsString('3 presets removed after reports', $this->host->get('/review/people/2002')->body);
        self::assertSame(200, $this->host->get('/p/aaaa0004/filter-aaaa0004')->status, 'A preset nobody reported was removed with the account.');
        $this->host->be('stranger');
        self::assertStringContainsString('Reports of three of its presets were upheld.', $this->host->get('/account')->body);
        self::assertSame(403, $this->host->post('/report/aaaa0004', ['reason' => 'spam', 'form' => $this->host->formToken()])->status, 'A blocked account reported.');
    }

    public function testRemovingAPresetWithoutAReportUpholdsNothing(): void
    {
        $this->host->be('operator-example');
        $this->download();
        $this->rate('5');
        self::assertStringNotContainsString('upheld', $this->host->get('/review/' . self::ONE . '/remove')->body);
        $this->host->post('/review/' . self::ONE . '/remove', ['form' => $this->host->formToken(), 'reason' => 'copy']);
        self::assertSame(['remove'], $this->column('SELECT what FROM decisions'));
        self::assertSame([0, 0, 0], [$this->rowsIn('ratings'), $this->rowsIn('person_downloads'), $this->rowsIn('totals')], 'A removed preset kept what people did with it.');
        self::assertSame(1, $this->rowsIn('presets'));
    }

    public function testFiveReportsADayAndNoneFromElsewhere(): void
    {
        foreach (range(2, 7) as $number) {
            $this->publish("aaaa000{$number}", "Filter {$number}", 2002);
        }
        $this->host->be('');
        foreach (range(1, 5) as $number) {
            self::assertSame(200, $this->report('2001:db8:1:' . $number . '::1', preset: "aaaa000{$number}")->status);
        }
        self::assertSame(429, $this->report('2001:db8:1:99::1', preset: 'aaaa0006')->status);
        self::assertSame(5, $this->rowsIn('reports'));
        self::assertSame(200, $this->report('2001:db8:2::1', preset: 'aaaa0006')->status);
        $before = $this->rowsIn('reports');
        self::assertSame(403, $this->host->post('/report/aaaa0007', ['reason' => 'spam'], ['origin' => 'https://evil.example'])->status);
        self::assertSame(403, $this->host->post('/report/aaaa0007', ['reason' => 'spam'], ['sec-fetch-site' => 'cross-site'])->status);
        $this->host->be('stranger');
        self::assertSame(403, $this->host->post('/report/aaaa0007', ['reason' => 'spam'])->status, 'A signed-in report came without its token.');
        $this->host->be('');
        self::assertSame(404, $this->host->post('/report/ffffffff', ['reason' => 'spam'])->status);
        self::assertSame(422, $this->host->post('/report/aaaa0007', ['reason' => 'other'])->status);
        $this->host->switches = new Switches(readOnly: true);
        $refused = $this->host->post('/report/aaaa0007', ['reason' => 'spam']);
        self::assertSame(503, $refused->status);
        self::assertStringContainsString('read only at the moment', $refused->body, 'Read only was left to the database.');
        self::assertStringNotContainsString('<form class="ps-form" method="post"', $this->host->get('/report/aaaa0007')->body);
        self::assertSame($before, $this->rowsIn('reports'));
    }

    public function testAReportOfTabularrsOwnHidesNothing(): void
    {
        $this->host->be('');
        foreach (['203.0.113.1', '203.0.113.2', '203.0.113.3', '203.0.113.4'] as $address) {
            $this->report($address, preset: self::OWN);
        }
        self::assertSame(200, $this->host->get('/p/' . self::OWN . '/a-template')->status);
        $this->host->be('operator-example');
        $queue = $this->host->get('/review/reports')->body;
        self::assertStringContainsString('It comes with Tabularr, so reports hide nothing.', $queue);
        self::assertStringNotContainsString('Remove every version', $queue);
        self::assertSame(303, $this->dismiss(preset: self::OWN)->status);
        self::assertSame(['dismiss 00000002 A Template'], $this->column("SELECT CONCAT_WS(' ', what, preset, name) FROM decisions"));
        self::assertStringContainsString('href="/p/00000002"', $this->host->get('/review/log')->body);
    }

    public function testAStrangersReportIsShownAsText(): void
    {
        $this->host->be('');
        $this->report('203.0.113.1', ['reason' => 'other', 'said' => "<script>alert(1)</script>\u{202E}x", 'email' => "o'x@example.com"]);
        $this->host->be('operator-example');
        $queue = $this->host->get('/review/reports')->body;
        self::assertStringNotContainsString('<script>alert', $queue);
        self::assertStringContainsString('U+202E', $queue);
        self::assertStringNotContainsString('mailto:', $queue);
    }

    public function testTheReviewersOwnPathsAreTheOperatorsAlone(): void
    {
        $this->report('203.0.113.1');
        $this->host->be('stranger');
        $token  = $this->host->formToken();
        $before = $this->everything();
        foreach (['/review/reports', '/review/ratings'] as $path) {
            self::assertSame(404, $this->host->get($path)->status);
        }
        $posts = ['/review/reports/' . self::ONE . '/dismiss', '/review/reports/' . self::ONE . '/not-fine', '/review/people/2002/void', '/review/people/2002/unvoid'];
        foreach ($posts as $path) {
            self::assertSame(404, $this->host->post($path, ['form' => $token, 'up_to' => '99', 'fine' => '1'])->status, $path);
        }
        $this->host->be('operator-example');
        $before = $this->everything();
        foreach ($posts as $path) {
            self::assertSame(403, $this->host->post($path, ['up_to' => '99', 'fine' => '1'])->status, $path);
            self::assertSame(405, $this->host->get($path)->status, $path);
        }
        $token                = $this->host->formToken();
        $this->host->switches = new Switches(readOnly: true);
        foreach ($posts as $path) {
            self::assertSame(503, $this->host->post($path, ['form' => $token, 'up_to' => '99'])->status, $path);
        }
        self::assertSame($before, $this->everything());
    }

    public function testVoidingCountsTheScoreAgainAndOutlivesTheAccount(): void
    {
        $this->host->be('operator-example');
        foreach (range(1, 6) as $number) {
            $this->rating($number, self::ONE, $number === 1 ? 1 : 5);
        }
        $this->countAgain(self::ONE);
        self::assertSame(['6 26'], $this->column("SELECT CONCAT_WS(' ', ratings, stars) FROM totals ORDER BY ratings"));
        self::assertStringContainsString('Void its ratings', $this->host->get('/review/people/9001')->body);
        $this->host->post('/review/people/9001/void', ['form' => $this->host->formToken()]);
        self::assertSame(['5 25'], $this->column("SELECT CONCAT_WS(' ', ratings, stars) FROM totals ORDER BY ratings"));
        $page = $this->host->get('/review/people/9001')->body;
        self::assertStringContainsString('They do not count.', $page);
        self::assertStringContainsString('Ratings voided', $this->host->get('/review/people')->body);
        $this->nightWork();
        self::assertSame(['5 25'], $this->column("SELECT CONCAT_WS(' ', ratings, stars) FROM totals ORDER BY ratings"), 'The night counted what was voided.');

        $this->admin->exec('DELETE FROM people WHERE github_id = 9001');
        self::assertSame(['9001'], $this->column('SELECT person FROM voids'));
        $this->person(9001);
        $this->rating(1, self::ONE, 1);
        $this->countAgain(self::ONE);
        self::assertSame(['5 25'], $this->column("SELECT CONCAT_WS(' ', ratings, stars) FROM totals WHERE preset = '" . self::ONE . "'"), 'A new account of the same person counts.');
        $this->host->post('/review/people/9001/unvoid', ['form' => $this->host->formToken()]);
        self::assertSame(['6 26'], $this->column("SELECT CONCAT_WS(' ', ratings, stars) FROM totals WHERE preset = '" . self::ONE . "'"));
        self::assertSame(['void', 'unvoid'], $this->column('SELECT what FROM decisions ORDER BY id'));
        self::assertSame(0, $this->rowsIn('voids'));
    }

    public function testAVoidedPersonIsTold(): void
    {
        $this->admin->exec("INSERT INTO voids VALUES (2002, '2026-11-30 10:00:00')");
        self::assertStringContainsString('Since 2026-11-30 the ratings of this account do not count', $this->host->get('/account')->body);
        self::assertStringContainsString('Its GitHub number stays for as long as that holds.', $this->host->get('/account/delete')->body);
        self::assertStringContainsString('"ratings_void_since": "2026-11-30 10:00:00"', $this->host->get('/account/export.json')->body);
        $this->host->be('operator-example');
        self::assertStringNotContainsString('do not count', $this->host->get('/account')->body);
    }

    public function testTheNightListsBurstsAndNothingElse(): void
    {
        // Seven in an hour, and one a minute later than that.
        foreach (range(1, 7) as $number) {
            $this->rating($number, self::ONE, 5, gmdate('Y-m-d H:i:s', PresetHost::NOW - 7_200 + $number * 60));
        }
        $this->rating(8, self::ONE, 5, gmdate('Y-m-d H:i:s', PresetHost::NOW - 7_200 + 61 * 60 + 1));
        self::assertStringContainsString('Bursts of ratings: 0.', $this->nightWork());
        $this->admin->exec("UPDATE ratings SET rated_at = '" . gmdate('Y-m-d H:i:s', PresetHost::NOW - 7_200 + 61 * 60) . "' WHERE person = 9008");
        self::assertStringContainsString('Bursts of ratings: 1.', $this->nightWork());
        self::assertSame(['hour aaaa0001 8'], $this->bursts());
        $this->host->be('operator-example');
        $page = $this->host->get('/review/ratings')->body;
        foreach (['8 accounts rated it within an hour', 'Filter One', 'person-9008', 'GitHub account from 2017-01-08'] as $text) {
            self::assertStringContainsString($text, $page);
        }
        self::assertStringContainsString('>Ratings <span class="ps-count">1</span>', $page);

        // A voided account is not listed, and a month later none of it is.
        $this->admin->exec("INSERT INTO voids VALUES (9001, '2026-12-01')");
        $this->nightWork();
        self::assertSame([], $this->bursts());
        $this->admin->exec('DELETE FROM voids');
        $this->host->wait(31 * 86_400);
        $this->nightWork();
        self::assertSame([], $this->bursts());
    }

    public function testTheNightListsAccountsOfOneWeekAndTheSameFewOnOneAuthor(): void
    {
        foreach (range(1, 5) as $number) {
            $this->rating($number, self::ONE, 5, "2026-11-2{$number} 00:00:00");
            $this->admin->exec("UPDATE people SET github_since = '2026-06-0" . ($number + 1) . "' WHERE github_id = 900{$number}");
        }
        $this->nightWork();
        self::assertSame(['week aaaa0001 5'], $this->bursts());
        $this->admin->exec("UPDATE people SET github_since = '2026-07-01' WHERE github_id = 9005");
        $this->nightWork();
        self::assertSame([], $this->bursts());

        $this->admin->exec('DELETE FROM ratings');
        foreach ([self::TWO, 'aaaa0003', 'aaaa0004'] as $id) {
            $this->publish($id, 'Filter ' . $id, 2002);
            foreach (range(1, 3) as $number) {
                $this->rating($number, $id, 5, "2026-11-1{$number} 0" . substr($id, -1) . ':00:00');
            }
        }
        $this->nightWork();
        self::assertSame(['author 2002 3'], $this->bursts());
        $this->host->be('operator-example');
        self::assertStringContainsString('3 accounts rated three or more presets of this author, and little else', $this->host->get('/review/ratings')->body);
        self::assertStringContainsString('"kind": "author"', $this->exportOf('stranger'), 'An author is not told what is kept of them.');
        // Someone who rates everything rates this author too.
        foreach (range(1, 4) as $number) {
            $this->publish("bbbb000{$number}", "Other {$number}", 3003);
            $this->rating(1, "bbbb000{$number}", 5, "2026-11-2{$number} 00:00:00");
        }
        $this->nightWork();
        self::assertSame([], $this->bursts());
    }

    public function testAnAddressAsksForAHundredAndTwentyPagesAMinute(): void
    {
        $this->host->be('');
        for ($i = 0; $i < 60; $i++) {
            $this->host->address = $i % 2 === 0 ? '2001:db8::1' : '2001:db8::2';
            self::assertSame(200, $this->host->get('/')->status);
            self::assertSame(404, $this->host->get('/nothing')->status);
        }
        $answer = $this->host->get('/');
        self::assertSame([429, '60', 'no-store'], [$answer->status, $answer->headers['Retry-After'] ?? '', $answer->headers['Cache-Control'] ?? '']);
        self::assertStringContainsString('more than 120 pages in a minute', $answer->body);
        self::assertSame(429, $this->host->post('/sign-in')->status);
        self::assertSame(429, $this->download()->status);
        // A drawing is a part of a page, and GitHub's message is signed.
        self::assertSame(200, $this->host->get('/preview/' . self::ONE . '/table')->status);
        self::assertSame(403, $this->host->post('/github/webhook', [], ['content-type' => 'application/json'])->status);
        $this->host->address = '2001:db8:0:1::1';
        self::assertSame(200, $this->host->get('/')->status);
        $this->host->address = '2001:db8::1';
        $this->host->wait(60);
        self::assertSame(200, $this->host->get('/')->status);
    }

    public function testWithoutAnAnswerOfTheDatabaseOrWhileReadOnlyNobodyIsHeldBack(): void
    {
        $this->host->be('');
        $this->host->switches = new Switches(readOnly: true);
        for ($i = 0; $i < 125; $i++) {
            $this->host->get('/nothing');
        }
        self::assertSame(200, $this->host->get('/')->status);
        $this->host->switches = new Switches();
        $this->admin->exec('RENAME TABLE limits TO limits_gone');
        self::assertSame(200, $this->host->get('/')->status);
    }

    public function testTheHourForgetsWhatIsCountedNoLonger(): void
    {
        $limits = new Limits(new Database($this->host->config()), $this->host->now);
        foreach (Limit::cases() as $limit) {
            $limits->allowsAddress($limit, '203.0.113.77');
        }
        $kept = fn(): array => $this->column('SELECT DISTINCT what FROM limits ORDER BY what');
        self::assertCount(count(Limit::cases()), $kept());
        $this->host->wait(60);
        $this->hour();
        self::assertNotContains('page', $kept());
        self::assertContains('sign-in', $kept());
        $this->host->wait(3_600);
        $this->hour();
        self::assertSame(['collection', 'download', 'rating', 'report', 'save', 'submission', 'used'], $kept());
        // 2026-12-01 19:00 UTC, so five hours later is another day.
        $this->host->wait(4 * 3_600);
        $this->hour();
        self::assertSame([0, 0], [$this->rowsIn('limits'), $this->rowsIn('limit_keys')], 'A scrambled address or the key of a day is kept longer than the day.');
    }

    public function testDeletingAnAccountTakesItsRatingsAndCountsAgain(): void
    {
        $this->host->be('operator-example');
        $this->download();
        $this->rate('1');
        foreach (range(1, 5) as $number) {
            $this->rating($number, self::ONE, 5);
        }
        $this->countAgain(self::ONE);
        self::assertSame(['6 26'], $this->column("SELECT CONCAT_WS(' ', ratings, stars) FROM totals"));
        self::assertStringContainsString('"stars": 1', $this->host->get('/account/export.json')->body);
        self::assertStringContainsString('Your ratings go too', $this->host->get('/account/delete')->body);
        $this->host->post('/account/delete', ['form' => $this->host->formToken('/account/delete'), 'sure' => '1']);
        self::assertSame(['5 25'], $this->column("SELECT CONCAT_WS(' ', ratings, stars) FROM totals"));
        self::assertSame(0, $this->rowsIn('person_downloads'));
    }

    public function testAPresetThatIsDeletedTakesEverythingAboutIt(): void
    {
        $this->host->be('operator-example');
        $this->download();
        $this->rate('5');
        $this->report('203.0.113.1');
        $this->admin->exec("INSERT INTO bursts (kind, preset, community, found_at) VALUES ('hour', 'aaaa0001', 'aaaa0001', '2026-12-01')");
        $this->host->be('stranger');
        $this->host->post('/yours/' . self::ONE . '/delete', ['form' => $this->host->formToken(), 'sure' => '1']);
        foreach (['presets', 'ratings', 'person_downloads', 'totals', 'reports', 'report_keys', 'bursts'] as $table) {
            self::assertSame(0, $this->rowsIn($table), $table);
        }
    }

    public function testTheNightDeletesOldReportsAndCountsAgain(): void
    {
        $this->report('203.0.113.1');
        $this->report('203.0.113.2');
        $this->admin->exec("UPDATE reports SET state = 'dismissed', closed_at = '2025-12-01 18:59:59', reporter = '' WHERE id = 1");
        $this->admin->exec("INSERT INTO totals (preset, community, downloads, ratings, stars) VALUES ('aaaa0001', 'aaaa0001', 4, 99, 99) ON DUPLICATE KEY UPDATE ratings = 99");
        $this->admin->exec("INSERT INTO report_keys (preset, secret) VALUES ('00000001', 'x')");
        self::assertStringContainsString('and 1 old reports.', $this->nightWork());
        self::assertSame(['2'], $this->column('SELECT id FROM reports'));
        self::assertSame(['aaaa0001'], $this->column('SELECT preset FROM report_keys'));
        self::assertSame(['4 0 0'], $this->column("SELECT CONCAT_WS(' ', downloads, ratings, stars) FROM totals"));
        $this->admin->exec("UPDATE reports SET state = 'dismissed', closed_at = '2025-12-01 19:00:01'");
        self::assertStringContainsString('and 0 old reports.', $this->nightWork());
    }

    public function testTheNightsBackupHoldsEverythingButWhatLastsADay(): void
    {
        $this->fill();
        $this->writeHost();
        $this->expectOutputRegex('/Backup: presets-2026-12-01\.sql\.gz, [\d,]+ bytes\./');
        self::assertSame(0, Nightly::run($this->tree, $this->host->now));
        $file = $this->tree . '/' . Dump::FOLDER . '/presets-2026-12-01.sql.gz';
        $text = implode('', gzfile($file) ?: []);
        $dump = OpenedDump::open($file);
        self::assertInstanceOf(OpenedDump::class, $dump, is_string($dump) ? $dump : '');
        self::assertSame([], $dump->problems());
        $tables = $this->column('SHOW TABLES');
        self::assertSame([count($tables), Schema::VERSION, 1], [$dump->tables(), $dump->version(), $dump->public()]);
        $kept = array_sum(array_map(fn(string $table): int => in_array($table, Dump::EMPTY, true) ? 0 : $this->rowsIn($table), $tables));
        self::assertSame($kept, $dump->rows());
        foreach (Dump::EMPTY as $table) {
            self::assertGreaterThan(0, in_array($table, ['bursts', 'burst_people', 'drafts', 'draft_drawings', 'sign_ins'], true) ? 1 : $this->rowsIn($table), "{$table} was empty, so this shows nothing.");
            self::assertStringNotContainsString("INSERT INTO `{$table}`", $text);
        }
        self::assertStringNotContainsString((string) $this->column('SELECT secret FROM limit_keys')[0], $text, 'A backup holds the key of a scrambled address.');
        self::assertStringNotContainsString((string) $this->column('SELECT secret FROM report_keys')[0], $text);
        self::assertStringNotContainsString((string) $this->column('SELECT reporter FROM reports')[0], $text, 'A backup holds a scrambled address.');
        if (PHP_OS_FAMILY !== 'Windows') {
            self::assertSame(0o600, fileperms($file) & 0o777);
        }

        // It goes back in whole.
        $this->admin->exec("UPDATE reports SET reporter = ''");
        $before = $this->everythingBut(Dump::EMPTY);
        foreach ($tables as $table) {
            $this->admin->exec("SET FOREIGN_KEY_CHECKS = 0; DROP TABLE `{$table}`");
        }
        foreach (explode(";\n", $text) as $statement) {
            if (trim($statement) !== '') {
                $this->admin->exec($statement);
            }
        }
        self::assertSame($before, $this->everythingBut(Dump::EMPTY));
        self::assertSame($tables, $this->column('SHOW TABLES'));
        $this->host->cookies = [];
        self::assertSame(200, $this->host->get($this->url())->status);
        self::assertSame(303, $this->host->signIn('operator-example')->status, 'Nobody can sign in after a repair.');
    }

    public function testFourteenNightsAreKeptAndAHalfWrittenOneIsNot(): void
    {
        $this->writeHost();
        $folder = $this->tree . '/' . Dump::FOLDER;
        mkdir($folder);
        file_put_contents($folder . '/presets-2026-11-01.sql.gz.part', 'half');
        file_put_contents($folder . '/notes.txt', 'mine');
        for ($night = 0; $night < 16; $night++) {
            Nightly::run($this->tree, $this->host->now + $night * 86_400);
        }
        $names = Dump::names($folder);
        self::assertSame([14, 'presets-2026-12-03.sql.gz', 'presets-2026-12-16.sql.gz', 'presets-2026-12-16.sql.gz'], [count($names), $names[0], $names[13], Dump::newest($this->tree)]);
        self::assertSame(['notes.txt'], array_values(array_diff(scandir($folder) ?: [], ['.', '..'], $names)));

        touch($this->tree . '/private/READ-ONLY');
        self::assertSame(0, Nightly::run($this->tree, $this->host->now + 20 * 86_400));
        self::assertSame($names, Dump::names($folder), 'A backup of a website that is read only replaced an older one.');
        self::expectOutputRegex('/read only, so nothing was deleted, and no backup replaces an older one/');
    }

    public function testAFailedBackupIsSaid(): void
    {
        $this->writeHost();
        file_put_contents($this->tree . '/' . Dump::FOLDER, 'a file where the folder goes');
        self::assertSame(1, @Nightly::run($this->tree, $this->host->now));
        self::assertStringContainsString('There is no backup of this night.', $this->host->log());
        self::expectOutputRegex('/There is no backup of this night\./');
    }

    public function testTheWeeksExportHoldsWhatIsPublicWithItsAuthorAndItsLicense(): void
    {
        $this->publish(self::TWO, 'Left Behind', null);
        $this->publish('aaaa0003', 'Hidden One', 2002);
        $this->publish('aaaa0004', 'Not Approved', 2002);
        $this->admin->exec("UPDATE presets SET hidden_at = '2026-12-01' WHERE id = 'aaaa0003'; UPDATE presets SET public_number = NULL WHERE id = 'aaaa0004'");
        $this->admin->exec("INSERT INTO reports (preset, community, made_at, reason, said, email, reporter, state) VALUES ('aaaa0001', 'aaaa0001', '2026-12-01', 'spam', 'a word of a reporter', 'person@example.com', 'x', 'open')");
        $this->writeHost();
        $before = $this->everything();
        $this->expectOutputRegex("/Exported 2 presets\\./");
        self::assertSame(0, Weekly::run($this->tree, $this->host->now));
        self::assertSame($before, $this->everything());
        $folder = $this->tree . '/' . WeeklyExport::FOLDER . '/presets-2026-12-01';
        $list   = json_decode((string) file_get_contents($folder . '/presets.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($list);
        self::assertIsArray($list['presets']);
        self::assertSame([
            'id' => self::ONE, 'kind' => 'filter', 'name' => 'Filter One', 'category' => 'Video', 'description' => 'It finds.', 'author' => 'stranger', 'license' => 'CC0-1.0', 'version' => 1, 'approved_at' => '2026-11-01 00:00:00',
            'made_with' => 'Tabularr 0.1.0-beta', 'page' => 'https://presets.tabularr.com/p/aaaa0001/filter-one', 'file' => 'filter/aaaa0001-filter-one.json', 'bytes' => 22, 'sha256' => hash('sha256', '{"name": "Filter One"}'),
        ], $list['presets'][0]);
        self::assertSame(['aaaa0001', 'aaaa0002'], array_column($list['presets'], 'id'));
        self::assertSame(['aaaa0001' => 'stranger', 'aaaa0002' => 'a former user'], array_column($list['presets'], 'author', 'id'));
        self::assertSame('{"name": "Filter One"}', (string) file_get_contents($folder . '/filter/aaaa0001-filter-one.json'));
        self::assertStringNotContainsString('person@example.com', (string) file_get_contents($folder . '/presets.json'));
        self::assertStringNotContainsString('2002', (string) file_get_contents($folder . '/presets.json'));

        // What is deleted is in no later export, and four weeks are kept.
        $this->admin->exec("DELETE FROM presets WHERE id = 'aaaa0001'");
        for ($week = 0; $week < 6; $week++) {
            Weekly::run($this->tree, $this->host->now + $week * 7 * 86_400);
        }
        $names = WeeklyExport::names(dirname($folder));
        self::assertSame(['presets-2026-12-15', 'presets-2026-12-22', 'presets-2026-12-29', 'presets-2027-01-05'], $names);
        self::assertFileDoesNotExist(dirname($folder) . '/presets-2026-12-15/filter/aaaa0001-filter-one.json');
        touch($this->tree . '/private/READ-ONLY');
        self::assertSame(0, Weekly::run($this->tree, $this->host->now + 99 * 86_400));
        self::assertSame($names, WeeklyExport::names(dirname($folder)));
    }

    public function testTheMailNamesReportsToo(): void
    {
        $this->report('203.0.113.1', ['reason' => 'spam', 'said' => 'a word of a reporter', 'email' => 'person@example.com']);
        $this->report('203.0.113.2');
        $mails = new CollectingMailSender();
        self::assertStringStartsWith('A mail was sent.', $this->hour($mails));
        $text = (string) base64_decode($mails->mails[0]->body(), true);
        self::assertSame('1 preset is reported', $mails->mails[0]->subject);
        self::assertStringContainsString('https://presets.tabularr.com/review/reports', $text);
        foreach (['a word', 'person@example', 'Filter One', 'stranger'] as $said) {
            self::assertStringNotContainsString($said, $text);
        }
        $this->host->wait(3_600);
        self::assertStringStartsWith('No mail was due.', $this->hour($mails));
        $this->report('203.0.113.3');
        self::assertStringStartsWith('A mail was sent.', $this->hour($mails), 'A later report of the same preset is not mailed.');
    }

    /** A column or a table that keeps something of a person has to be on the page about privacy. */
    public function testEveryTableIsOnThePageAboutPrivacy(): void
    {
        $named = PresetPrivacyTest::OF_NOBODY;
        foreach (PresetPrivacyTest::KEPT as $row) {
            array_push($named, ...$row['tables']);
        }
        $named = array_values(array_unique($named));
        sort($named);
        self::assertSame($this->column('SHOW TABLES'), $named);
    }

    /**
     * A server may start each connection without autocommit, and then a change made alone, such as the count of
     * a limit, would be gone when the request ends. The connection turns autocommit on.
     */
    public function testAChangeMadeAloneStaysOnAServerThatStartsWithoutAutocommit(): void
    {
        $grants = implode("\n", $this->column('SHOW GRANTS'));
        if (preg_match('/\bSUPER\b|ALL PRIVILEGES ON \*\.\*/', $grants) !== 1) {
            self::markTestSkipped('The user that may change tables cannot set autocommit for the server, which needs SUPER.');
        }
        $this->admin->exec('SET GLOBAL autocommit = 0');
        try {
            $database = new Database($this->host->config());
            (new Limits($database, PresetHost::NOW))->allowsAddress(Limit::Download, '203.0.113.9', 'aaaa0001');
            unset($database);
        } finally {
            $this->admin->exec('SET GLOBAL autocommit = 1');
        }

        self::assertSame(['1'], $this->column("SELECT hits FROM limits WHERE what = 'download'"));
    }

    /** Makes a public preset of a person, or of nobody. */
    private function publish(string $id, string $name, ?int $author, string $search = '', string $since = '2026-11-01 00:00:00'): void
    {
        if ($author !== null) {
            $this->person($author);
        }
        $by   = $author === null ? 'NULL' : (string) $author;
        $json = '{"name": "' . $name . '"}';
        $this->admin->exec("INSERT INTO presets (id, kind, author, made_at, public_number, public_since) VALUES ('{$id}', 'filter', {$by}, '2026-10-30', 1, '{$since}')");
        $this->admin->exec("INSERT INTO versions (preset, number, state, name, category, description, words, license, made_with, json, json_hash, facts, sent_at, search, drawn_with, decided_at) VALUES ('{$id}', 1, 'approved', '{$name}', 'Video', 'It finds.', '', 'CC0-1.0', 'Tabularr 0.1.0-beta', '{$json}', '', '{}', '2026-10-30', LOWER('{$name}\n{$search}'), '0.1.0-beta', '{$since}')");
        $this->admin->exec("INSERT INTO drawings (preset, number, drawn_with, name, html) VALUES ('{$id}', 1, '0.1.0-beta', 'table', '<p>It\\'s \"drawn\" \\\\ here;\n</p>')");
    }

    private function person(int $id): void
    {
        $this->admin->exec("INSERT IGNORE INTO people VALUES ({$id}, 'person-{$id}', '" . ($id > 9_000 ? '20' . (9 + $id - 9_000) . '-01-0' . ($id - 9_000) : '2019-11-12') . "', '2026-11-01', '2026-12-01')");
    }

    /** Has a made up person rate a preset. */
    private function rating(int $number, string $preset, int $stars, string $at = '2026-11-15 00:00:00'): void
    {
        $this->person(9_000 + $number);
        $this->admin->exec('INSERT INTO ratings (person, preset, community, stars, rated_at) VALUES (' . (9_000 + $number) . ", '{$preset}', (SELECT id FROM presets WHERE id = '{$preset}'), {$stars}, '{$at}') ON DUPLICATE KEY UPDATE stars = VALUES(stars)");
    }

    private function countAgain(string $preset): void
    {
        (new Scores(new Database($this->host->config())))->count($preset);
    }

    private function url(): string
    {
        return '/p/' . self::ONE . '/filter-one';
    }

    private function download(): Response
    {
        return $this->host->get('/p/' . self::ONE . '/filter-preset-filter-one.json');
    }

    private function copied(): Response
    {
        return $this->host->post('/copied/' . self::ONE);
    }

    private function downloads(): int
    {
        return (int) ($this->column("SELECT downloads FROM totals WHERE preset = '" . self::ONE . "'")[0] ?? 0);
    }

    private function rate(string $stars, string $preset = self::ONE): Response
    {
        return $this->host->post('/rate/' . $preset, ['stars' => $stars, 'form' => $this->host->formToken()]);
    }

    /**
     * Reports a preset as someone who is not signed in.
     *
     * @param array<string, string> $fields
     */
    private function report(string $address, array $fields = ['reason' => 'spam'], string $preset = self::ONE): Response
    {
        [$cookies, $before]  = [$this->host->cookies, $this->host->address];
        $this->host->cookies = [];
        $this->host->address = $address;
        $answer              = $this->host->post('/report/' . $preset, $fields);
        $this->host->cookies = $cookies;
        $this->host->address = $before;

        return $answer;
    }

    private function upTo(): string
    {
        return preg_match('/name="up_to" value="(\d+)"/', $this->host->get('/review/reports')->body, $m) === 1 ? $m[1] : '';
    }

    /**
     * @param array<string, string> $fields
     */
    private function dismiss(string $upTo = '', array $fields = [], string $preset = self::ONE): Response
    {
        return $this->host->post('/review/reports/' . $preset . '/dismiss', $fields + ['form' => $this->host->formToken(), 'up_to' => $upTo === '' ? $this->upTo() : $upTo]);
    }

    /**
     * The names a list shows, in order.
     *
     * @return list<string>
     */
    private function names(string $path): array
    {
        preg_match_all('~<h3><a href="[^"]*">([^<]*)</a></h3>~', $this->host->get($path)->body, $m);

        return $m[1];
    }

    private function withCategory(string $id, string $category, string $path): string
    {
        $this->admin->exec("UPDATE versions SET category = '{$category}' WHERE preset = '{$id}'");

        return $this->host->get($path)->body;
    }

    private function exportOf(string $login): string
    {
        $this->host->be($login);
        $body = $this->host->get('/account/export.json')->body;
        $this->host->be('operator-example');

        return $body;
    }

    /**
     * @return list<string>
     * @phpstan-impure
     */
    private function bursts(): array
    {
        return $this->column("SELECT CONCAT_WS(' ', kind, COALESCE(preset, author), (SELECT COUNT(*) FROM burst_people p WHERE p.burst = b.id)) FROM bursts b ORDER BY id");
    }

    private function nightWork(): string
    {
        return Nightly::work(new Database($this->host->config()), $this->host->config(), $this->host->catalog(), $this->host->now);
    }

    private function hour(CollectingMailSender $mails = new CollectingMailSender()): string
    {
        $database = new Database($this->host->config());
        $log      = new SiteLog($this->tree, $this->host->now);

        return Hourly::work($database, $this->host->config(), $mails, new DrawClient($this->host->config(), $this->tree, $database, $this->host->draws, $log, $this->host->now), Catalog::fromArray($this->tree, $this->host->catalogData()), $log, $this->host->now);
    }

    /** Puts something into every table. */
    private function fill(): void
    {
        $this->host->be('operator-example');
        $this->download();
        $this->rate('5');
        $this->report('203.0.113.1', ['reason' => 'other', 'said' => "It's \"odd\" \\ here;\nand\ttwo – lines 🎬"]);
        $this->admin->exec("INSERT INTO decisions (made_at, what, person, preset, number, name) VALUES ('2026-12-01', 'approve', 2002, 'aaaa0001', 1, 'Filter One')");
        $this->admin->exec("INSERT INTO blocks VALUES (7007, '2026-12-01', 'spam', '')");
        $this->admin->exec("INSERT INTO voids VALUES (7008, '2026-12-01')");
        $this->admin->exec("INSERT INTO site_values VALUES ('release', '0.1.0-beta')");
        $this->admin->exec("INSERT INTO release_results (preset, number, drawn_with, result, notes, facts, made_at) VALUES ('aaaa0001', 1, '0.1.0-beta', 'same', '[]', '', '2026-12-01')");
    }

    /**
     * @param list<string> $but
     */
    private function everythingBut(array $but): string
    {
        $text = '';
        foreach (array_diff($this->column('SHOW TABLES'), $but) as $table) {
            $rows  = $this->admin->query("SELECT * FROM `{$table}`");
            $text .= $table . json_encode($rows === false ? [] : $rows->fetchAll(\PDO::FETCH_ASSOC), JSON_THROW_ON_ERROR) . "\n";
        }

        return $text;
    }
}
