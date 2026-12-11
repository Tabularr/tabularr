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
use DOMAttr;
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
 * In the row of New Subtitles an alert that does something when clicked is a button in its tone,
 * `btn alert-chip-action alert-chip-action--opens`, with a button's corner, hover, and focus, and
 * every badge of the cell is a label that only reports, which no click handler or link reaches.
 * The strip of Edit Subtitles still draws such an alert as a badge that is a button,
 * `alert-chip--opens`, and a chip that only shows its sentence in a tooltip is no button there.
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

        self::assertCellIsOneComponent($cell, ['Video changed'], ['Not read yet'], ['Check Against Audio'], clickableIsButton: true);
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
     * @param bool $clickableIsButton Whether an alert that opens a step is a button in its tone rather than a badge, as in the row of New Subtitles.
     */
    private static function assertCellIsOneComponent(DOMElement $cell, array $openers, array $notes, array $actions, bool $clickableIsButton = false): void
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
            if ($clickableIsButton) {
                self::assertBadgeOnlyReports($badge, $label);
            }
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
            $classes = self::classes($button);
            if ($clickableIsButton && in_array('alert-chip-action--opens', $classes, true)) {
                self::assertSame(['btn', 'alert-chip-action', 'alert-chip-action--opens'], array_values(array_filter($classes, static fn(string $name): bool => preg_match('/^alert-chip-action--(?!opens$)/', $name) !== 1)), 'An alert that opens a step is a button in its tone: ' . trim($button->textContent));
                $foundOpeners[] = trim(str_replace("\u{a0}", ' ', $button->textContent));
                continue;
            }
            self::assertSame(['btn', 'alert-chip-action'], $classes, 'A button of the cell is the alert chip\'s action, as tall as a chip: ' . trim($button->textContent));
            $foundActions[] = trim($button->textContent);
        }

        self::assertSame($openers, $foundOpeners, 'The chips that open a step.');
        self::assertSame($notes, $foundNotes, 'The chips that only show a tooltip.');
        self::assertSame($actions, $foundActions, 'The buttons of the cell.');
    }

    /**
     * A badge of the row of New Subtitles is a label that only reports, so it is no button or link
     * and carries nothing a click or HTMX acts on. What a person clicks there is a button.
     */
    private static function assertBadgeOnlyReports(DOMElement $badge, string $label): void
    {
        self::assertNotContains($badge->tagName, ['button', 'a'], 'A badge is a label, and an alert a person clicks is a button: ' . $label);
        foreach ($badge->attributes ?? [] as $attribute) {
            self::assertInstanceOf(DOMAttr::class, $attribute);
            $name = $attribute->name;
            self::assertDoesNotMatchRegularExpression('/^(href|onclick|data-action|data-url|data-row-action|data-step|hx-.*)$/', $name, 'A badge that only reports carries no click handler or link (' . $name . '): ' . $label);
        }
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
