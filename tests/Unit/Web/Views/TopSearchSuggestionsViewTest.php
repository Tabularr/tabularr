<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Web\Presenters\JumpLinks;
use DOMDocument;
use PHPUnit\Framework\TestCase;

final class TopSearchSuggestionsViewTest extends TestCase
{
    public function testArtworkIsHiddenBehindFallbackUntilItLoads(): void
    {
        $html = $this->render([[
            'entity_type' => 'movie',
            'id' => 1,
            'media_title_id' => 1,
            'title' => 'The Dark Knight',
            'display_title' => 'The Dark Knight (2008)',
            'display_meta' => 'Movie',
            'title_path' => '/movies/The Dark Knight',
            'poster' => '/media/1/artwork?type=poster',
            'filter_rules' => [],
        ]]);

        self::assertStringContainsString('class="suggestion-poster suggestion-poster-fallback"', $html);
        self::assertStringContainsString('data-search-poster', $html);
        self::assertStringContainsString('suggestion-poster is-pending', $html);
        self::assertLessThan(
            strpos($html, 'data-search-poster'),
            strpos($html, 'suggestion-poster-fallback'),
        );
    }

    /** A metadata provider's poster shows in the list with no credit of its own. */
    public function testAProvidersPosterCarriesNoCredit(): void
    {
        $html = $this->render([[
            'entity_type' => 'series', 'id' => 1, 'media_title_id' => 1, 'title' => 'Show 1',
            'display_title' => 'Show 1', 'display_meta' => 'Series', 'title_path' => '/tv/Show 1',
            'poster' => '/media/1/artwork?type=poster&source=provider',
            'filter_rules' => [],
        ]]);

        self::assertStringContainsString('/media/1/artwork?type=poster&amp;source=provider', $html);
        self::assertStringNotContainsString('provider-credit', $html);
    }

    /** A file opens its title with the file selected, and its artwork has the shape of its title's. */
    public function testAFileOpensItsTitleWithTheFileSelected(): void
    {
        $item = [
            'entity_type' => 'file', 'id' => 900, 'media_title_id' => 7, 'title' => '05 - One.mp3',
            'display_title' => '05 - One.mp3', 'display_meta' => 'Band · Album', 'title_name' => 'Album',
            'title_path' => '/music/Album', 'nav_path' => '/music/Album/05 - One.mp3', 'nav_file_id' => 900,
            'title_kind' => 'album', 'poster' => '/media/7/artwork?type=poster', 'filter_rules' => [],
        ];
        $html = $this->render([$item]);

        self::assertStringContainsString('data-action="select-suggestion-title"', $html);
        self::assertStringContainsString('data-title-id="7"', $html);
        self::assertStringContainsString('data-title-path="/music/Album"', $html);
        self::assertStringContainsString('data-file-id="900"', $html);
        self::assertStringContainsString('data-file-path="/music/Album/05 - One.mp3"', $html);
        self::assertStringContainsString('select_file=900', $html);
        self::assertStringContainsString('aria-label="File"', $html);
        self::assertStringContainsString('fa-solid fa-file-lines"', $html);
        self::assertStringContainsString('suggestion-poster--square', $html);
        self::assertStringNotContainsString('suggestion-poster--square', $this->render([['title_kind' => 'series'] + $item]));
        self::assertStringNotContainsString('suggestion-poster--square', $this->render([['title_kind' => null] + $item]));
    }

    /** A filename that is not UTF-8 shows with a mark for each bad byte, and its id still opens it. */
    public function testAFilenameThatIsNotUtf8IsOpenedById(): void
    {
        $html = $this->render([[
            'entity_type' => 'file', 'id' => 901, 'media_title_id' => 7, 'title' => "Bad\xE9.mkv",
            'display_title' => "Bad\xE9.mkv", 'display_meta' => 'Heat', 'title_name' => 'Heat',
            'title_path' => '/movies/Heat', 'nav_path' => "/movies/Heat/Bad\xE9.mkv", 'nav_file_id' => 901,
            'title_kind' => 'movie', 'poster' => '', 'filter_rules' => [],
        ]]);

        self::assertSame(1, preg_match('//u', $html));
        self::assertStringContainsString("<span class=\"suggestion-title\">Bad\u{FFFD}.mkv</span>", $html);
        self::assertStringContainsString('data-file-id="901"', $html);
        self::assertStringContainsString('data-file-path=""', $html);
        self::assertStringContainsString('select_file=901', $html);
    }

