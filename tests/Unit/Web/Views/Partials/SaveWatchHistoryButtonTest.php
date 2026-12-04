<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views\Partials;

use App\Web\Templating\ViewRenderer;
use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * Save Watch History in the header of the Watch History section on Settings → Backups. With no
 * media server to read from it is drawn unavailable, with the reason the dialog would give as its
 * tooltip, instead of opening a dialog that only says no server is there.
 */
final class SaveWatchHistoryButtonTest extends TestCase
{
    public function testWithNoServerTheButtonIsUnavailableAndSaysWhy(): void
    {
        $button = $this->button('Add Plex, Jellyfin, or Emby on the Settings → Connections page first.');

        self::assertSame('true', $button->getAttribute('aria-disabled'));
        self::assertSame('Add Plex, Jellyfin, or Emby on the Settings → Connections page first.', $button->getAttribute('data-tooltip'));
        self::assertFalse($button->hasAttribute('data-action'), 'Pressing it opens nothing.');
        self::assertFalse($button->hasAttribute('disabled'), 'The keyboard still reaches it, so its reason is heard.');
        self::assertFalse($button->hasAttribute('aria-haspopup'));
    }

    public function testWithAServerTheButtonOpensTheDialog(): void
    {
        $button = $this->button('');

        self::assertSame('watch-history.open-save', $button->getAttribute('data-action'));
        self::assertFalse($button->hasAttribute('aria-disabled'));
        self::assertFalse($button->hasAttribute('data-tooltip'));
    }

    private function button(string $unavailable): DOMElement
    {
        $html = new CheckedViewRenderer(dirname(__DIR__, 5) . '/src/Web/Views')->render('partials/settings/backups/section-watch-history.php', [
            'sectionHead' => static fn(string $id, string $actions = ''): string => '<header>' . $actions . '</header>',
            'watchHistoryUnavailable' => $unavailable,
        ]);
        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>', LIBXML_NOERROR);
        $found = new DOMXPath($document)->query('//section[@id="watch-history"]/header/button[@data-setting-key="backups.save_watch_history"]');
        $button = $found === false ? null : $found->item(0);
        self::assertInstanceOf(DOMElement::class, $button);

        return $button;
    }
}
