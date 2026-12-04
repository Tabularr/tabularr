<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Web\Controllers\PathListMode;
use App\Web\Presenters\JumpLinks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Verifies path rows, grouping, search and empty states on both surfaces. */
final class PathNavPathListsTest extends TestCase
{
    private const string PARTIALS = __DIR__ . '/../../../../src/Web/Views/partials/';

    /**
     * @param array<int, array{path: string}> $history
     * @param array<string, string> $favoriteIds
     */
    private static function renderHistory(
        array  $history,
        JumpLinks $jumpLinks,
        PathListMode $mode = PathListMode::Navigate,
        array $favoriteIds = [],
    ): string {
        ob_start();
        try {
            include self::PARTIALS . 'path-list-recent.php';
        } finally {
            $html = (string) ob_get_clean();
        }

        return $html;
    }

    /**
     * @param array<int, array<string, string>> $favorites
     * @param array{path: string, label: string, group: string, icon: string, editId: string}|null $form
     */
    private static function renderFavorites(
        array  $favorites,
        JumpLinks $jumpLinks,
        PathListMode $mode = PathListMode::Navigate,
        ?array $form = null,
    ): string {
        ob_start();
        try {
            include self::PARTIALS . 'path-list-favorites.php';
        } finally {
            $html = (string) ob_get_clean();
        }

        return $html;
    }

    /** The tab a list request describes: a library, a preset, a search and a tag. */
    private const array TAB = [
        'library_ids' => '3',
        'filter_preset_id' => '11',
        'q' => 'dark',
        'temp_filters' => '[{"field":"title_tags"}]',
        'task_result_job_id' => '7',
    ];

    /** @param array<string, string> $tab */
    private static function links(bool $keepsPreset, bool $keepsSearch = false, bool $keepsTempFilter = false, array $tab = []): JumpLinks
    {
        return new JumpLinks($tab, $keepsPreset, $keepsSearch, $keepsTempFilter);
    }

    /**
     * A row is a jump, so with Keep Filter Preset off the href names No Preset, which the
     * server would otherwise restore.
     */
    public function testAJumpHrefNamesNoPresetWhenTheJumpDropsIt(): void
    {
        $html = self::renderHistory([['path' => '/media/tv']], self::links(false));

        self::assertStringContainsString('href="/media?path=%2Fmedia%2Ftv&amp;filter_preset_id=__none__"', $html);
        self::assertStringNotContainsString('library_ids', $html);
    }

    /** With Keep Filter Preset on and no tab state sent, only the path travels. */
    public function testTheHrefCarriesOnlyThePathWhenTheJumpKeepsThePreset(): void
    {
        $html = self::renderHistory([['path' => '/media/tv']], self::links(true));

        self::assertStringContainsString('href="/media?path=%2Fmedia%2Ftv"', $html);
        self::assertStringNotContainsString('filter_preset_id', $html);
    }

    /**
     * The href names the tab's library and preset, and its search and temporary filter while
     * their Keep switches are on, which is what a left click keeps.
     */
    public function testTheHrefCarriesWhatTheJumpKeepsFromTheTab(): void
    {
        $html = self::renderHistory([['path' => '/media/tv']], self::links(true, true, true, self::TAB));

        self::assertStringContainsString('href="' . htmlspecialchars('/media?' . http_build_query([
            'path' => '/media/tv',
            'library_ids' => '3',
            'filter_preset_id' => '11',
            'q' => 'dark',
            'temp_filters' => '[{"field":"title_tags"}]',
        ], '', '&', PHP_QUERY_RFC3986), ENT_QUOTES) . '"', $html);
    }

    /** With the Keep switches off the search and the temporary filter stay behind. */
    public function testTheHrefLeavesWhatTheJumpDrops(): void
    {
        $html = self::renderHistory([['path' => '/media/tv']], self::links(true, false, false, self::TAB));

        self::assertStringNotContainsString('temp_filters', $html);
        self::assertStringNotContainsString('&amp;q=', $html);
        self::assertStringContainsString('filter_preset_id=11', $html);
    }

    /** A jump to a folder leaves the task results view, so the href never names it. */
    public function testATaskResultsViewNeverTravelsInAJumpHref(): void
    {
        $html = self::renderHistory([['path' => '/media/tv']], self::links(true, true, true, self::TAB));

        self::assertStringNotContainsString('task_result_job_id', $html);
    }

    /** Only favorites inside a named group carry the indentation marker. */
    #[DataProvider('modes')]
    public function testGroupedFavoritesHaveIndentedRows(PathListMode $mode): void
    {
        $html = self::renderFavorites([
            ['id' => '1', 'path' => '/media/tv', 'label' => 'TV', 'group' => 'Shows'],
            ['id' => '2', 'path' => '/media/movies', 'label' => 'Movies', 'group' => ''],
        ], self::links(true), mode: $mode);

        self::assertSame(1, substr_count($html, 'jump-list-row--grouped'));
        self::assertStringContainsString('jump-list-group', $html);
    }

    /** Favorites builds the same href from the same helper. */
    public function testAFavoriteRowCarriesTheSameKindOfHref(): void
    {
        $html = self::renderFavorites(
            [['id' => '1', 'path' => '/media/tv', 'label' => 'TV', 'icon' => 'fa-tv', 'group' => '']],
            self::links(false),
        );

        self::assertStringContainsString('href="/media?path=%2Fmedia%2Ftv&amp;filter_preset_id=__none__"', $html);
        self::assertStringContainsString('data-path-list-choose', $html);
    }

