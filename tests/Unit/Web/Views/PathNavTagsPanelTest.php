<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Library\TitleTags\Models\TitleTag;
use App\Library\TitleTags\Models\TitleTagUsage;
use App\Web\Presenters\JumpLinks;
use PHPUnit\Framework\TestCase;

/**
 * The tags panel's own markup, rendered rather than described.
 *
 * The controller test stubs the renderer and can only say which values reached the
 * partial. What the panel promises is in the HTML: pinned rows first, the gap drawn
 * on the first unpinned row and nowhere else, a thumbtack whose lit state and
 * `aria-pressed` agree, and an href that is the clean tag view or the scoped one
 * depending on `ui.tags_all_libraries`.
 */
final class PathNavTagsPanelTest extends TestCase
{
    private const string PARTIALS = __DIR__ . '/../../../../src/Web/Views/partials/';

    /** One catalog row, at the count the panel will print. */
    private static function usage(string $key, string $label, int $titles = 0): TitleTagUsage
    {
        return TitleTagUsage::fromRow([
            'id' => 1,
            'tag_key' => $key,
            'label' => $label,
            'label_normalized' => mb_strtolower($label),
            'description' => '',
            'color' => null,
            'icon' => null,
            'is_archived' => 0,
            'sort_order' => 0,
            'created_at' => '2026-01-01 00:00:00',
            'updated_at' => '2026-01-01 00:00:00',
            'effective_title_count' => $titles,
        ]);
    }

    /**
     * @param list<TitleTagUsage> $tags
     * @param list<string> $pinnedKeys
     */
    private static function render(
        array  $tags,
        array  $pinnedKeys = [],
        bool   $tagsAllLibraries = true,
        ?JumpLinks $jumpLinks = null,
        string $notice = '',
    ): string {
        ob_start();
        try {
            include self::PARTIALS . 'path-nav-tags.php';
        } finally {
            $html = (string) ob_get_clean();
        }

        return $html;
    }

    /**
     * The tag key of every row, in the order the panel drew them.
     *
     * @return list<string>
     */
    private static function rowOrder(string $html): array
    {
        preg_match_all('/data-action="path-nav-tag-go"\s+data-tag-key="([^"]+)"/', $html, $matches);

        return $matches[1];
    }

    /** The one row markup for a key, from its opening div to the next one. */
    private static function row(string $html, string $key): string
    {
        $rows = preg_split('/(?=<div class="menu-row path-nav-tag-row)/', $html);
        self::assertIsArray($rows);
        foreach ($rows as $row) {
            if (str_contains($row, 'data-tag-key="' . $key . '"')) {
                return $row;
            }
        }

        self::fail('No row for ' . $key . ' in the rendered panel.');
    }

    public function testPinnedRowsComeFirstInTheOrderTheyWereGiven(): void
    {
        $html = self::render(
            // The controller hands the partial the finished order; the partial draws it.
            [self::usage('gamma', 'Gamma'), self::usage('beta', 'Beta'), self::usage('alpha', 'Alpha')],
            ['gamma', 'beta'],
        );

        self::assertSame(['gamma', 'beta', 'alpha'], self::rowOrder($html));
    }

    /**
     * The gap is the only sectioning the panel has, since there are no Pinned and
     * All headings. It belongs to the first unpinned row and to no other, and to no
     * row at all when nothing is pinned. A gap above the first row of a list with no
     * pinned group reads as a heading for a group that is not there.
     */
    public function testTheGapIsDrawnOnTheFirstUnpinnedRowAndOnlyWhenSomethingIsPinned(): void
    {
        $html = self::render(
            [self::usage('gamma', 'Gamma'), self::usage('alpha', 'Alpha'), self::usage('beta', 'Beta')],
            ['gamma'],
        );

        self::assertStringNotContainsString('--group-start', self::row($html, 'gamma'));
        self::assertStringContainsString('path-nav-tag-row--group-start', self::row($html, 'alpha'));
        self::assertStringNotContainsString('--group-start', self::row($html, 'beta'));

        $unpinned = self::render([self::usage('alpha', 'Alpha'), self::usage('beta', 'Beta')]);
        self::assertStringNotContainsString('--group-start', $unpinned);
    }

    /**
     * The thumbtack is the whole pinned/unpinned signal, so its class and its
     * `aria-pressed` have to say the same thing. A lit tack reporting `false` tells a
     * screen reader the opposite of what the sighted user sees.
     */
    public function testTheThumbtackStateAndItsAriaPressedAgree(): void
    {
        $html = self::render([self::usage('gamma', 'Gamma'), self::usage('alpha', 'Alpha')], ['gamma']);

        $pinned = self::row($html, 'gamma');
        self::assertStringContainsString('path-nav-tag-row is-pinned', $pinned);
        self::assertStringContainsString('path-nav-tag-pin-btn is-pinned', $pinned);
        self::assertStringContainsString('aria-pressed="true"', $pinned);
        self::assertStringContainsString('data-pinned="1"', $pinned);
        self::assertStringContainsString('Unpin Gamma', $pinned);

        $unpinned = self::row($html, 'alpha');
        self::assertStringNotContainsString('is-pinned', $unpinned);
        self::assertStringContainsString('aria-pressed="false"', $unpinned);
        self::assertStringContainsString('data-pinned="0"', $unpinned);
        self::assertStringContainsString('Pin Alpha', $unpinned);
    }

