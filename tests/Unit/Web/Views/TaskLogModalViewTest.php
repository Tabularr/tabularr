<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Web\Templating\ViewRenderer;
use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/** The task log modal: the saved log it hands `app/task-log`, the pane and the live toolbar. */
final class TaskLogModalViewTest extends TestCase
{
    public function testTheSavedLogRidesInAHiddenSourceBesideAnEmptyPane(): void
    {
        $xpath = $this->xpath(false, '[INFO] 2026-10-08 16:19:36.812 -07:00: <b>Removed</b>');

        self::assertStringContainsString('<b>Removed</b>', $this->element($xpath, '//textarea[@id="task-log-saved"][@hidden]')->textContent);
        self::assertSame(1, $this->countNodes($xpath, '//div[@id="task-log-modal-body"][contains(@class, "log-pane")][@role="log"][not(node())]'));
    }

    /** Copy reads what the pane shows, so it goes through the task log's action. */
    public function testCopyReadsThePane(): void
    {
        self::assertSame(1, $this->countNodes($this->xpath(false), '//button[@id="task-log-copy-btn"][@data-action="task-log.copy"]'));
    }

    /** The Timestamps switch belongs to the live toolbar and starts on. */
    public function testOnlyTheLiveLogOffersTheTimestampsSwitch(): void
    {
        self::assertSame(1, $this->countNodes($this->xpath(true), '//div[contains(@class, "list-toolbar")]//input[@id="task-log-times"][@role="switch"][@checked]'));
        self::assertSame(0, $this->countNodes($this->xpath(false), '//*[@id="task-log-times"]'));
    }

    /** Debug lines starts off, and a finished log has nothing to ask for. */
    public function testOnlyTheLiveLogOffersDebugLinesAndItStartsOff(): void
    {
        self::assertSame(1, $this->countNodes($this->xpath(true), '//div[contains(@class, "list-toolbar")]//input[@id="task-log-detail"][@role="switch"][not(@checked)]'));
        self::assertSame(1, $this->countNodes($this->xpath(true), '//*[@id="task-log-progress"]'));
        self::assertSame(0, $this->countNodes($this->xpath(false), '//*[@id="task-log-detail"]'));
    }

    private function xpath(bool $live, string $output = 'output'): DOMXPath
    {
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/task-log-modal.php', [
            'jobId' => 42,
            'job' => [],
            'liveLog' => $live,
            'jobRawOutput' => $output,
        ]);
        $doc = new DOMDocument();
        $doc->loadHTML('<!DOCTYPE html><html lang="en"><body>' . $html . '</body></html>', LIBXML_NOERROR);

        return new DOMXPath($doc);
    }

    private function countNodes(DOMXPath $xpath, string $expression): int
    {
        $nodes = $xpath->query($expression);
        self::assertNotFalse($nodes);

        return $nodes->count();
    }

    private function element(DOMXPath $xpath, string $expression): DOMElement
    {
        $nodes = $xpath->query($expression);
        self::assertNotFalse($nodes);
        $node = $nodes->item(0);
        self::assertInstanceOf(DOMElement::class, $node);

        return $node;
    }
}
