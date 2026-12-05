<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Core\Utils\DateFormatter;
use App\Library\TitleTags\Sync\TagSyncMode;
use App\Web\Config\Icon;
use App\Web\Query\TagConnectionSummary;
use App\Web\Query\TagPageSummary;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The connection cards above the Title Tags page: how wide a card may get, and how its footer
 * says when the connection last synced.
 */
final class TagConnectionCardsViewTest extends TestCase
{
    private const string CSS = __DIR__ . '/../../../../web/assets/css/app/settings-title-tags-page.css';

    /**
     * A card whose connection syncs shows the Sync Now icon in place of the word Synced, and its
     * tooltip and its hidden text still say the whole sentence.
     */
    public function testTheFooterShowsTheSyncIconInPlaceOfTheWordSynced(): void
    {
        $html = $this->cards(TagSyncMode::Automatic, gmdate('Y-m-d H:i:s', time() - 14 * 60));

        self::assertMatchesRegularExpression(
            '/<span class="ttag-sync-app-when ttag-sync-app-when--synced" data-tooltip="Synced 14 minutes ago">'
            . preg_quote(Icon::Rescan->html(), '/')
            . '<span class="sr-only">Synced <\/span><time [^>]*>14 minutes ago<\/time><\/span>/',
            $html,
        );
        self::assertStringNotContainsString('>Synced <time', $html);
    }

    /** An Off connection's links still sync, and its card keeps its words. */
    public function testAnOffCardKeepsItsWords(): void
    {
        $html = $this->cards(TagSyncMode::Off, gmdate('Y-m-d H:i:s', time() - 14 * 60), 2);

        self::assertMatchesRegularExpression('/<span class="ttag-sync-app-when">Links synced <time [^>]*>14 minutes ago<\/time><\/span>/', $html);
        self::assertStringContainsString('<span class="ttag-sync-app-when">Not synced</span>', $this->cards(TagSyncMode::Automatic, null));
        self::assertStringContainsString('<span class="ttag-sync-app-when">Sync off</span>', $this->cards(TagSyncMode::Off, null, 0));
    }

    /**
     * The cards are wide enough that a footer never wraps and four stand in a row at the default
     * window width, where the area beside the settings menu is about 1,200 pixels wide.
     */
    public function testACardIsWideEnoughForItsFooterOnOneLine(): void
    {
        $css = (string) file_get_contents(self::CSS);
        self::assertSame(1, preg_match('/\.ttag-apps \{[^}]*grid-template-columns: repeat\(auto-fill, minmax\((\d+)px, 1fr\)\);/', $css, $match));
        $minimum = (int) ($match[1] ?? 0);

        self::assertGreaterThanOrEqual(250, $minimum, 'a narrower card wraps "1 of 12 tags" and its sync time');
        self::assertLessThanOrEqual(280, $minimum, 'a wider card leaves three to a row at the default width');
        self::assertMatchesRegularExpression('/\.ttag-sync-app-foot \{[^}]*flex-wrap: nowrap;/', $css);
    }

    private function cards(TagSyncMode $mode, ?string $lastRun, int $links = 1): string
    {
        $card = new TagConnectionSummary(1, 'Sonarr Main', 'sonarr', $mode, $lastRun, null, 12, $links, null, null);

        return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/settings/tags/apps.php', [
            'summary' => new TagPageSummary(0, 0, 0, 0, 0, [], [], 0, [$card], 0, 0, 0),
            'dateFormatter' => new DateFormatter(DateFormatter::FORMAT_RELATIVE, 'UTC'),
        ]);
    }
}