    /** The files that hold the query elsewhere follow in a request of their own, which leaves out the files on screen. */
    public function testTheFilesFollowInTheirOwnRequest(): void
    {
        $file = ['entity_type' => 'file', 'id' => 900, 'title' => 'nolan.mkv', 'display_title' => 'nolan.mkv', 'filter_rules' => []];
        $movie = ['entity_type' => 'movie', 'id' => 5, 'title' => 'Nolan', 'display_title' => 'Nolan', 'filter_rules' => []];
        $html = $this->render([$file, $movie], vars: ['fileSearch' => true]);

        self::assertStringContainsString('class="search-suggestions-files"', $html);
        self::assertStringContainsString('hx-trigger="load"', $html);
        self::assertStringContainsString('&quot;part&quot;:&quot;files&quot;', $html);
        self::assertStringContainsString('&quot;shown&quot;:&quot;900&quot;', $html);
        self::assertStringContainsString('&quot;follows&quot;:&quot;1&quot;', $html);
        self::assertStringNotContainsString('Searching files', $html);
        self::assertStringNotContainsString('search-suggestions-files', $this->render([$file]));
    }

    /** A screen reader hears each row as an option of the list, and each later part by its name. */
    public function testEveryRowIsAnOptionAndEachLaterPartAGroup(): void
    {
        $file = ['entity_type' => 'file', 'id' => 900, 'title' => 'nolan.mkv', 'display_title' => 'nolan.mkv', 'filter_rules' => []];
        $person = ['entity_type' => 'person', 'id' => 3, 'title' => 'Nolan', 'display_title' => 'Nolan', 'filter_rules' => [['source' => 'people', 'field' => 'person', 'operator' => 'is', 'values' => ['Nolan']]]];
        $html = $this->render([$file, $person], vars: ['fileSearch' => true, 'closeSearch' => true]);

        self::assertSame(3, substr_count($html, 'role="option"'), 'The search row and both hits.');
        self::assertSame(substr_count($html, 'class="search-suggestion-item'), substr_count($html, 'role="option"'));
        self::assertMatchesRegularExpression('/class="search-suggestions-files"\s+role="group"\s+aria-label="Files"/', $html);
        self::assertMatchesRegularExpression('/class="search-suggestions-close"\s+role="group"\s+aria-label="Similar Matches"/', $html);
        $stopped = $this->render([], vars: ['part' => 'files', 'stopped' => true]);
        self::assertSame(1, substr_count($stopped, 'role="option"'), 'The row that points at the table.');
    }

    public function testAListWithNoHitsYetSaysItSearchesFiles(): void
    {
        $html = $this->render([], vars: ['fileSearch' => true]);

        self::assertStringContainsString('Searching files…', $html);
        self::assertStringContainsString('&quot;follows&quot;:&quot;0&quot;', $html);
        self::assertStringNotContainsString('No matches.', $html);
        self::assertStringContainsString('No matches.', $this->render([]));
    }

    public function testTheFilePartHoldsItsRowsUnderAHeadingAndNoSearchRow(): void
    {
        $file = ['entity_type' => 'file', 'id' => 900, 'title' => 'x nolan.mkv', 'display_title' => 'x nolan.mkv', 'filter_rules' => []];
        $follows = $this->render([$file], vars: ['part' => 'files', 'followsHits' => true]);
        $alone = $this->render([$file], vars: ['part' => 'files']);

        self::assertStringContainsString('<div class="search-suggestions-heading" role="presentation">Files</div>', $follows);
        self::assertStringNotContainsString('search-suggestions-heading', $alone);
        self::assertStringNotContainsString('data-action="search-all"', $follows . $alone);
        self::assertStringContainsString('Showing the first 1 files.', $this->render([$file], vars: ['part' => 'files', 'has_more' => true]));
        self::assertSame('', trim($this->render([], vars: ['part' => 'files', 'followsHits' => true])));
        self::assertStringContainsString('No matches.', $this->render([], vars: ['part' => 'files']));
    }

