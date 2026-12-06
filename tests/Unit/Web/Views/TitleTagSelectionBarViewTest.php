<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Library\TitleTags\Sync\TagSyncConnection;
use App\Library\TitleTags\Sync\TagSyncSettings;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The selection bar of the Title Tags panes, whose buttons drop their words and keep their icons
 * when the pane is too narrow to hold them on one line, so each button carries its name as its
 * tooltip and its accessible name, and its words sit in `.ttag-bulk-label`, which the stylesheet
 * hides.
 */
final class TitleTagSelectionBarViewTest extends TestCase
{
    private const array ACTIONS = [
        'data-ttag-set-group' => 'Set Group',
        'data-ttag-appearance' => 'Set Appearance…',
        'data-ttag-archive' => 'Archive',
        'data-ttag-set-direction' => 'Direction',
        'data-ttag-unlink-selected' => 'Unlink…',
    ];

    public function testEachActionKeepsItsNameAsItsTooltipWhenItsWordsAreHidden(): void
    {
        $html = $this->render(new TagSyncConnection(1, 'Radarr', 'radarr', TagSyncSettings::defaults(1)));

        foreach (self::ACTIONS as $marker => $name) {
            if (preg_match('~<button [^>]*' . $marker . '[^>]*>(.*?)</button>~s', $html, $button) !== 1) {
                self::fail('No button for ' . $name . '.');
            }
            $tag = substr($button[0], 0, (int) strpos($button[0], '>') + 1);
            self::assertStringContainsString('aria-label="' . $name . '"', $tag, $name);
            self::assertStringContainsString('data-tooltip="' . $name . '"', $tag, $name);
            self::assertStringContainsString('<span class="ttag-bulk-label">' . $name . '</span>', $button[1], $name);
        }
    }

    public function testOnlyTheBarOfAConnectionsListCarriesTheLinkActionsModifier(): void
    {
        self::assertStringContainsString('<div class="ttag-bulk ttag-bulk--links" data-ttag-bulk>', $this->render(new TagSyncConnection(1, 'Radarr', 'radarr', TagSyncSettings::defaults(1))));
        self::assertStringContainsString('<div class="ttag-bulk" data-ttag-bulk>', $this->render(null));
    }

    private function render(?TagSyncConnection $connection): string
    {
        return html_entity_decode((new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/settings/tags/_selection-bar.php', [
            'summary' => null,
            'linkConnection' => $connection,
        ]), ENT_QUOTES | ENT_HTML5);
    }
}
