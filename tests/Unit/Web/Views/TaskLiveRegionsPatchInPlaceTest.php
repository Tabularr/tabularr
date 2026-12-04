<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Scheduling\Models\Schedule;
use App\Web\Templating\ViewRenderer;
use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The regions a task's events refresh carry `data-live-morph`, so `app/live-morph` patches them
 * in place and a refresh redraws only what changed.
 *
 * Mirrors: src/Web/Views/layout.php, src/Web/Views/partials/sidebar-scan-activity.php,
 * src/Web/Views/pages/settings/schedules.php, src/Web/Views/pages/settings/system-schedules.php,
 * src/Web/Views/partials/settings/schedules/schedule-list.php.
 */
final class TaskLiveRegionsPatchInPlaceTest extends TestCase
{
    private const string ATTRIBUTE = 'data-live-morph';

    public function testTheSchedulesListIsPatchedInPlace(): void
    {
        $region = $this->region($this->render('pages/settings/schedules.php', ['listHtml' => '<p>rows</p>']), 'schedules-list');

        self::assertTrue($region->hasAttribute(self::ATTRIBUTE));
    }

    public function testTheSystemSchedulesListIsPatchedInPlace(): void
    {
        $region = $this->region($this->render('pages/settings/system-schedules.php', ['listHtml' => '<p>rows</p>']), 'schedules-list');

        self::assertTrue($region->hasAttribute(self::ATTRIBUTE));
    }

    /** The slot the layout draws and the card its refresh answers with both opt in, so the second refresh is patched too. */
    public function testTheSidebarTaskActivityIsPatchedInPlace(): void
    {
        $slot = $this->region($this->renderLayout(), 'sidebar-scan-activity');
        $card = $this->region($this->render('partials/sidebar-scan-activity.php', ['cards' => [[
            'id' => 7, 'title' => 'Library Scan', 'scope' => 'user', 'status' => 'running', 'percent' => 40,
            'lines' => [['label' => 'Log', 'value' => 'Reading MediaInfo 10 of 30 files']],
        ]]]), 'sidebar-scan-activity');
        $hidden = $this->region($this->render('partials/sidebar-scan-activity.php', ['cards' => []]), 'sidebar-scan-activity');

        self::assertTrue($slot->hasAttribute(self::ATTRIBUTE));
        self::assertTrue($card->hasAttribute(self::ATTRIBUTE));
        self::assertTrue($hidden->hasAttribute(self::ATTRIBUTE));
    }

    /** A job's start and end refresh the task count, and a page's count refreshes the alerts, which each answer with themselves. */
    public function testTheTopbarCountsArePatchedInPlace(): void
    {
        $layout = $this->renderLayout();

        self::assertTrue($this->region($layout, 'topbar-task-count')->hasAttribute(self::ATTRIBUTE));
        self::assertTrue($this->region($layout, 'topbar-alerts')->hasAttribute(self::ATTRIBUTE));
        self::assertTrue($this->region($this->render('partials/topbar-task-count.php', ['activeTaskCount' => 2]), 'topbar-task-count')->hasAttribute(self::ATTRIBUTE));
        self::assertTrue($this->region($this->render('partials/topbar-alerts.php', ['alertCounts' => ['review-matches' => 3]]), 'topbar-alerts')->hasAttribute(self::ATTRIBUTE));
    }

    /** A job's start and end refresh Active Now and the history on the Tasks page. */
    public function testTheTasksRegionsArePatchedInPlace(): void
    {
        $html = $this->render('partials/task-dashboard-content.php', []);

        self::assertTrue($this->region($html, 'td-active-results')->hasAttribute(self::ATTRIBUTE));
        self::assertTrue($this->region($html, 'td-history-results')->hasAttribute(self::ATTRIBUTE));
    }