    /** A search that ran out of time says in one line that the table shows the rest, and takes the query there. */
    public function testAStoppedSearchPointsAtTheTable(): void
    {
        $html = $this->render([], vars: ['part' => 'files', 'stopped' => true]);

        self::assertStringContainsString('More files may match. The table shows them all.', $html);
        self::assertStringContainsString('data-action="search-all"', $html);
        self::assertStringContainsString('href="/media?q=nolan', $html);
        self::assertStringNotContainsString('No matches.', $html);
    }

    public function testPersonResultCarriesTemporaryFilterAction(): void
    {
        $html = $this->render([[
            'entity_type' => 'person',
            'id' => 7,
            'media_title_id' => null,
            'title' => 'Christopher Nolan',
            'display_title' => 'Christopher Nolan',
            'display_meta' => 'Person',
            'title_path' => '',
            'poster' => '',
            'filter_rules' => [[
                'source' => 'people',
                'field' => 'person',
                'operator' => 'eq',
                'values' => ['Christopher Nolan'],
            ]],
        ]]);

        self::assertStringContainsString('data-action="select-suggestion-filter"', $html);
        self::assertStringContainsString('&quot;field&quot;:&quot;person&quot;', $html);
        self::assertStringContainsString('fa-solid fa-user', $html);
        self::assertStringNotContainsString('data-search-poster', $html);
    }

    /**
     * A title is a jump to its folder, so its link names the path alone while the jump keeps
     * the preset. The search row jumps to every library and names All libraries.
     */
    public function testTitleResultHasAPathLinkAndTheSearchRowNamesEveryLibrary(): void
    {
        $html = $this->render([[
            'entity_type' => 'episode',
            'title' => 'Pilot',
            'display_title' => 'Pilot',
            'title_path' => '/shows/Show/Season 01/S01E01.mkv',
            'filter_rules' => [],
        ]]);

        self::assertStringContainsString('href="/media?path=%2Fshows%2FShow%2FSeason%2001%2FS01E01.mkv"', $html);
        self::assertStringContainsString('href="/media?q=nolan&amp;library_ids=__all__"', $html);
        self::assertStringNotContainsString('filter_preset_id', $html);
        self::assertStringContainsString('data-action="select-suggestion-title"', $html);
    }

    /**
     * An episode with a title opens that title with the episode selected. Its link follows the
     * title switches, which drop the preset by default, and its data names the title and the file.
     */
    public function testAnEpisodeOfATitleOpensTheTitleWithTheEpisodeSelected(): void
    {
        $html = $this->render([[
            'entity_type' => 'episode',
            'media_title_id' => 12,
            'title' => 'Pilot',
            'title_name' => 'The Show',
            'display_title' => 'Pilot',
            'title_path' => '/shows/The Show',
            'nav_path' => '/shows/The Show/Season 01/S01E01.mkv',
            'nav_file_id' => 345,
            'filter_rules' => [],
        ]]);

        self::assertStringContainsString('href="/media/title/12/the-show?select_file=345&amp;filter_preset_id=__none__"', $html);
        self::assertStringContainsString('data-title-id="12"', $html);
        self::assertStringContainsString('data-title-path="/shows/The Show"', $html);
        self::assertStringContainsString('data-title-name="The Show"', $html);
        self::assertStringContainsString('data-file-id="345"', $html);
        self::assertStringContainsString('data-file-path="/shows/The Show/Season 01/S01E01.mkv"', $html);
    }

    /** With Keep Filter Preset off every jump names No Preset, which the server would otherwise restore. */
    public function testLinksNameNoPresetWhenTheJumpDropsIt(): void
    {
        $html = $this->render([[
            'entity_type' => 'episode',
            'title' => 'Pilot',
            'display_title' => 'Pilot',
            'title_path' => '/shows/Show/Season 01/S01E01.mkv',
            'filter_rules' => [],
        ]], keepPreset: false);

        self::assertStringContainsString(
            'href="/media?path=%2Fshows%2FShow%2FSeason%2001%2FS01E01.mkv&amp;filter_preset_id=__none__"',
            $html,
        );
        self::assertStringContainsString('href="/media?q=nolan&amp;library_ids=__all__&amp;filter_preset_id=__none__"', $html);
    }

