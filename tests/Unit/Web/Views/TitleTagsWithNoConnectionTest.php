<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Web\Query\TagPageSummary;
use PHPUnit\Framework\TestCase;

/**
 * Settings → Title Tags with no Sonarr, Radarr, Lidarr, Plex, Jellyfin, or Emby connection says so once, in an
 * info callout as wide as the page.
 *
 * The page lists one card for each connection in a grid of columns at least 220 px wide. The
 * message that stands in for the cards is a small info callout that spans the whole row, as the
 * info callout on Settings → Tasks does, with no close button, because it states what is true
 * until a connection is added. An empty state inside any other grid takes the whole row too,
 * because one card's column squeezed such a message into a narrow stack of lines. The header
 * line says that no app is turned on, rather than that no app is looking for new tags, which
 * reads as if an app were there and idle, or that none is connected, which is wrong while a
 * connection is there but off, because the page lists only the connections that are on.
 */
final class TitleTagsWithNoConnectionTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../../..';

    public function testTheHeaderLineSaysThatNoAppIsTurnedOn(): void
    {
        $headerSub = $this->headerSub();

        self::assertSame('0 tags, and no connection is turned on', $headerSub(new TagPageSummary(0, 0, 0, 0, 0, [], [], 0, [], 0, 0, 0)));
    }

    public function testAnEmptyStateTakesTheWholeRowOfAGrid(): void
    {
        $css = (string) file_get_contents(self::ROOT . '/web/assets/css/app/empty-state.css');
        self::assertSame(1, preg_match('/^\.empty-state \{([^}]*)\}/m', $css, $block), 'The .empty-state block is the first rule of its selector.');

        self::assertStringContainsString('grid-column: 1 / -1;', $block[1] ?? '');
    }

    public function testTheMessageIsAnInfoCalloutAcrossTheRowOfCards(): void
    {
        $view = (string) file_get_contents(self::ROOT . '/src/Web/Views/partials/settings/tags/apps.php');
        $css = (string) file_get_contents(self::ROOT . '/web/assets/css/app/settings-title-tags-page.css');

        self::assertStringContainsString("<div class=\"ttag-apps__none\">\n            <?= Callout::open(CalloutTone::Info, Icon::StatusInfo, small: true) ?>", $view);
        self::assertStringNotContainsString('EmptyState::', $view, 'The message is a callout, as the info callout on Settings → Tasks is.');
        self::assertSame(1, preg_match('/^\.ttag-apps__none \{([^}]*)\}/m', $css, $block));
        self::assertStringContainsString('grid-column: 1 / -1;', $block[1] ?? '');
    }

    /** @return callable(TagPageSummary): string */
    private function headerSub(): callable
    {
        require self::ROOT . '/src/Web/Views/partials/settings/tags/_header-sub.php';
        /** @var callable(TagPageSummary): string $headerSub */
        return $headerSub;
    }
}
