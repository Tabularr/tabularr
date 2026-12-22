<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use PHPUnit\Framework\TestCase;
use Site\Api\ApiReference;
use Site\Changelog\Changelog;
use Site\Content\AppNames;
use Site\Content\ContentScanner;
use Site\Data\SiteData;
use Site\Http\Request;
use Site\Http\Response;
use Site\Markdown\MarkdownRenderer;
use Site\Markdown\Ports\MarkdownPorts;
use Site\Markdown\RenderedPage;
use Site\Menu\Menu;
use Site\Menu\MenuPage;
use Site\Search\Marker;
use Site\Search\SearchIndex;
use Site\Search\SearchIndexBuilder;
use Site\Search\SearchQuery;
use Site\Search\SearchResults;
use Site\Search\Words;
use Site\SiteApp;
use Site\View\SearchView;
use Site\View\SiteUrls;
use Site\View\Templates;
use Tests\Support\Site\WritesSiteContent;

/**
 * Holds search to its matching, ranking, folding, limits and escaping, and its index to the site.
 *
 * @phpstan-import-type RecordArray from SearchIndex
 */
final class SiteSearchTest extends TestCase
{
    use WritesSiteContent;

    private const string SITE = __DIR__ . '/../../../site';

    /** One app answers every search, as it reads every page for its index once. */
    private static ?SiteApp $app = null;

    public static function tearDownAfterClass(): void
    {
        self::$app = null;
    }

    public function testTextFoldsToPlainLowercaseWords(): void
    {
        self::assertSame('ete a la francaise, strasse', Words::fold('Été à la Française, Straße'));
        self::assertSame(['idempotency', 'key', 'x265', 'cafe'], Words::split('Idempotency-Key: x265 Café'));
        self::assertSame(' cafe ', Words::key("Cafe\u{0301}"));
        self::assertSame('  ', Words::key('—'));
    }

    public function testAQueryKeepsAtMost100CharactersAndEightWords(): void
    {
        $long = SearchQuery::parse(str_repeat('a', 150));
        self::assertSame(100, mb_strlen($long->text));

        $many = SearchQuery::parse('one two three four five six seven eight nine ten');
        self::assertSame(['one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight'], $many->words);

        self::assertSame(['scan'], SearchQuery::parse('  Scan scan SCAN ')->words);
        self::assertTrue(SearchQuery::parse(' -- ')->isEmpty());
        $broken = SearchQuery::parse("\xFFb");
        self::assertTrue(mb_check_encoding($broken->text, 'UTF-8'));
        self::assertSame(['b'], $broken->words);
    }

    public function testEveryWordMustStartAWordOfTheTitleOrTheText(): void
    {
        $index = new SearchIndex([
            self::record('guides', 'Subtitles in a library', 'Clean them with a task.'),
            self::record('guides', 'Titles', 'Every title of the library.'),
        ]);

        self::assertSame(['Subtitles in a library'], self::titles($index, 'subt'));
        self::assertSame(['Titles'], self::titles($index, 'title'), 'A word in the middle of a word does not match.');
        self::assertSame(['Subtitles in a library'], self::titles($index, 'library task'));
        self::assertSame([], self::titles($index, 'library nothing'));
        self::assertSame(['Subtitles in a library'], self::titles($index, 'SUBTÍTLES'));
    }

    public function testATitleMatchRanksAboveATextMatchAndTheDocsAboveTheChangelog(): void
    {
        $index = new SearchIndex([
            self::record('changelog', 'Scan is faster', ''),
            self::record('guides', 'Libraries', 'A scan reads every file.'),
            self::record('changelog', 'Libraries', 'A scan reads more files.'),
            self::record('manual', 'Scan and update', ''),
        ]);

        self::assertSame(['Scan and update', 'Scan is faster', 'Libraries', 'Libraries'], self::titles($index, 'scan'));
        self::assertSame(
            ['guides', 'changelog'],
            array_column(array_slice($index->search(SearchQuery::parse('scan'), '')->hits, 2), 'section'),
        );
    }

