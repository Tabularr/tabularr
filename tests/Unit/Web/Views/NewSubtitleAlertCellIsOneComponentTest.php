<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\MediaProcessing\Subtitles\Checks\NewSubtitleListing;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleReason;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleSource;
use App\MediaProcessing\Subtitles\Facts\SubtitleRowFacts;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\NewSubtitleAlert;
use App\Web\Presenters\NewSubtitleAlerts;
use App\Web\Presenters\NewSubtitlePageRow;
use App\Web\Presenters\NewSubtitlesView;
use App\Web\Services\SubtitleManager\SubtitleAction;
use DOMDocument;
use DOMElement;
use DOMNodeList;
use DOMXPath;
use PHPUnit\Framework\TestCase;

/**
 * Every chip and every button of the Alerts column of New Subtitles, and of the strip of Edit
 * Subtitles that repeats the row's alerts, is the alert chip of `badge.css`, so they share one
 * height, one padding, and one baseline, and a cell that wraps lines its second line up with its
 * first. A chip is the element itself rather than a badge inside a wrapper, because a wrapper set
 * the badge on the wrapper's line of text, a pixel or two below a badge that was a button.
 *
 * A chip that opens a step is a button, `alert-chip--opens`, and a chip that only shows its
 * sentence in a tooltip is not, so only the first takes the hover of a button.
 */
final class NewSubtitleAlertCellIsOneComponentTest extends TestCase
{
    private const string ROW = __DIR__ . '/../../../../src/Web/Views/partials/new-subtitles-row.php';
    private const string STRIP = __DIR__ . '/../../../../src/Web/Views/partials/new-subtitles-strip.php';

    public function testEveryChipAndButtonOfTheRowsAlertsCellIsTheAlertChip(): void
    {
        $listing = new NewSubtitleListing(8, 108, null, 'Show - S01E08.en.srt', '/media/tv/Show/Show - S01E08.en.srt', NewSubtitleSource::Scan, NewSubtitleReason::VideoChanged, '2026-11-28 10:00:00', null, 1, 'Show', 2020, 'series', 1, 8);
        $pageRow = new NewSubtitlePageRow($listing, NewSubtitlesView::Waiting, '', 'en', 'English', false, false, false, '', '', NewSubtitleAlerts::of(NewSubtitleReason::VideoChanged, SubtitleRowFacts::describe(null, null, null)), offersSpeechCheck: true);

        $cell = self::cell(self::render(self::ROW, ['pageRow' => $pageRow, 'dateFormatter' => null]), 'ns-alerts');

        self::assertCellIsOneComponent($cell, ['Video changed'], ['Not read yet'], ['Check Against Audio']);
    }

    public function testEveryChipOfTheStripsAlertsIsTheAlertChip(): void
    {
        $alerts = [
            new NewSubtitleAlert('Ends 96 min late', 'The last line ends 96 minutes after the video.', BadgeTone::Warning, step: SubtitleAction::Sync),
            new NewSubtitleAlert('Lines missing', 'The subtitle has fewer lines than the other subtitles of the video.', BadgeTone::Warning),
        ];

        $cell = self::cell(self::render(self::STRIP, ['newSubtitleId' => 8, 'alerts' => $alerts, 'waiting' => true]), 'ns-strip-alerts');

        self::assertCellIsOneComponent($cell, ['Ends 96 min late'], ['Lines missing'], []);
    }