    /**
     * A patch pairs elements by id, else by position. A sidebar card carries its job's id, so
     * when an earlier job ends the next job's card keeps its own node and its bar does not
     * slide from the ended job's percent to its own.
     */
    public function testEachSidebarCardIsPairedByItsJob(): void
    {
        $card = static fn(int $id): array => ['id' => $id, 'title' => 'Library Scan', 'scope' => 'user', 'status' => 'running', 'percent' => 40, 'lines' => []];
        $html = $this->render('partials/sidebar-scan-activity.php', ['cards' => [$card(7), $card(12)]]);

        self::assertSame(['sidebar-task-7', 'sidebar-task-12'], $this->ids($html, 'sidebar-task'));
    }

    /** A schedule row carries its schedule's id, so a row deleted above it leaves its node, hover, and open menu where they are. */
    public function testEachScheduleRowIsPairedByItsSchedule(): void
    {
        $html = $this->render('partials/settings/schedules/schedule-list.php', ['schedules' => [$this->schedule(3, 'Nightly scan'), $this->schedule(9, 'Weekly cleanup')], 'lease' => null]);

        self::assertSame(['sched-row-3', 'sched-row-9'], $this->ids($html, 'sched-row'));
    }

    /**
     * A row's kebab keeps its built inside while its own attributes are unchanged, so the name
     * the menu is labeled with is one of them, and a renamed schedule's kebab is built again.
     */
    public function testEachScheduleKebabCarriesTheNameItIsLabeledWith(): void
    {
        $html = $this->render('partials/settings/schedules/schedule-list.php', ['schedules' => [$this->schedule(3, 'Nightly <scan>'), $this->schedule(9, '')], 'lease' => null]);
        $labels = [];
        foreach ((new DOMXPath($this->document($html)))->query('//*[@data-sched-combo]') ?: [] as $kebab) {
            self::assertInstanceOf(DOMElement::class, $kebab);
            $config = json_decode($kebab->getAttribute('data-sched-combo'), true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($config);
            $labels[] = $config['ariaLabel'] ?? null;
        }

        self::assertSame(['Actions for Nightly <scan>', 'Actions'], $labels);
    }

    private function schedule(int $id, string $name): Schedule
    {
        $result = Schedule::fromRow(['id' => $id, 'kind' => 'user', 'schedule_name' => $name, 'task_key' => 'bb3ab062', 'interval_value' => 1, 'interval_unit' => 'days', 'enabled' => 1, 'next_due_at' => '2099-01-01 03:00:00']);
        self::assertTrue($result->isSuccess());

        return $result->getValue();
    }

    /** @return list<string> the ids of the elements carrying `$class`, in order */
    private function ids(string $html, string $class): array
    {
        $ids = [];
        foreach ((new DOMXPath($this->document($html)))->query('//*[contains(concat(" ", normalize-space(@class), " "), " ' . $class . ' ")]') ?: [] as $element) {
            self::assertInstanceOf(DOMElement::class, $element);
            $ids[] = $element->getAttribute('id');
        }

        return $ids;
    }

    private function document(string $html): DOMDocument
    {
        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="utf-8"?>' . $html);

        return $document;
    }

    private function region(string $html, string $id): DOMElement
    {
        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="utf-8"?>' . $html);
        $found = (new DOMXPath($document))->query('//*[@id="' . $id . '"]');
        self::assertNotFalse($found);
        self::assertSame(1, $found->length, "One #{$id} is drawn.");
        $element = $found->item(0);
        self::assertInstanceOf(DOMElement::class, $element);

        return $element;
    }

    /** @param array<string, mixed> $variables */
    private function render(string $view, array $variables): string
    {
        return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render($view, $variables);
    }

    private function renderLayout(): string
    {
        $projectRoot = dirname(__DIR__, 4);
        $previousDocumentRoot = $_SERVER['DOCUMENT_ROOT'] ?? null;
        $_SERVER['DOCUMENT_ROOT'] = $projectRoot . '/web';

        try {
            return $this->render('layout.php', [
                'activeNav'   => 'general',
                'contentHtml' => '',
                'csrfToken'   => 'test-token',
                'pageTitle'   => 'Live region test',
                'theme'       => 'dark',
            ]);
        } finally {
            if ($previousDocumentRoot === null) {
                unset($_SERVER['DOCUMENT_ROOT']);
            } else {
                $_SERVER['DOCUMENT_ROOT'] = $previousDocumentRoot;
            }
        }
    }
}