    /**
     * An unused tag stays in the list with a muted 0. The count is titles, and the
     * tooltip says which titles, because with the setting off the click narrows to
     * the current folder while the number does not.
     */
    public function testTheCountIsMutedAtZeroAndSaysWhatItCounts(): void
    {
        $html = self::render([self::usage('kids', 'Kids'), self::usage('anime', 'Anime', 1744)]);

        self::assertStringContainsString('path-nav-tag-count is-empty">0<', self::row($html, 'kids'));
        self::assertStringContainsString('0 titles in the library carry this tag', self::row($html, 'kids'));
        self::assertStringContainsString('path-nav-tag-count">1,744<', self::row($html, 'anime'));
        self::assertStringContainsString('1,744 titles in the library carry this tag', self::row($html, 'anime'));
    }

    /** One title is not "1 titles". */
    public function testASingleTitleIsSaidInTheSingular(): void
    {
        $html = self::render([self::usage('anime', 'Anime', 1)]);

        self::assertStringContainsString('1 title in the library carries this tag', $html);
    }

    /**
     * An empty catalog and a search that matched nothing are different facts and get
     * different empty states. The no-match line is rendered hidden beside the rows,
     * because the client reveals it; an install with no tags at all never has it, and
     * leaves creation to the Manage action in the header.
     */
    public function testTheTwoEmptyStatesAreDifferentThings(): void
    {
        $empty = self::render([]);
        self::assertStringContainsString('No tags yet.', $empty);
        self::assertStringContainsString('/settings/tags', $empty);
        self::assertStringNotContainsString('Create one', $empty);
        self::assertStringNotContainsString('data-jump-list-no-match', $empty);

        $populated = self::render([self::usage('anime', 'Anime')]);
        self::assertStringNotContainsString('No tags yet.', $populated);
        self::assertStringContainsString('<div class="empty-state empty-state--sm" data-jump-list-no-match hidden>', $populated);
        self::assertStringContainsString('No tags match.', $populated);
    }

    /**
     * The href is where the setting is decided, once, on the server. With it on the row
     * opens the tag in every library and keeps what the jump keeps, the preset and, with
     * Keep Search on, the search. With it off every place and lens of the tab travels with
     * the rule, so a Ctrl-click lands where the left click would have.
     */
    public function testTheHrefFollowsTheAllLibrariesSetting(): void
    {
        $esc = static fn(string $url): string => htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
        $rule = TitleTag::filterRulesJson('anime');
        $tab = ['path' => '/media/tv', 'library_ids' => '3', 'filter_preset_id' => 'p1', 'q' => 'dark'];
        $query = static fn(array $params): string => '/media?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);

        $everywhere = self::render([self::usage('anime', 'Anime')], jumpLinks: new JumpLinks($tab, true, true, false));
        self::assertStringContainsString('href="' . $esc($query([
            'temp_filters' => $rule,
            'library_ids' => '__all__',
            'filter_preset_id' => 'p1',
            'q' => 'dark',
        ])) . '"', $everywhere);

        $scoped = self::render(
            [self::usage('anime', 'Anime')],
            tagsAllLibraries: false,
            jumpLinks: new JumpLinks($tab, false, false, false),
        );
        self::assertStringContainsString('href="' . $esc($query(['temp_filters' => $rule] + $tab)) . '"', $scoped);
    }

    /** The header offers Manage and nothing that creates, merges or archives a tag. */
    public function testTheHeaderOffersManageAndNoTagEditing(): void
    {
        $html = self::render([self::usage('anime', 'Anime')]);

        self::assertStringContainsString('href="/settings/tags"', $html);
        self::assertStringContainsString('>Manage</a>', $html);
        self::assertStringNotContainsString('New tag', $html);
    }

    /** The pin cap's refusal is shown above the list, and the list is still there. */
    public function testANoticeIsShownAboveTheListWithoutReplacingIt(): void
    {
        $html = self::render([self::usage('anime', 'Anime')], notice: 'Pin limit reached (20). Unpin one first.');

        self::assertStringContainsString('<div class="jump-list-notice">Pin limit reached (20).', $html);
        self::assertStringContainsString('data-tag-key="anime"', $html);
        self::assertLessThan(
            strpos($html, 'data-tag-key="anime"') ?: 0,
            strpos($html, 'jump-list-notice') ?: 0,
        );
    }

    /** The search box the panel shares with Recent Paths names this panel's body. */
    public function testTheSearchBoxNamesTheTagsBody(): void
    {
        $html = self::render([self::usage('anime', 'Anime')]);

        self::assertStringContainsString('data-jump-list-search', $html);
        self::assertStringContainsString('id="path-nav-tags-body"', $html);
        self::assertStringContainsString('data-jump-list-search-text="anime anime"', $html);
    }
}
