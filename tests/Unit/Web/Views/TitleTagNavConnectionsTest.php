<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Library\TitleTags\Sync\TagSyncMode;
use App\Web\Query\TagConnectionSummary;
use App\Web\Query\TagPageSummary;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The Connections list in the Title Tags page's side list shows every connection's link count,
 * whatever its sync mode, because a connection whose sync is Off still syncs its linked tags. An
 * Off connection is marked by a state dot that says "Sync off", as its sync card does, and never
 * by the word in place of its count.
 */
final class TitleTagNavConnectionsTest extends TestCase
{
    public function testAnOffConnectionShowsItsLinkCountAndIsMarkedOff(): void
    {
        $html = $this->render([
            new TagConnectionSummary(1, 'Lab Plex', 'plex', TagSyncMode::Off, null, null, 0, 5, null, null),
            new TagConnectionSummary(2, 'Lab Radarr', 'radarr', TagSyncMode::Review, null, null, 3, 2, 0, null),
            new TagConnectionSummary(3, 'Lab Sonarr', 'sonarr', TagSyncMode::Automatic, null, null, 3, 4, null, null),
        ]);

        $plex = $this->item($html, 'app:1');
        self::assertStringContainsString('<span class="ttag-nav-count">5</span>', $plex, 'An Off connection shows its five links.');
        self::assertStringNotContainsString('>Off<', $plex);
        self::assertStringContainsString('aria-label="Sync off"', $plex);
        self::assertStringContainsString(' is-off', $plex);

        foreach (['app:2' => '2', 'app:3' => '4'] as $view => $count) {
            $item = $this->item($html, $view);
            self::assertStringContainsString('<span class="ttag-nav-count">' . $count . '</span>', $item);
            self::assertStringNotContainsString('Sync off', $item, 'Only an Off connection is marked off.');
            self::assertStringNotContainsString(' is-off', $item);
        }
    }

    /** The one nav item of a view, from its anchor to its end. */
    private function item(string $html, string $view): string
    {
        $matched = preg_match('~<a [^>]*data-view="' . preg_quote($view, '~') . '"[^>]*>.*?</a>~s', $html, $match);
        self::assertSame(1, $matched, $view);

        return $match[0] ?? '';
    }

    /** @param list<TagConnectionSummary> $cards */
    private function render(array $cards): string
    {
        return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/settings/tags/nav.php', [
            'activeView' => 'all',
            'summary' => new TagPageSummary(2, 0, 0, 0, 0, [], [], 1, $cards, 0, 2, 0),
        ]);
    }
}