    /**
     * With Search Only Current Library and Folder on, a new tab opens what the left click shows
     * in place. A title is still a jump, so it names No Preset when the jump drops it.
     */
    public function testLinksNameOnlyTheirOwnScopeWithAllLibrariesOff(): void
    {
        $html = $this->render([[
            'entity_type' => 'episode',
            'title' => 'Pilot',
            'display_title' => 'Pilot',
            'title_path' => '/shows/Show/Season 01/S01E01.mkv',
            'filter_rules' => [],
        ]], allLibraries: false, keepPreset: false);

        self::assertStringContainsString(
            'href="/media?path=%2Fshows%2FShow%2FSeason%2001%2FS01E01.mkv&amp;filter_preset_id=__none__"',
            $html,
        );
        self::assertStringContainsString('href="/media?q=nolan"', $html);
        self::assertStringNotContainsString('library_ids', $html);
    }

    public function testFilterResultHasALinkToTheSameTemporaryRules(): void
    {
        $html = $this->render([[
            'entity_type' => 'person',
            'title' => 'Christopher Nolan',
            'display_title' => 'Christopher Nolan',
            'filter_rules' => [[
                'source' => 'people',
                'field' => 'person',
                'operator' => 'eq',
                'values' => ['Christopher Nolan'],
            ]],
        ]]);

        self::assertStringContainsString('<a class="search-suggestion-item', $html);
        self::assertStringContainsString('href="/media?temp_filters=', $html);
        self::assertStringContainsString('&amp;library_ids=__all__"', $html);
        self::assertStringContainsString('%22Christopher%20Nolan%22', $html);
        self::assertStringContainsString('data-action="select-suggestion-filter"', $html);
    }

    public function testFilterValuesSurviveUrlAndAttributeEncoding(): void
    {
        $rules = [['values' => ['"\'&<>/Amélie', '&quot;']]];
        $html = $this->render([['filter_rules' => $rules]]);
        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="UTF-8">' . $html);
        $links = $document->getElementsByTagName('a');
        $suggestion = null;
        foreach ($links as $link) {
            if ($link->getAttribute('data-action') === 'select-suggestion-filter') {
                $suggestion = $link;
                break;
            }
        }
        self::assertNotNull($suggestion);
        self::assertSame($rules, json_decode($suggestion->getAttribute('data-filter-rules'), true, flags: JSON_THROW_ON_ERROR));
        $query = parse_url($suggestion->getAttribute('href'), PHP_URL_QUERY);
        self::assertIsString($query);
        parse_str($query, $parameters);
        self::assertIsString($parameters['temp_filters']);
        self::assertSame($rules, json_decode($parameters['temp_filters'], true, flags: JSON_THROW_ON_ERROR));
    }

    /** Close matches are a part of their own, asked for once typing has rested, without the rows on screen. */
    public function testTheCloseMatchesFollowInTheirOwnRequest(): void
    {
        $movie = ['entity_type' => 'movie', 'id' => 5, 'title' => 'Nolan', 'display_title' => 'Nolan', 'filter_rules' => []];
        $html = $this->render([$movie, ['entity_type' => 'person', 'id' => 3] + $movie], vars: ['closeSearch' => true]);

        self::assertStringContainsString('class="search-suggestions-close"', $html);
        self::assertStringContainsString('hx-trigger="load delay:700ms"', $html);
        self::assertStringContainsString('&quot;part&quot;:&quot;close&quot;', $html);
        self::assertStringContainsString('&quot;shown&quot;:&quot;movie:5,person:3&quot;', $html);
        self::assertMatchesRegularExpression('#search-suggestions-close"[^>]*></div>#', $html, 'Empty, so a new letter can tell that it still waits.');
        self::assertStringNotContainsString('search-suggestions-close', $this->render([$movie]));
    }