    /**
     * Recent Paths carries the same search box the tags panel does, over its own body,
     * and each row is searchable by the path text it shows.
     */
    #[DataProvider('modes')]
    public function testRecentPathsCarriesTheSharedSearchBox(PathListMode $mode): void
    {
        $html = self::renderHistory([['path' => '/media/tv']], self::links(true), mode: $mode);

        self::assertStringContainsString('data-jump-list-search', $html);
        self::assertStringContainsString('data-jump-list-search-text="/media/tv"', $html);
        self::assertStringContainsString('No paths match.', $html);
    }

    /** Favorites has no search box. Its list is a handful of shorthand names. */
    #[DataProvider('modes')]
    public function testFavoritesHasNoSearchBox(PathListMode $mode): void
    {
        $html = self::renderFavorites(
            [['id' => '1', 'path' => '/media/tv', 'label' => 'TV', 'icon' => 'fa-tv', 'group' => '']],
            self::links(true),
            mode: $mode,
        );

        self::assertDoesNotMatchRegularExpression('/data-jump-list-search[\s>]/', $html);
    }

    /** An empty list says so rather than rendering an empty body. */
    #[DataProvider('modes')]
    public function testEachListHasItsOwnEmptyState(PathListMode $mode): void
    {
        self::assertStringContainsString('No recent paths yet.', self::renderHistory([], self::links(true), mode: $mode));
        $favorites = self::renderFavorites([], self::links(true), mode: $mode);
        self::assertStringContainsString(
            '<div class="empty-state empty-state--sm"><span>No favorites yet.</span></div>',
            $favorites,
        );
    }
    /** @return array<string, array{PathListMode}> */
    public static function modes(): array
    {
        return ['navigate' => [PathListMode::Navigate], 'pick' => [PathListMode::Pick]];
    }

    #[DataProvider('modes')]
    public function testRowElementAndSharedHooksFollowTheModeWithoutIds(PathListMode $mode): void
    {
        $favorites = self::renderFavorites([['id' => '1', 'path' => '/media/TV', 'label' => 'Shows', 'group' => 'Library']], self::links(true), mode: $mode);
        $recent = self::renderHistory([['path' => '/media/TV']], self::links(true), mode: $mode);
        foreach ([$favorites, $recent] as $html) {
            self::assertStringNotContainsString(' id=', $html);
            self::assertStringContainsString('data-jump-list', $html);
            self::assertStringContainsString('data-path="/media/TV"', $html);
            self::assertStringContainsString($mode === PathListMode::Pick ? '<button class="menu-item jump-list-link"' : '<a class="menu-item jump-list-link"', $html);
            if ($mode === PathListMode::Pick) {
                self::assertStringNotContainsString('href=', $html);
            }
        }
        if ($mode === PathListMode::Pick) {
            self::assertStringContainsString('jump-list-sub', $favorites);
        }
    }

    /** A Recent row that is already a favorite shows a lit star that edits it, without a hover. */
    #[DataProvider('modes')]
    public function testARecentRowThatIsAFavoriteOffersEditInsteadOfAdd(PathListMode $mode): void
    {
        $html = self::renderHistory(
            [['path' => '/media/TV/'], ['path' => '/media/Movies']],
            self::links(true),
            mode: $mode,
            favoriteIds: ['/media/TV' => 'fav-1'],
        );

        self::assertMatchesRegularExpression(
            '#<div class="jump-list-actions jump-list-actions--shown">\s*<button[^>]+data-path-list-action="edit-favorite"\s+data-id="fav-1"#',
            $html,
        );
        self::assertSame(1, substr_count($html, 'data-path-list-action="favorite"'));
        self::assertStringContainsString('data-path="/media/Movies"', $html);
    }

    /** The header names the open form and drops Add, and the row text is phrasing content a button may hold. */
    #[DataProvider('modes')]
    public function testAnOpenFormRetitlesTheHeaderAndHidesAdd(PathListMode $mode): void
    {
        $favorites = [['id' => '1', 'path' => '/media/TV', 'label' => 'Shows', 'group' => '']];
        $list = self::renderFavorites($favorites, self::links(true), mode: $mode);
        $add = self::renderFavorites($favorites, self::links(true), mode: $mode, form: ['path' => '/media/New', 'label' => '', 'group' => '', 'icon' => 'fa-folder', 'editId' => '']);
        $edit = self::renderFavorites($favorites, self::links(true), mode: $mode, form: ['path' => '/media/TV', 'label' => 'Shows', 'group' => '', 'icon' => 'fa-folder', 'editId' => '1']);

        self::assertStringContainsString('data-path-list-action="add"', $list);
        self::assertStringContainsString('</i>Favorites</span>', $list);
        self::assertStringContainsString('<span class="jump-list-text">', $list);
        self::assertStringNotContainsString('<div class="jump-list-text">', $list);
        foreach ([$add, $edit] as $html) {
            self::assertStringNotContainsString('data-path-list-action="add"', $html);
            self::assertStringContainsString('class="btn btn--sm btn--primary"', $html);
        }
        self::assertStringContainsString('</i>Add favorite</span>', $add);
        self::assertStringContainsString('</i>Edit favorite</span>', $edit);
    }
}
