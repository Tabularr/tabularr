<?php

declare(strict_types=1);

namespace Tests\Integration\Presets;

use PresetSite\Api\PublicApi;
use PresetSite\Catalog\Catalog;
use PresetSite\Collections\Collections;
use PresetSite\Database\Database;
use PresetSite\Drawings\DrawClient;
use PresetSite\Host\Hourly;
use PresetSite\Host\SiteLog;
use PresetSite\View\CollectionView;
use Site\Http\Response;
use Tests\Support\Presets\CollectingMailSender;
use Tests\Support\Presets\MariaDbTestCase;

/**
 * Holds collections over MariaDB: sending one, the review, its page with Copy All, the list for the app, what leaves
 * it, and what its author deletes.
 */
final class CollectionsOverMariaDbTest extends MariaDbTestCase
{
    private const string ONE = 'aaaa0001';
    private const string TWO = 'aaaa0002';

    /** One of Tabularr's own in the catalog of the tests. */
    private const string OWN = '00000003';

    protected function setUp(): void
    {
        parent::setUp();
        $this->host->open = true;
        $this->host->be('stranger');
        $this->publish(self::ONE, 'Filter One');
        $this->publish(self::TWO, 'Filter Two');
    }

    public function testACollectionIsSentReviewedAndShown(): void
    {
        $id = $this->send('A 4K Library', 'What I use for 4K.', "https://presets.tabularr.com/p/" . self::ONE . "/filter-one\n/p/" . self::OWN . "/a-template\n" . self::TWO . "\n" . self::ONE);
        self::assertSame(['waiting'], $this->column('SELECT state FROM collections'));
        self::assertSame([self::ONE, self::OWN, self::TWO], $this->column('SELECT preset FROM collection_presets ORDER BY position'), 'An address, an id, in order, once each.');
        self::assertSame(404, $this->host->get("/c/{$id}/a-4k-library")->status, 'It shows before it was looked at.');
        self::assertStringContainsString('Waits for approval', $this->host->get('/collections/new')->body);

        $this->host->be('operator-example');
        $review = $this->host->get('/review/collections')->body;
        foreach (['A 4K Library', 'by stranger', '>Collections <span class="ps-count">1</span>', 'href="/p/' . self::OWN . '"'] as $text) {
            self::assertStringContainsString($text, $review);
        }
        self::assertSame(303, $this->decide($id, 'approve')->status);
        self::assertSame(['collect'], $this->column('SELECT what FROM decisions'));

        $this->host->be('');
        self::assertSame(302, $this->host->get("/c/{$id}")->status);
        $page = $this->host->get("/c/{$id}/a-4k-library");
        self::assertSame(200, $page->status);
        foreach (['<h1>A 4K Library</h1>', '3 presets', '2 filters and 1 style', 'href="/by/stranger"', CollectionView::COPY_ALL, 'data-send="collection/' . $id . '"', '>Filter Two</a></h3>'] as $text) {
            self::assertStringContainsString($text, $page->body);
        }
        preg_match('~<pre id="ps-bundle" hidden>(.*?)</pre>~s', $page->body, $m);
        $bundle = $this->bundleOf(html_entity_decode($m[1] ?? '', ENT_QUOTES | ENT_HTML5));
        self::assertSame(['id' => $id, 'name' => 'A 4K Library', 'by' => 'stranger', 'url' => 'https://presets.tabularr.com/c/' . $id . '/a-4k-library'], $bundle['collection']);
        self::assertCount(3, $bundle['presets']);
        self::assertSame('Filter One', $bundle['presets'][0]['name'] ?? '');
        self::assertSame([self::ONE, self::OWN, self::TWO], array_column(array_column($bundle['presets'], 'source'), 'id'), 'Copy All gives each file as Copy for import does.');

        self::assertStringContainsString('<a class="ps-tile" href="/c/' . $id . '/a-4k-library">', $this->host->get('/')->body);
        self::assertStringNotContainsString('ps-tile', $this->host->get('/?kind=filter')->body, 'A narrowed list shows no collections.');
        self::assertStringContainsString('A 4K Library', $this->host->get('/collections')->body);

        $list = $this->listed(PublicApi::LIST);
        self::assertSame([['id' => $id, 'name' => 'A 4K Library', 'description' => 'What I use for 4K.', 'author' => 'stranger', 'login' => 'stranger', 'presets' => [self::ONE, self::OWN, self::TWO], 'url' => '/c/' . $id . '/a-4k-library']], $list['collections']);
        self::assertSame([[$id], [$id]], array_column($list['presets'], 'collections'));
        $one = $this->listed('/api/2/collections/' . $id . '.json');
        self::assertSame([self::ONE, self::OWN, self::TWO], array_column($one['presets'], 'id'));
        self::assertSame(['{"name": "Filter One"}', true], [$one['presets'][0]['file'] ?? '', $one['presets'][1]['own'] ?? false]);
    }

