<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Library\TitleTags\Models\RuleTagSend;
use App\Library\TitleTags\Models\TagGroup;
use App\Library\TitleTags\Sync\TagSyncMode;
use App\Web\Presenters\TagRemoteName;
use App\Web\Query\TagConnectionSummary;
use App\Web\Query\TagPageSummary;
use App\Web\Query\TagViewPage;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The Title Tags page names connections, groups, and a connection's own tags in its side list, in
 * the switch of the To review list, and in each row of its lists, and each name keeps its own
 * direction there, so "סרטים בעברית 4K" reads whole and its "4K" stays at its end, rather than
 * splitting into "סרטים בעברית 4" and a "K" on the other side.
 */
final class TitleTagNamesAreIsolatedTest extends TestCase
{
    private const string NAME = 'סרטים בעברית 4K';

    public function testTheSideListKeepsAConnectionNameAndAGroupNameWhole(): void
    {
        $html = $this->render('partials/settings/tags/nav.php', ['activeView' => 'all'], self::NAME, 'סדרות 2');

        self::assertStringContainsString('<span class="ttag-nav-label"><bdi>' . self::NAME . '</bdi></span>', $html);
        self::assertStringContainsString('<span class="ttag-nav-label"><bdi>סדרות 2</bdi></span>', $html);
        self::assertStringContainsString('<span class="ttag-nav-label">To review</span>', $html, 'A fixed word of the page is no name.');
    }

    /** A name that opens an isolate of its own has it closed inside its item, so the count beside it stays put. */
    public function testAnIsolateOpenedInANameIsClosedInItsItem(): void
    {
        $html = $this->render('partials/settings/tags/nav.php', ['activeView' => 'all'], "\u{2067}Kids", 'Shows');

        self::assertStringContainsString("<span class=\"ttag-nav-label\"><bdi data-bidi-close=\"\u{2069}\">\u{2067}Kids</bdi></span>", $html);
    }

    public function testTheToReviewSwitchKeepsAConnectionNameWhole(): void
    {
        $html = $this->render('partials/settings/tags/pane.php', [
            'view' => 'review', 'kind' => 'review', 'query' => ['view' => 'review'],
            'rows' => new TagViewPage([], 0, 1, 50, ['all' => 2, 'app:1' => 2]),
            'activeSort' => 'remote', 'activeDir' => 'asc', 'sortChanged' => false,
        ], self::NAME, 'Shows');

        self::assertMatchesRegularExpression('~hx-swap="outerHTML"><bdi>' . self::NAME . '</bdi> <span class="ttag-state-count">2</span></button>~u', $html);
        self::assertMatchesRegularExpression('~hx-swap="outerHTML">All <span class="ttag-state-count">2</span></button>~', $html);
    }

    /** A connection's own name for a tag is a name too, in every list that shows one. */
    public function testAConnectionTagNameIsIsolated(): void
    {
        self::assertStringContainsString('<code class="code-token code-token--clip"><bdi>' . self::NAME . '</bdi></code>', TagRemoteName::html(self::NAME));
    }

    /** A rule that sends its tags to a connection names each tag, which is a name a person chose. */
    public function testARuleSendNamesItsTagWhole(): void
    {
        $send = new RuleTagSend(3, self::NAME, 1, 'Radarr', 'radarr', null, null, false, '', true, []);
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/settings/tags/rule-sends.php', [
            'sends' => [$send], 'hasTags' => true, 'chosen' => null, 'shown' => [],
        ]);

        self::assertStringContainsString('<span class="ttag-rule-send-tag"><bdi>' . self::NAME . '</bdi></span>', $html);
    }

    /** @param array<string, mixed> $data */
    private function render(string $view, array $data, string $connectionName, string $groupName): string
    {
        $card = new TagConnectionSummary(1, $connectionName, 'radarr', TagSyncMode::Review, null, null, 2, 0, 2, null);
        $group = new TagGroup(4, $groupName, $groupName, null, 0, '[]', '2026-12-06 00:00:00', '2026-12-06 00:00:00');

        return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render($view, $data + [
            'summary' => new TagPageSummary(2, 0, 0, 0, 0, [$group], [4 => 1], 1, [$card], 0, 2, 0),
        ]);
    }
}