    public function testTheCloseMatchesHaveAHeadingAndNoSearchRow(): void
    {
        $html = $this->render([
            ['entity_type' => 'movie', 'id' => 1, 'title' => 'Friends', 'display_title' => 'Friends', 'display_meta' => 'Movie', 'filter_rules' => []],
        ], vars: ['part' => 'close']);

        self::assertStringContainsString('<div class="search-suggestions-heading" role="presentation">Similar matches</div>', $html);
        self::assertStringContainsString('data-title="Friends"', $html);
        self::assertStringNotContainsString('data-action="search-all"', $html);
        self::assertSame('', trim($this->render([], vars: ['part' => 'close'])), 'No close match adds nothing.');
    }

    /** A first part that ran out of time says so below its rows and not that nothing matches. */
    public function testASearchThatRanOutOfTimeSaysSo(): void
    {
        $html = $this->render([], vars: ['stopped' => true]);

        self::assertStringContainsString('The search ran out of time. Search again for the rest.', $html);
        self::assertStringNotContainsString('No matches.', $html);
        self::assertStringNotContainsString('More files may match', $html);
    }

    /**
     * The rendered lines and the click payload are different things: the view
     * prints what the presenter composed, while `data-title` keeps the raw
     * entity name that the Media Table filter is built from. Printing the
     * composed headline into the attribute would filter for a value
     * ("S03E02: Pilot") that no column holds.
     */
    public function testTheRenderedLinesComeFromThePresenterWhileDataTitleStaysRaw(): void
    {
        $html = $this->render([[
            'entity_type' => 'episode',
            'id' => 42,
            'media_title_id' => 7,
            'title' => 'Pilot',
            'display_title' => 'S03E02: Pilot',
            'display_meta' => ['JUJUTSU KAISEN', '2026'],
            'title_path' => '/shows/Jujutsu Kaisen',
            'poster' => '',
            'filter_rules' => [],
        ]]);

        self::assertStringContainsString('<span class="suggestion-title">S03E02: Pilot</span>', $html);
        self::assertStringContainsString('<span>JUJUTSU KAISEN</span> <span>2026</span>', $html);
        self::assertStringContainsString('data-title="Pilot"', $html);
        self::assertStringNotContainsString('data-title="S03E02: Pilot"', $html);
    }

    /** A row that reads the same as another names its library or its folder on its second line, and other rows name neither. */
    public function testARowThatReadsTheSameAsAnotherNamesWhereItIs(): void
    {
        $row = static fn(int $id, string $path, ?array $place): array => [
            'entity_type' => 'series', 'id' => $id, 'media_title_id' => $id, 'title' => 'The Office (US)',
            'display_title' => 'The Office (US) (2005)', 'display_meta' => ['Series'], 'title_path' => $path,
            'tvdb_id' => '73244', 'poster' => '', 'filter_rules' => [], 'place' => $place,
        ];
        $html = $this->render([
            $row(1, '/tv/FOREIGN/The Office (US) (2005) (Spanish)', ['label' => 'Folder', 'value' => 'The Office (US) (2005) (Spanish)', 'path' => false]),
            $row(2, '/tv/TV-SHOW/The Office (US) (2005)', ['label' => 'Library', 'value' => 'TV-SHOW', 'path' => false]),
            $row(3, '/tv/a/The Office (US) (2005)', ['label' => 'Folder', 'value' => '/tv/a/The Office (US) (2005)', 'path' => true]),
            $row(4, '/tv/Other', null),
        ]);
        $text = static fn(string $html): string => trim((string) preg_replace('/\s+/', ' ', strip_tags($html)));
        $rows = explode('role="option"', $html);

        self::assertStringContainsString('Series Folder The Office (US) (2005) (Spanish) TVDB 73244', $text($rows[2]));
        self::assertStringContainsString('Series Library TV-SHOW TVDB 73244', $text($rows[3]));
        self::assertStringContainsString('Series Folder /tv/a/The Office (US) (2005) TVDB 73244', $text($rows[4]));
        self::assertStringContainsString('Series TVDB 73244', $text($rows[5]));
        self::assertStringNotContainsString('Library', $text($rows[5]));
        self::assertStringNotContainsString('Folder', $text($rows[5]));
    }

    /** The tab the request describes: a folder, a library, a preset and a tag. */
    private const array TAB = [
        'path' => '/shows',
        'library_ids' => '3',
        'filter_preset_id' => '11',
        'temp_filters' => '[{"field":"title_tags"}]',
    ];