    public function testWhatACollectionTakes(): void
    {
        $refused = fn(string $name, string $description, string $presets): string => strip_tags($this->post($name, $description, $presets)->body);

        self::assertStringContainsString('No public preset is at nothing-here, /p/ffffffff/gone.', $refused('Mine', 'Mine.', self::ONE . "\nnothing-here\n/p/ffffffff/gone"));
        self::assertStringContainsString('A collection holds at least 2 presets.', $refused('Mine', 'Mine.', self::ONE . "\n" . self::ONE));
        self::assertStringContainsString('A collection holds at most 24 presets.', $refused('Mine', 'Mine.', implode("\n", $this->many(25))));
        self::assertStringContainsString('because it reads as from or approved by someone', $refused('Official Picks', 'Mine.', self::ONE . "\n" . self::TWO));
        self::assertStringContainsString('The description is missing.', $refused('Mine', '', self::ONE . "\n" . self::TWO));
        self::assertSame(0, $this->rowsIn('collections'));

        $this->admin->exec("UPDATE presets SET hidden_at = '2026-11-30' WHERE id = '" . self::TWO . "'");
        self::assertStringContainsString('No public preset is at ' . self::TWO, $refused('Mine', 'Mine.', self::ONE . "\n" . self::TWO), 'A hidden preset is no member.');
        $this->admin->exec('UPDATE presets SET hidden_at = NULL');

        for ($i = 1; $i <= Collections::MOST_WAITING; $i++) {
            $this->send('Mine ' . $i, 'Mine.', self::ONE . "\n" . self::TWO);
        }
        self::assertStringContainsString('Three of your collections wait already.', $refused('Mine 4', 'Mine.', self::ONE . "\n" . self::TWO));
        self::assertSame(Collections::MOST_WAITING, $this->rowsIn('collections'));
    }

    public function testWhatLeavesAPresetLeavesTheCollection(): void
    {
        $id = $this->send('Two Filters', 'Both.', self::ONE . "\n" . self::TWO . "\n" . self::OWN);
        $this->host->be('operator-example');
        $this->decide($id, 'approve');
        $this->host->be('');

        $this->admin->exec("UPDATE presets SET hidden_at = '2026-11-30' WHERE id = '" . self::TWO . "'");
        $page = $this->host->get("/c/{$id}/two-filters")->body;
        self::assertStringNotContainsString('Filter Two', $page);
        self::assertStringContainsString('2 presets', $page);
        self::assertSame([self::ONE, self::OWN], array_column($this->listed('/api/2/collections/' . $id . '.json')['presets'], 'id'));

        $this->admin->exec("DELETE FROM presets WHERE id = '" . self::ONE . "'");
        self::assertSame([self::OWN, self::TWO], $this->column('SELECT preset FROM collection_presets ORDER BY preset'), 'Its end takes its row along.');
    }

    /** One of Tabularr's own that a later release does not carry is gone, as a preset that is taken down is. */
    public function testOneOfTabularrsOwnThatTheReleaseDropsLeavesTheCollection(): void
    {
        $id = $this->send('Three', 'All three.', self::ONE . "\n" . self::OWN . "\n" . self::TWO);
        $this->host->be('operator-example');
        $this->decide($id, 'approve');
        $this->host->be('');
        $this->admin->exec("UPDATE collection_presets SET preset = '0000fff0' WHERE preset = '" . self::OWN . "'");

        self::assertStringContainsString('2 presets by stranger', $this->host->get('/collections')->body);
        self::assertStringContainsString('<b>2 presets</b>', $this->host->get("/c/{$id}/three")->body);
        self::assertSame([[self::ONE, self::TWO]], array_column($this->listed(PublicApi::LIST)['collections'], 'presets'));
        $one = $this->data('/api/2/collections/' . $id . '.json');
        self::assertSame([self::ONE, self::TWO], is_array($one['collection'] ?? null) ? $one['collection']['presets'] ?? null : null);
    }