    public function testAtMost50ResultsShowAndEachSectionCountsItsMatches(): void
    {
        $records = [];
        for ($i = 0; $i < 70; $i++) {
            $records[] = self::record('changelog', 'Change ' . $i, 'A fix.');
        }
        $records[] = self::record('api', 'Fix a file', '');
        $index     = new SearchIndex($records);

        $all = $index->search(SearchQuery::parse('fix'), '');
        self::assertCount(50, $all->hits);
        self::assertSame(71, $all->total);
        self::assertSame(['guides' => 0, 'manual' => 0, 'api' => 1, 'changelog' => 70], $all->counts);
        self::assertSame('Fix a file', $all->hits[0]['title']);

        $api = $index->search(SearchQuery::parse('fix'), 'api');
        self::assertSame(['Fix a file'], array_column($api->hits, 'title'));
        self::assertSame(1, $api->total);
        self::assertSame($all->counts, $api->counts);

        self::assertSame(0, $index->search(SearchQuery::parse(''), '')->total);
    }

    public function testTheMarkerEscapesTheTextAndMarksTheMatchedStartOfEachWord(): void
    {
        self::assertSame(
            '&lt;b&gt;<mark>Sub</mark>titles&lt;/b&gt; &amp; <mark>sub</mark> <mark>Été</mark>s',
            Marker::html('<b>Subtitles</b> & sub Étés', ['sub', 'ete']),
        );
        self::assertSame('<mark>scan</mark>ning', Marker::html('scanning', ['s', 'scan']), 'The longest match is marked.');
        self::assertSame('a &quot;quote&quot;', Marker::html('a "quote"', []));
    }

    public function testASnippetStartsNearTheFirstMatchAndShowsItsCutEnds(): void
    {
        $text = str_repeat('word ', 40) . 'target ' . str_repeat('more ', 60);
        $snip = Marker::snippet($text, ['target']);

        self::assertStringStartsWith('…word', $snip);
        self::assertStringEndsWith('more…', $snip);
        self::assertStringContainsString('target', $snip);
        self::assertLessThanOrEqual(Marker::SNIPPET_LENGTH + 2, mb_strlen($snip));
        self::assertSame('Short text.', Marker::snippet('Short text.', ['text']));
    }

    public function testTheBuilderGivesAPageOneRecordAndOneForEachSection(): void
    {
        $root = $this->writeSite([
            'guides/start/_group.md' => self::group('Getting started', 1),
            'guides/start/first.md'  => self::page('First steps', 1, "Intro words.\n\n## Add a library\n\nPick a *Folder*.\n\n### Deeper\n\nMore.\n\n```console title=\"Shell\"\n\$ scan\n```\n\n## Run a <task>\n\nDone."),
        ]);
        $menu  = Menu::fromArray((new ContentScanner($root . '/content'))->scan()['menu']);
        $empty = new ApiReference(['title' => '', 'descriptionHtml' => '', 'groups' => [], 'errors' => [], 'errorExamples' => [], 'scopes' => [], 'webhooks' => []]);

        $render  = static fn(MenuPage $page): RenderedPage => (new MarkdownRenderer(new ContentScanner($root . '/content'), $menu, MarkdownPorts::site($root . '/public/shots', new AppNames([]))))->render($page);
        $records = SearchIndexBuilder::build($menu, $empty, new Changelog([]), $render);

        self::assertSame(
            [
                ['Getting started', 'First steps', '/guides/start/first', 'About First steps. Intro words.'],
                ['Getting started / First steps', 'Add a library', '/guides/start/first#add-a-library', 'Pick a Folder. Deeper More. Shell $ scan'],
                ['Getting started / First steps', 'Run a <task>', '/guides/start/first#run-a-task', 'Done.'],
            ],
            array_map(static fn(array $r): array => [$r['place'], $r['title'], $r['url'], $r['text']], $records),
        );
        self::assertSame(' pick a folder deeper more shell scan ', $records[1]['textKey']);
    }

    public function testTheSiteIndexFindsAGuideSectionAnOperationAndAChangelogEntry(): void
    {
        $index = SiteData::load(self::SITE)->search();
        $query = SearchQuery::parse('task preset');
        $urls  = static fn(string $section): array => array_column($index->search($query, $section)->hits, 'url');

        self::assertNotEmpty(preg_grep('~^/guides/[a-z-]+/[a-z-]+#[a-z0-9-]+$~', $urls('guides')));
        self::assertContains('/api/task-presets/create-task-preset', $urls('api'));
        self::assertNotEmpty(preg_grep('~^/changelog/[a-z0-9.-]+#[a-z0-9-]+$~', $urls('changelog')));
    }

