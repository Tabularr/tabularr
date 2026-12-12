<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\MediaProcessing\Subtitles\Checks\NewSubtitleListing;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleReason;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleSource;
use App\MediaProcessing\Subtitles\Facts\SubtitleRowFacts;
use App\Web\Presenters\NewSubtitleAlerts;
use App\Web\Presenters\NewSubtitlePageRow;
use App\Web\Presenters\NewSubtitlesView;
use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\SubtitleTextLanguages;

/**
 * Every waiting row of New Subtitles shows the same buttons in the same places: Delete and
 * Blacklist, Review, Move to Trash, and Checked. A button that does not apply to a row is shown
 * off in its place, with a tooltip that says why, so no row leaves a gap where a button goes and
 * no button floats away from its column. While no subtitle manager connection is turned on, no row
 * shows Delete and Blacklist.
 *
 * A button that is off is `aria-disabled` rather than `disabled`, so the keyboard still reaches it
 * and the tooltip, which describes the focused control, reads its reason to a screen reader. It
 * carries nothing a click or HTMX acts on.
 *
 * Mirrors: src/Web/Views/partials/new-subtitles-row.php
 */
final class NewSubtitleRowButtonsKeepTheirPlacesTest extends TestCase
{
    private const string ROW = __DIR__ . '/../../../../src/Web/Views/partials/new-subtitles-row.php';

    public function testARowASubtitleManagerOffersShowsEveryButtonOnInItsPlace(): void
    {
        $buttons = self::buttons(self::row(NewSubtitleSource::Bazarr, asksManager: true, managerConnected: true));

        self::assertSame(['blacklist', 'review', 'trash', 'mark-checked'], array_keys($buttons));
        foreach ($buttons as $action => $button) {
            self::assertFalse(self::isOff($button), 'The button is on: ' . $action);
        }
        self::assertStringContainsString('btn--danger', $buttons['blacklist']->getAttribute('class'), 'Delete and Blacklist is red, as Move to Trash is, because it deletes the file too.');
        self::assertNotSame('', $buttons['blacklist']->getAttribute('hx-post'));
    }

    public function testARowNoSubtitleManagerOffersShowsDeleteAndBlacklistOffWithItsReason(): void
    {
        $buttons = self::buttons(self::row(NewSubtitleSource::Scan, asksManager: false, managerConnected: true));

        self::assertSame(['blacklist', 'review', 'trash', 'mark-checked'], array_keys($buttons));
        self::assertButtonIsOffWithItsReason($buttons['blacklist'], 'No subtitle manager offers Delete and Blacklist for this subtitle');
        self::assertFalse(self::isOff($buttons['trash']));
    }

    public function testASubtitleInsideTheVideoShowsMoveToTrashOffAndSaysEditTracksRemovesIt(): void
    {
        $buttons = self::buttons(self::row(NewSubtitleSource::Embedded, asksManager: false, managerConnected: true, track: 3));

        self::assertSame(['blacklist', 'review', 'trash', 'mark-checked'], array_keys($buttons));
        self::assertButtonIsOffWithItsReason($buttons['blacklist'], 'a subtitle inside the video');
        self::assertButtonIsOffWithItsReason($buttons['trash'], 'Edit Tracks');
    }

    public function testNoRowShowsDeleteAndBlacklistWhileNoSubtitleManagerIsConnected(): void
    {
        self::assertSame(['review', 'trash', 'mark-checked'], array_keys(self::buttons(self::row(NewSubtitleSource::Scan, asksManager: false, managerConnected: false))));
        self::assertSame(['review', 'trash', 'mark-checked'], array_keys(self::buttons(self::row(NewSubtitleSource::Embedded, asksManager: false, managerConnected: false, track: 3))));
    }

    /** No row keeps an empty place for a button, because a button that does not apply is shown off. */
    public function testNoRowKeepsAnEmptyPlaceForAButton(): void
    {
        $html = self::row(NewSubtitleSource::Embedded, asksManager: false, managerConnected: true, track: 3);

        self::assertStringNotContainsString('ns-no-blacklist', $html);
        self::assertStringNotContainsString('ns-no-trash', $html);
    }

    private static function assertButtonIsOffWithItsReason(DOMElement $button, string $reason): void
    {
        $name = $button->getAttribute('aria-label');
        self::assertTrue(self::isOff($button), 'The button is off: ' . $name);
        self::assertFalse($button->hasAttribute('disabled'), 'A button that is off stays in the tab order, so the keyboard reaches its reason: ' . $name);
        self::assertStringContainsString($reason, $button->getAttribute('data-tooltip'), 'The tooltip says why the button is off: ' . $name);
        self::assertStringEndsWith('.', $button->getAttribute('data-tooltip'), 'The tooltip is a whole sentence, as the tooltip of an alert is: ' . $name);
        foreach (['hx-post', 'hx-get', 'hx-confirm', 'data-action', 'data-url'] as $attribute) {
            self::assertFalse($button->hasAttribute($attribute), 'A button that is off acts on no click (' . $attribute . '): ' . $name);
        }
    }

    private static function isOff(DOMElement $button): bool
    {
        return $button->getAttribute('aria-disabled') === 'true' || $button->hasAttribute('disabled');
    }

    private static function row(NewSubtitleSource $source, bool $asksManager, bool $managerConnected, ?int $track = null): string
    {
        $listing = new NewSubtitleListing(8, 108, $track, 'Show - S01E08.en.srt', '/media/tv/Show/Show - S01E08.en.srt', $source, NewSubtitleReason::New, '2026-11-28 10:00:00', null, 1, 'Show', 2020, 'series', 1, 8);
        $pageRow = new NewSubtitlePageRow($listing, NewSubtitlesView::Waiting, '', 'en', 'English', false, false, false, '', '', NewSubtitleAlerts::of(NewSubtitleReason::New, SubtitleRowFacts::describe(null, null, null, language: SubtitleTextLanguages::english())), asksManager: $asksManager, managerConnected: $managerConnected);
        $dateFormatter = null;
        ob_start();
        include self::ROW;

        return (string) ob_get_clean();
    }

    /** @return array<string, DOMElement> The buttons of the row's last cell, by their row action, in their order. */
    private static function buttons(string $html): array
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>');
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $buttons = [];
        foreach ((new DOMXPath($document))->query('//*[contains(concat(" ", normalize-space(@class), " "), " ns-actions ")]/*') ?: [] as $element) {
            self::assertInstanceOf(DOMElement::class, $element);
            self::assertSame('button', $element->tagName, 'The cell holds buttons alone: ' . $element->getAttribute('class'));
            $buttons[$element->getAttribute('data-row-action')] = $element;
        }

        return $buttons;
    }
}