    /**
     * A collection left with fewer than two presets that show is hidden from every page and from the list for the app,
     * and its rows are kept, so that it shows again when one of its presets comes back.
     */
    public function testACollectionLeftWithFewerThanTwoPresetsIsHiddenUntilTheyComeBack(): void
    {
        $id = $this->send('Two Filters', 'Both.', self::ONE . "\n" . self::TWO);
        $this->host->be('operator-example');
        $this->decide($id, 'approve');
        $this->host->be('');
        self::assertSame(200, $this->host->get("/c/{$id}/two-filters")->status);

        $this->admin->exec("UPDATE presets SET hidden_at = '2026-11-30' WHERE id = '" . self::TWO . "'");
        self::assertSame(404, $this->host->get("/c/{$id}/two-filters")->status);
        self::assertStringNotContainsString('Two Filters', $this->host->get('/collections')->body);
        self::assertStringNotContainsString('ps-tile', $this->host->get('/')->body);
        self::assertSame([], $this->listed(PublicApi::LIST)['collections']);
        self::assertSame([[]], array_column($this->listed(PublicApi::LIST)['presets'], 'collections'), 'A preset is in no collection that is hidden.');
        self::assertSame(404, $this->host->get('/api/2/collections/' . $id . '.json')->status);
        self::assertSame(['approved'], $this->column('SELECT state FROM collections'));
        self::assertSame([self::ONE, self::TWO], $this->column('SELECT preset FROM collection_presets ORDER BY position'));
        $this->host->be('stranger');
        self::assertStringContainsString('<span class="ps-state">Hidden while fewer than two of its presets are public</span>', $this->host->get('/collections/new')->body, 'Its author is told.');
        $this->host->be('');

        $this->admin->exec("UPDATE presets SET hidden_at = NULL WHERE id = '" . self::TWO . "'");
        self::assertSame(200, $this->host->get("/c/{$id}/two-filters")->status);
        self::assertSame([$id], array_column($this->listed(PublicApi::LIST)['collections'], 'id'));
    }

    /** A collection of an account whose login a later sign-in of another account took is a former user's. */
    public function testACollectionOfAnAccountWhoseLoginAnotherTookIsAFormerUsers(): void
    {
        $id = $this->send('Two Filters', 'Both.', self::ONE . "\n" . self::TWO);
        $this->host->be('operator-example');
        $this->decide($id, 'approve');
        $this->admin->exec("UPDATE people SET last_day = '2026-06-01' WHERE github_id = 2002");
        $this->admin->exec("INSERT INTO people VALUES (3003, 'STRANGER', '2019-11-12', '2026-11-01', '2026-12-01')");
        $this->host->be('');

        $page = $this->host->get("/c/{$id}/two-filters")->body;
        self::assertStringContainsString('<span>by <b>a former user</b></span>', $page);
        self::assertStringNotContainsString('href="/by/', $page);
        self::assertStringContainsString('2 presets by a former user', $this->host->get('/collections')->body);
        $list = $this->listed(PublicApi::LIST)['collections'][0] ?? [];
        self::assertSame(['a former user', ''], is_array($list) ? [$list['author'] ?? null, $list['login'] ?? null] : []);
    }

    /** A collection that waits is told to the reviewer as a preset that waits is, and without a word its author wrote. */
    public function testTheReviewerIsMailedThatACollectionWaits(): void
    {
        $this->send('Words Of A Stranger', 'Said by them.', self::ONE . "\n" . self::TWO);
        $mails = new CollectingMailSender();
        self::assertStringStartsWith('A mail was sent.', $this->hour($mails));
        $text = (string) base64_decode($mails->mails[0]->body(), true);
        self::assertSame('1 collection waits for approval', $mails->mails[0]->subject);
        self::assertStringContainsString('It is new.', $text);
        self::assertStringContainsString('https://presets.tabularr.com/review/collections', $text);
        foreach (['Words Of', 'Said by', 'stranger'] as $said) {
            self::assertStringNotContainsString($said, $text);
        }

        $this->host->wait(3_600);
        self::assertStringStartsWith('No mail was due.', $this->hour($mails), 'A collection is told once.');
        $this->host->wait(60);
        $this->send('Another', 'Again.', self::ONE . "\n" . self::TWO);
        self::assertStringStartsWith('A mail was sent.', $this->hour($mails));
        self::assertSame('2 collections wait for approval', $mails->mails[1]->subject);
        self::assertStringContainsString('1 of them is new.', (string) base64_decode($mails->mails[1]->body(), true));
    }

