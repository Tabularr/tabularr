<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The dialogs that take a date or a time draw Tabularr's own date field, a text box in the
 * combobox's frame whose button opens Tabularr's calendar or list of times, and never an `<input>`
 * whose picker the browser or the operating system draws. Each field posts the same name and the
 * same value format the native field posted, and keeps its limits.
 */
final class DateFieldsAreTabularrsOwnTest extends TestCase
{
    public function testExportLibraryListTakesItsDateInTabularrsOwnField(): void
    {
        $xpath = $this->render('partials/settings/backups/library-list-export-modal.php', [
            'csrfToken'           => 't',
            'libraryListDir'      => '/data/exports',
            'libraryListToday'    => '2026-12-03',
            'libraryListEarliest' => '2026-01-01',
        ]);

        $input = $this->field($xpath, 'library-list-export-date', 'date');
        self::assertSame('date', $input->getAttribute('name'));
        self::assertSame('2026-12-03', $input->getAttribute('value'));
        self::assertTrue($input->hasAttribute('required'));
        $frame = $this->frame($input);
        self::assertSame('2026-01-01', $frame->getAttribute('data-min'), 'The field takes no date before the first export.');
        self::assertSame('2026-12-03', $frame->getAttribute('data-max'), 'The field takes no date after today.');
    }

    public function testAddScheduleTakesItsStartDateAndItsTimeInTabularrsOwnFields(): void
    {
        $xpath = $this->render('partials/settings/schedules/schedule-modal.php', ['formTarget' => '#schedules-list']);

        self::assertSame('start_date', $this->field($xpath, 'schedule-start-date', 'date')->getAttribute('name'));
        $time = $this->field($xpath, 'schedule-anchor-time', 'time');
        self::assertSame('anchor_time', $time->getAttribute('name'));
        self::assertSame('03:00', $time->getAttribute('value'));
    }

    /**
     * @param array<string, mixed> $data
     */
    private function render(string $view, array $data): DOMXPath
    {
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render($view, $data);
        self::assertDoesNotMatchRegularExpression('/<input[^>]*type="(?:date|time|datetime-local|month|week|color)"/', $html, 'No field opens a picker the browser draws.');
        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="utf-8"?>' . $html);

        return new DOMXPath($document);
    }

    private function field(DOMXPath $xpath, string $id, string $kind): DOMElement
    {
        $found = $xpath->query(sprintf('//input[@id="%s"]', $id));
        self::assertNotFalse($found);
        self::assertSame(1, $found->length, "One field $id is drawn.");
        $input = $found->item(0);
        self::assertInstanceOf(DOMElement::class, $input);
        self::assertSame('text', $input->getAttribute('type'));
        self::assertSame($kind, $this->frame($input)->getAttribute('data-date-field'));

        return $input;
    }

    private function frame(DOMElement $input): DOMElement
    {
        $frame = $input->parentNode;
        self::assertInstanceOf(DOMElement::class, $frame);
        self::assertTrue($frame->hasAttribute('data-date-field'), 'The text box stands in the date field frame.');

        return $frame;
    }
}