    /** @return array<int|string, mixed> The query parameters of the href on the row with this action. */
    private static function hrefParams(string $html, string $action): array
    {
        self::assertMatchesRegularExpression('#href="([^"]+)"\s+data-action="' . $action . '"#', $html);
        preg_match('#href="([^"]+)"\s+data-action="' . $action . '"#', $html, $match);
        parse_str((string) parse_url(html_entity_decode($match[1]), PHP_URL_QUERY), $params);

        return $params;
    }

    /**
     * With Search Only Current Library and Folder on, a left click narrows the tab's places, so
     * the Search row keeps the folder, the library, the preset and the tag, and a person row keeps the
     * places and the preset while its rules replace the tag.
     */
    public function testRowsInsideThePlacesCarryTheTabState(): void
    {
        $person = [[
            'entity_type' => 'person',
            'title' => 'Christopher Nolan',
            'filter_rules' => [['source' => 'people', 'field' => 'person', 'operator' => 'eq', 'values' => ['Christopher Nolan']]],
        ]];
        $html = $this->render($person, allLibraries: false, jumpLinks: new JumpLinks(self::TAB, true, false, false));

        self::assertSame(['q' => 'nolan'] + self::TAB, self::hrefParams($html, 'search-all'));
        $personParams = self::hrefParams($html, 'select-suggestion-filter');
        self::assertSame('/shows', $personParams['path'] ?? null);
        self::assertSame('3', $personParams['library_ids'] ?? null);
        self::assertIsString($personParams['temp_filters'] ?? null);
        self::assertStringContainsString('Christopher Nolan', $personParams['temp_filters']);
    }

    /** A title is a jump, so with Keep Temporary Filter on its href keeps the tab's tag. */
    public function testATitleRowKeepsTheTagWhenTheJumpKeepsIt(): void
    {
        $title = [['entity_type' => 'series', 'title' => 'Show', 'title_path' => '/shows/Show', 'filter_rules' => []]];

        $kept = self::hrefParams($this->render($title, jumpLinks: new JumpLinks(self::TAB, true, false, true)), 'select-suggestion-title');
        $dropped = self::hrefParams($this->render($title, jumpLinks: new JumpLinks(self::TAB, true, false, false)), 'select-suggestion-title');

        self::assertSame('/shows/Show', $kept['path'] ?? null);
        self::assertSame(self::TAB['temp_filters'], $kept['temp_filters'] ?? null);
        self::assertArrayNotHasKey('temp_filters', $dropped);
    }

    /**
     * The search box finds media in the media table, so a page's name offers no page. Each page
     * has a search of its own, and Enter on a page's name still searches the table for it.
     */
    public function testAPagesNameOffersNoPage(): void
    {
        foreach (['matches', 'staged', 'files', 'Metadata Matches', 'tasks', 'help', 'metadata'] as $query) {
            $html = $this->render([], vars: ['query' => $query]);

            self::assertStringNotContainsString('role="presentation">Pages</div>', $html, $query);
            foreach (['/metadata-matches"', '/staged"', '/settings/metadata"', '/settings/tasks"'] as $href) {
                self::assertStringNotContainsString('href="' . $href, $html, $query . ' offers no page');
            }
            self::assertStringContainsString('search-suggestion-search-all is-highlighted', $html, $query . ' leaves Enter on the search');
        }
    }

    /**
     * @param list<array<string, mixed>> $suggestions
     * @param array<string, mixed> $vars further variables of the partial
     */
    private function render(
        array $suggestions,
        bool $allLibraries = true,
        bool $keepPreset = true,
        ?JumpLinks $jumpLinks = null,
        array $vars = [],
    ): string {
        $items = $suggestions;
        $topSearchAllLibraries = $allLibraries;
        $jumpKeepsFilterPreset = $keepPreset;
        $query = 'nolan';
        $has_more = false;
        $shown_count = count($items);
        extract($vars);

        ob_start();
        try {
            include __DIR__ . '/../../../../src/Web/Views/partials/top-search-suggestions.php';
        } finally {
            $html = (string) ob_get_clean();
        }

        return $html;
    }
}