    /** A block refuses what an account has waiting, its collections too, and one that also removes takes down the rest. */
    public function testABlockRefusesTheCollectionsThatWait(): void
    {
        $waits = $this->send('Waits', 'One.', self::ONE . "\n" . self::TWO);
        $shown = $this->send('Shown', 'Two.', self::ONE . "\n" . self::TWO);
        $this->host->be('operator-example');
        $this->decide($shown, 'approve');

        self::assertSame(303, $this->host->post('/review/people/2002/block', ['form' => $this->host->formToken(), 'reason' => 'spam'])->status);
        self::assertSame(['Shown approved', 'Waits refused'], $this->column("SELECT CONCAT_WS(' ', name, state) FROM collections ORDER BY name"));
        self::assertStringContainsString('No collection waits.', $this->host->get('/review/collections')->body);
        self::assertSame(303, $this->host->post('/review/people/2002/block', ['form' => $this->host->formToken(), 'reason' => 'spam', 'removes' => '1'])->status);
        self::assertSame(['Shown refused', 'Waits refused'], $this->column("SELECT CONCAT_WS(' ', name, state) FROM collections ORDER BY name"));
        self::assertSame(['c-refuse', 'c-remove'], $this->column("SELECT what FROM decisions WHERE what LIKE 'c-%' ORDER BY id"));

        $this->host->be('stranger');
        self::assertSame(2, substr_count($this->host->get('/collections/new')->body, 'Not shown'));
        self::assertSame(404, $this->host->get("/c/{$waits}/waits")->status);
    }

    public function testARefusedOrTakenDownOneIsNotShownAndItsAuthorReadsWhy(): void
    {
        $refused = $this->send('First', 'One.', self::ONE . "\n" . self::TWO);
        $shown   = $this->send('Second', 'Two.', self::ONE . "\n" . self::TWO);
        $this->host->be('operator-example');
        self::assertStringContainsString('Choose a reason.', $this->decide($refused, 'refuse')->body);
        self::assertSame(303, $this->decide($refused, 'refuse', ['reason' => 'spam', 'note' => 'Twice the same.'])->status);
        self::assertSame(303, $this->decide($shown, 'approve')->status);
        self::assertStringContainsString('That collection was decided already.', $this->decide($shown, 'approve')->body);
        self::assertSame(303, $this->decide($shown, 'remove', ['reason' => 'copy'])->status);
        self::assertSame(['c-refuse', 'collect', 'c-remove'], $this->column('SELECT what FROM decisions ORDER BY id'));

        $this->host->be('stranger');
        self::assertSame(404, $this->host->get("/c/{$shown}/second")->status);
        $mine = $this->host->get('/collections/new')->body;
        self::assertSame(2, substr_count($mine, 'Not shown'));
        self::assertStringContainsString('Twice the same.', $mine);
        self::assertSame([], $this->listed(PublicApi::LIST)['collections']);
    }

    public function testTheProjectsOwnShowsAtOnceAndOnlyTheOperatorMakesOne(): void
    {
        $this->post('Not Mine', 'Mine.', self::ONE . "\n" . self::TWO, ['projects' => '1']);
        self::assertSame(['waiting'], $this->column('SELECT state FROM collections'), 'A person made one of the project’s.');
        self::assertSame(['1'], $this->column('SELECT author IS NOT NULL FROM collections'));

        $this->host->be('operator-example');
        $sent = $this->post('Starter Kit', 'Where to begin.', self::OWN . "\n" . self::ONE, ['projects' => '1']);
        self::assertMatchesRegularExpression('~^/c/[0-9a-f]{8}/starter-kit$~D', $sent->headers['Location'] ?? '');
        self::assertStringContainsString('by <b>Tabularr</b>', $this->host->get((string) ($sent->headers['Location'] ?? ''))->body);
        self::assertSame(['Starter Kit'], $this->column("SELECT name FROM collections WHERE state = 'approved' AND author IS NULL"));
    }