    /** A task's search terms, words its page need not hold, find the task's page as Run Task's search finds the task. */
    public function testTheSiteIndexFindsATaskPageByItsSearchTerms(): void
    {
        $index = SiteData::load(self::SITE)->search();
        $urls  = array_column($index->search(SearchQuery::parse('bitmap'), 'manual')->hits, 'url');

        self::assertContains('/manual/subtitle-tasks/add-srt-files-from-image-based-subtitles', $urls);
        self::assertContains('/manual/subtitle-tasks/convert-image-based-subtitles-to-srt-tracks', $urls);
    }

    /**
     * A task's search terms find its page but are not part of the text a result shows, because
     * the excerpt is read as the page's own words, and "OCR Tesseract SUP bitmap" after its last
     * sentence reads as a broken page.
     */
    public function testATaskPagesResultShowsNoneOfItsSearchTerms(): void
    {
        $hits = SiteData::load(self::SITE)->search()->search(SearchQuery::parse('bitmap'), 'manual')->hits;
        $page = array_values(array_filter($hits, static fn(array $hit): bool => $hit['url'] === '/manual/subtitle-tasks/add-srt-files-from-image-based-subtitles'));

        self::assertCount(1, $page);
        self::assertStringNotContainsString('Tesseract SUP', $page[0]['text']);
        self::assertStringNotContainsString('bitmap', strtolower($page[0]['text']));
    }

    public function testEveryRecordLinksToAPageAndAnAnchorItHolds(): void
    {
        $data = SiteData::load(self::SITE);
        $app  = new SiteApp(self::SITE, $data);

        $bodies = [];
        foreach ($data->search()->records as $record) {
            [$path, $anchor] = explode('#', $record['url'], 2) + [1 => ''];
            $bodies[$path] ??= $app->handle(new Request('GET', $path));
            self::assertSame(200, $bodies[$path]->status, $record['url']);
            if ($anchor !== '') {
                self::assertStringContainsString(' id="' . $anchor . '"', $bodies[$path]->body, $record['url']);
            }
        }
        self::assertNotEmpty(preg_grep('~^/changelog/.~', array_keys($bodies)));
    }

    public function testTheSearchPageRendersAQueryHoldingMarkupAsText(): void
    {
        $response = $this->search(['q' => '<script>alert("Run Task")</script>']);
        $body     = $response->body;

        self::assertSame(200, $response->status);
        self::assertStringContainsString('<title>Search - Tabularr</title>', $body);
        self::assertStringContainsString('value="&lt;script&gt;alert(&quot;Run Task&quot;)&lt;/script&gt;"', $body);
        self::assertStringNotContainsString('<script>alert', $body);
        self::assertSame(0, preg_match('~<script(?![^>]*\bsrc=)~', $body));
        self::assertSame(0, preg_match('~\sstyle=|<style~', $body));
        self::assertStringNotContainsString('class="search-pill"', $body);
        self::assertStringContainsString('href="/search?q=%3Cscript%3Ealert%28%22Run%20Task%22%29%3C%2Fscript%3E&amp;section=api"', $body);
    }

    public function testTheResultsEndWithTheSameWordsInThePresetsOnceTheyAreUp(): void
    {
        $results = new SearchResults([], 0, []);
        $render  = static fn(string $text, ?SiteUrls $urls): string => (new Templates(self::SITE . '/templates'))->render('search', new SearchView(SearchQuery::parse($text), '', $results, $urls));

        self::assertStringContainsString(
            '<p class="search-presets"><a href="https://presets.tabularr.com/?q=hdr%20%26%20%3Cb%3E">Look for “hdr &amp; &lt;b&gt;” in presets</a></p>',
            $render('hdr & <b>', new SiteUrls(SiteUrls::MAIN)),
        );
        self::assertStringNotContainsString('search-presets', $render('hdr', null));
        self::assertStringNotContainsString('search-presets', $render('', new SiteUrls(SiteUrls::MAIN)));
    }