    /**
     * The strip sits in Edit Subtitles, so the tooltip of a chip there names only the step a click
     * opens, while the row of New Subtitles says the step opens in Edit Subtitles.
     */
    public function testTheStripsChipNamesOnlyTheStepItOpens(): void
    {
        $alert = new NewSubtitleAlert('Lines 2.8 s late', 'The lines start 2.8 s after the speech.', BadgeTone::Warning, step: SubtitleAction::Sync);

        $cell = self::cell(self::render(self::STRIP, ['newSubtitleId' => 8, 'alerts' => [$alert], 'waiting' => true]), 'ns-strip-alerts');
        $buttons = (new DOMXPath($cell->ownerDocument ?? new DOMDocument()))->query('./button', $cell);
        self::assertInstanceOf(DOMNodeList::class, $buttons);
        $chip = $buttons->item(0);

        self::assertInstanceOf(DOMElement::class, $chip);
        self::assertSame('The lines start 2.8 s after the speech. Click the alert to open Basic Sync.', $chip->getAttribute('data-tooltip'));
        self::assertSame('Click the alert to open Basic Sync in Edit Subtitles.', $alert->stepSentence());
    }

    /**
     * @param list<string> $openers The chips that open a step, by their label.
     * @param list<string> $notes   The chips that only show a tooltip, by their label.
     * @param list<string> $actions The buttons, by their name.
     */
    private static function assertCellIsOneComponent(DOMElement $cell, array $openers, array $notes, array $actions): void
    {
        $xpath = new DOMXPath($cell->ownerDocument ?? new DOMDocument());
        $foundOpeners = [];
        $foundNotes = [];
        $foundActions = [];
        foreach ($xpath->query('.//*[contains(concat(" ", normalize-space(@class), " "), " badge ")]', $cell) ?: [] as $badge) {
            self::assertInstanceOf(DOMElement::class, $badge);
            self::assertTrue($badge->parentNode === $cell, 'A chip is a child of the cell itself, never a badge inside a wrapper, whose line of text set it lower than its neighbors: ' . trim($badge->textContent));
            self::assertContains('alert-chip', self::classes($badge), 'Every chip of the cell is the alert chip: ' . trim($badge->textContent));
            // The callout of the strip keeps a number with its unit, as in 96 min, by a non-breaking space.
            $label = trim(str_replace("\u{a0}", ' ', $badge->textContent));
            if (in_array('alert-chip--opens', self::classes($badge), true)) {
                self::assertSame('button', $badge->tagName, 'A chip that opens a step is a button: ' . $label);
                $foundOpeners[] = $label;
            } else {
                self::assertNotSame('button', $badge->tagName, 'A chip that opens nothing is no button: ' . $label);
                if ($badge->hasAttribute('data-tooltip')) {
                    self::assertSame('0', $badge->getAttribute('tabindex'), 'A keyboard reaches the tooltip of a chip that opens nothing: ' . $label);
                }
                $foundNotes[] = $label;
            }
        }
        foreach ($xpath->query('./button', $cell) ?: [] as $button) {
            self::assertInstanceOf(DOMElement::class, $button);
            if (in_array('badge', self::classes($button), true)) {
                continue;
            }
            self::assertSame(['btn', 'alert-chip-action'], self::classes($button), 'A button of the cell is the alert chip\'s action, as tall as a chip: ' . trim($button->textContent));
            $foundActions[] = trim($button->textContent);
        }

        self::assertSame($openers, $foundOpeners, 'The chips that open a step.');
        self::assertSame($notes, $foundNotes, 'The chips that only show a tooltip.');
        self::assertSame($actions, $foundActions, 'The buttons of the cell.');
    }

    /**
     * @param array<string, mixed> $variables
     */
    private static function render(string $view, array $variables): string
    {
        extract($variables, EXTR_SKIP);
        ob_start();
        include $view;

        return (string) ob_get_clean();
    }

    private static function cell(string $html, string $class): DOMElement
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>');
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $found = (new DOMXPath($document))->query('//*[contains(concat(" ", normalize-space(@class), " "), " ' . $class . ' ")]');
        $cell = $found === false ? null : $found->item(0);
        self::assertInstanceOf(DOMElement::class, $cell, 'The view draws no ' . $class . '.');

        return $cell;
    }

    /** @return list<string> */
    private static function classes(DOMElement $element): array
    {
        return array_values(array_filter(explode(' ', $element->getAttribute('class')), static fn(string $name): bool => $name !== ''));
    }
}