    public function testAnAuthorDeletesTheirOwnAndTheirAccountTakesTheRest(): void
    {
        $first  = $this->send('First', 'One.', self::ONE . "\n" . self::TWO);
        $second = $this->send('Second', 'Two.', self::ONE . "\n" . self::TWO);
        $export = json_decode($this->host->get('/account/export.json')->body, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($export);
        self::assertEqualsCanonicalizing(['First', 'Second'], array_column((array) $export['collections'], 'name'));

        $this->host->be('operator-example');
        self::assertSame(404, $this->host->post('/collections/delete/' . $first, ['form' => $this->host->formToken()])->status, 'Another’s is not deleted.');
        $this->host->be('stranger');
        self::assertSame(303, $this->host->post('/collections/delete/' . $first, ['form' => $this->host->formToken()])->status);
        self::assertSame([$second], $this->column('SELECT id FROM collections'));
        $this->admin->exec("DELETE FROM people WHERE login = 'stranger'");
        self::assertSame([0, 0], [$this->rowsIn('collections'), $this->rowsIn('collection_presets')]);
    }

    public function testNothingOfItShowsWhileTheSiteIsClosed(): void
    {
        $id = $this->send('First', 'One.', self::ONE . "\n" . self::TWO);
        $this->host->be('operator-example');
        $this->decide($id, 'approve');
        $this->host->be('');
        $this->host->open = false;

        foreach (['/collections', "/c/{$id}/first", '/collections/new'] as $path) {
            self::assertSame(404, $this->host->get($path)->status, $path);
        }
        self::assertSame(['version' => 2, 'presets' => [], 'parts' => [], 'collections' => []], $this->data(PublicApi::LIST));
        self::assertSame(404, $this->host->get('/api/2/collections/' . $id . '.json')->status);
    }

    /** Sends a collection that is taken, and answers its id. */
    private function send(string $name, string $description, string $presets): string
    {
        $sent = $this->post($name, $description, $presets);
        self::assertSame([303, '/collections/new'], [$sent->status, $sent->headers['Location'] ?? ''], strip_tags($sent->body));

        return (string) ($this->column("SELECT id FROM collections WHERE name = '{$name}'")[0] ?? '');
    }

    /**
     * @param array<string, string> $more
     */
    private function post(string $name, string $description, string $presets, array $more = []): Response
    {
        return $this->host->post('/collections/new', $more + ['form' => $this->host->formToken(), 'name' => $name, 'description' => $description, 'presets' => $presets]);
    }

    /**
     * @param array<string, string> $fields
     */
    private function decide(string $id, string $what, array $fields = []): Response
    {
        return $this->host->post("/review/collections/{$id}/{$what}", $fields + ['form' => $this->host->formToken()]);
    }

    /**
     * The presets and the collections of an answer of the list for the app.
     *
     * @return array{presets: list<array<string, mixed>>, collections: list<mixed>}
     */
    private function listed(string $path): array
    {
        /** @var array{presets: list<array<string, mixed>>, collections: list<mixed>} */
        return $this->data($path) + ['presets' => [], 'collections' => []];
    }

    /**
     * What Copy All gives.
     *
     * @return array{collection: array<string, string>, presets: list<array<string, mixed>>}
     */
    private function bundleOf(string $text): array
    {
        /** @var array{collection: array<string, string>, presets: list<array<string, mixed>>} */
        return json_decode($text, true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, mixed>
     */
    private function data(string $path): array
    {
        $response = $this->host->get($path);
        self::assertSame(200, $response->status, $path);

        /** @var array<string, mixed> */
        return json_decode($response->body, true, flags: JSON_THROW_ON_ERROR);
    }

    private function hour(CollectingMailSender $mails): string
    {
        $database = new Database($this->host->config());
        $log      = new SiteLog($this->tree, $this->host->now);

        return Hourly::work($database, $this->host->config(), $mails, new DrawClient($this->host->config(), $this->tree, $database, $this->host->draws, $log, $this->host->now), Catalog::fromArray($this->tree, $this->host->catalogData()), $log, $this->host->now);
    }

    private function publish(string $id, string $name): void
    {
        $this->admin->exec("INSERT IGNORE INTO people VALUES (2002, 'stranger', '2019-11-12', '2026-11-01', '2026-12-01')");
        $this->admin->exec("INSERT INTO presets (id, kind, author, made_at, public_number, public_since) VALUES ('{$id}', 'filter', 2002, '2026-10-30', 1, '2026-11-01')");
        $this->admin->exec("INSERT INTO versions (preset, number, state, name, category, description, words, license, made_with, json, json_hash, facts, sent_at, search, drawn_with, decided_at) VALUES ('{$id}', 1, 'approved', '{$name}', 'Video', 'It finds.', '', 'CC0-1.0', 'Tabularr 0.1.0-beta', '{\"name\": \"{$name}\"}', '', '{}', '2026-10-30', LOWER('{$name}'), '" . $this->host->version . "', '2026-11-01')");
    }

    /**
     * Ids of that many public presets.
     *
     * @return list<string>
     */
    private function many(int $count): array
    {
        $ids = [];
        for ($i = 3; $i < $count + 3; $i++) {
            $ids[] = sprintf('aaaa%04d', $i);
            $this->publish($ids[count($ids) - 1], 'Filter ' . $i);
        }

        return $ids;
    }
}