    public function testTheSearchPageListsResultsAndTheChosenSection(): void
    {
        $body = $this->search(['q' => 'task preset', 'section' => 'api'])->body;

        self::assertStringContainsString('<a href="/api/task-presets/create-task-preset">', $body);
        self::assertStringContainsString('<mark>Task</mark> <mark>preset</mark>', $body);
        self::assertStringContainsString('data-search aria-current="true">API<span>', $body);
        self::assertStringContainsString('<input type="hidden" name="section" value="api">', $body);
        self::assertStringNotContainsString('href="/changelog/', $body);
        self::assertMatchesRegularExpression('~<span class="search-count">\d+ results</span>~', $body);

        $none = $this->search(['q' => 'zzzzqqq'])->body;
        self::assertStringContainsString('Nothing matches that. Try fewer words.', $none);

        $elsewhere = $this->searchIn([
            self::record('guides', 'Task presets', 'Save a task preset.'),
            self::record('api', 'Create a task preset', ''),
        ], ['q' => 'task preset', 'section' => 'manual'])->body;
        self::assertStringContainsString('Nothing in this section matches that. Choose All to see the 2 results.', $elsewhere);

        $empty = $this->search([])->body;
        self::assertStringNotContainsString('search-empty', $empty);
        self::assertStringContainsString('<a href="/search" data-search aria-current="true">All</a>', $empty);

        $unknown = $this->search(['q' => 'scan', 'section' => '../etc'])->body;
        self::assertStringContainsString('data-search aria-current="true">All<span>', $unknown);
    }

    public function testOnlyTheSearchInputsAreReadFromTheQueryString(): void
    {
        $saved = [$_GET, $_SERVER['REQUEST_URI'] ?? null];
        try {
            $_GET                   = ['q' => 'scan', 'section' => ['api'], 'other' => 'x'];
            $_SERVER['REQUEST_URI'] = '/search?q=scan&section[]=api&other=x';

            $request = Request::fromGlobals();
        } finally {
            [$_GET, $_SERVER['REQUEST_URI']] = $saved;
        }

        self::assertSame('/search', $request->path);
        self::assertSame(['q' => 'scan'], $request->query);
    }

    /**
     * An address that starts with more than one slash reaches the page its path names, and is never read as a
     * host name, which made `//search` the home page.
     */
    public function testAnAddressThatStartsWithSeveralSlashesReachesThePageItsPathNames(): void
    {
        $saved = [$_GET, $_SERVER['REQUEST_URI'] ?? null, $_SERVER['REQUEST_METHOD'] ?? null];
        $paths = [];
        try {
            $_GET                      = ['q' => 'scan'];
            $_SERVER['REQUEST_METHOD'] = 'GET';
            foreach (['//search?q=scan', '///search?q=scan', '//search', '/search//?q=scan'] as $uri) {
                $_SERVER['REQUEST_URI'] = $uri;
                $paths[$uri]            = Request::fromGlobals()->path;
            }
            $_SERVER['REQUEST_URI'] = '//search?q=scan';
            $request                = Request::fromGlobals();
        } finally {
            [$_GET, $_SERVER['REQUEST_URI'], $_SERVER['REQUEST_METHOD']] = $saved;
        }

        self::assertSame(['//search?q=scan' => '/search', '///search?q=scan' => '/search', '//search' => '/search', '/search//?q=scan' => '/search//'], $paths);
        self::$app ??= new SiteApp(self::SITE, SiteData::load(self::SITE));
        self::assertSame($this->search(['q' => 'scan'])->body, self::$app->handle($request)->body);
    }

    /**
     * @param array<string, string> $query
     */
    private function search(array $query): Response
    {
        self::$app ??= new SiteApp(self::SITE, SiteData::load(self::SITE));

        return self::$app->handle(new Request('GET', '/search', $query));
    }

    /**
     * Searches the site with its index replaced by `$records`, so the hits do not move with the pages.
     *
     * @param list<RecordArray> $records
     * @param array<string, string> $query
     */
    private function searchIn(array $records, array $query): Response
    {
        $root = $this->createTemporaryDirectory('site-search');
        mkdir($root . '/' . dirname(SiteData::DATA_FILE));
        $data = ['search' => $records] + SiteData::build(self::SITE);
        file_put_contents($root . '/' . SiteData::DATA_FILE, "<?php\n\nreturn " . var_export($data, true) . ";\n");

        return (new SiteApp(self::SITE, SiteData::load($root)))->handle(new Request('GET', '/search', $query));
    }

    /**
     * @return list<string>
     */
    private static function titles(SearchIndex $index, string $query): array
    {
        return array_column($index->search(SearchQuery::parse($query), '')->hits, 'title');
    }

    /**
     * @return RecordArray
     */
    private static function record(string $section, string $title, string $text): array
    {
        return [
            'section'  => $section,
            'place'    => '',
            'title'    => $title,
            'url'      => '/' . $section,
            'text'     => $text,
            'titleKey' => Words::key($title),
            'textKey'  => Words::key($text),
        ];
    }
}
