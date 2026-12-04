<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Web\Templating\ViewRenderer;
use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * Every request that redraws a schedule list waits for the one before it.
 *
 * The list sends its refresh and the row actions, and `hx-sync` queues each behind the one on
 * its way, so a refresh read before a toggle never lands after the toggle's answer.
 * tests/js/settings-schedules-list-sync.test.js runs the same attributes through htmx.
 *
 * Mirrors: src/Web/Views/pages/settings/schedules.php, src/Web/Views/pages/settings/system-schedules.php,
 * src/Web/Views/partials/settings/schedules/schedule-modal.php.
 */
final class SchedulesListSyncTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function pages(): iterable
    {
        yield 'Schedules' => ['pages/settings/schedules.php'];
        yield 'System Schedules' => ['pages/settings/system-schedules.php'];
    }

    #[DataProvider('pages')]
    public function testTheListQueuesEveryRequestThatRedrawsIt(string $page): void
    {
        $xpath = $this->page($page);

        self::assertSame('this:queue all', $this->only($xpath, '//*[@id="schedules-list"]')->getAttribute('hx-sync'));
        self::assertSame(
            '#schedules-list:queue all',
            $this->only($xpath, '//button[@hx-target="#schedules-list"]')->getAttribute('hx-sync'),
            'Refresh waits in the same queue.',
        );
        self::assertSame(
            '#schedules-list:queue all',
            $this->only($xpath, '//form[@id="schedule-form"]')->getAttribute('hx-sync'),
            'A save from the dialog waits in the same queue.',
        );
    }

    public function testTheDialogOnAnotherPageQueuesNothingOnAListItHasNot(): void
    {
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/settings/schedules/schedule-modal.php', [
            'formTarget' => '#backup-schedules',
        ]);

        self::assertStringNotContainsString('hx-sync', $html);
    }

    private function page(string $view): DOMXPath
    {
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render($view, ['listHtml' => '<p>rows</p>']);
        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="utf-8"?>' . $html);

        return new DOMXPath($document);
    }

    private function only(DOMXPath $xpath, string $query): DOMElement
    {
        $found = $xpath->query($query);
        self::assertNotFalse($found);
        self::assertSame(1, $found->length, "One {$query} is drawn.");
        $element = $found->item(0);
        self::assertInstanceOf(DOMElement::class, $element);

        return $element;
    }
}
