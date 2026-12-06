<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Core\Events\EventEntry;
use App\Core\Events\EventType;
use App\Core\Utils\DateFormatter;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * Pins the Events page markup: the named-container hx-include (never a bare input
 * selector), the HTMX refresh trigger the live module fires (not `load`, because the
 * table is already server-rendered), the filters that reload the table on change, and
 * every `events-*` class actually defined in settings-events.css.
 */
final class SettingsEventsViewTest extends TestCase
{
    private ViewRenderer $renderer;

    protected function setUp(): void
    {
        $this->renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $this->renderer->setGlobal('dateFormatter', new DateFormatter(DateFormatter::FORMAT_ISO, 'UTC'));
    }

    public function testFiltersCardIsTheNamedHxIncludeTarget(): void
    {
        $html = $this->renderPage();

        self::assertStringContainsString('id="events-filters"', $html);
        self::assertStringContainsString('hx-include="#events-filters"', $html);
        self::assertDoesNotMatchRegularExpression('/hx-include="[^#]/', $html);
        self::assertStringContainsString('id="events-table"', $html);
        self::assertStringContainsString('id="events-refresh"', $html);
        self::assertStringContainsString('hx-trigger="refresh"', $html);
        self::assertStringNotContainsString('hx-trigger="load, refresh"', $html);
        self::assertStringContainsString('data-combo=', $html);
        self::assertStringContainsString('class="settings-page settings-page--wide"', $html);
        self::assertStringNotContainsString('data-settings-rail', $html);
    }

    /**
     * The card sits inside the page form, so it is not a form of its own and it stays out
     * of the save baseline. Each filter reloads the table itself, so there is no Apply.
     */
    public function testTheFiltersReloadTheTableOnChangeFromInsideThePageForm(): void
    {
        $html = $this->renderPage();

        self::assertMatchesRegularExpression(
            '/<div id="events-filters" class="card card--flush card--clip" data-settings-form-exclude>/',
            $html,
        );
        self::assertStringNotContainsString('<form id="events-filters"', $html);
        self::assertStringNotContainsString('>Apply<', $html);
        self::assertSame(2, substr_count($html, 'hx-trigger="change"'), 'both comboboxes reload the table on change');
        self::assertStringContainsString('hx-trigger="input changed delay:400ms, search"', $html);
        self::assertStringContainsString('class="list-toolbar list-toolbar--inset list-toolbar--pinned"', $html);
    }

    /**
     * The domain filter posts `domain`, and its options come from the enum. Never a
     * DISTINCT over the table. Kills: a filter the page cannot offer until a row of
     * that kind exists.
     */
    public function testTheAreaFilterOffersEveryDomainWithoutADatabaseRead(): void
    {
        $html = $this->renderPage();

        self::assertStringContainsString('&quot;name&quot;:&quot;domain&quot;', $html);
        foreach (['Tasks', 'Triggers', 'Connections', 'Tabularr', 'Configuration', 'Security', 'Health'] as $label) {
            self::assertStringContainsString('&quot;label&quot;:&quot;' . $label . '&quot;', $html);
        }
    }

    /**
     * Each column keeps its width on every page, because the head of every column but the
     * message reserves the widest thing that column can show: the longest time the format
     * writes, both level badges, every area badge, and a large repeat count. A page of short
     * info rows and a page of long errors then draw the same head, and the width no longer
     * follows what the rows of one page happen to hold.
     */
    public function testTheHeadReservesTheWidestValueOfEachColumnOnEveryPage(): void
    {
        $short = $this->renderTable([$this->entry(EventType::TaskFinished, 'Done.')]);
        $long = $this->renderTable([
            $this->entry(EventType::Error, str_repeat('A very long message that runs past the end of the row. ', 20), ['id' => 2, 'repeatCount' => 412]),
            $this->entry(EventType::Warning, 'A warning.', ['id' => 3]),
        ]);

        $head = $this->headOf($short);
        self::assertSame($head, $this->headOf($long), 'Every page draws the same head.');
        self::assertSame(4, substr_count($head, '<span class="data-table__reserve" aria-hidden="true">'), 'Time, Level, Area and the count reserve their width, and the message takes the rest.');
        self::assertMatchesRegularExpression('~<th class="data-table__fit">Time<span class="data-table__reserve" aria-hidden="true">(<span>\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}</span>){12}</span></th>~', $head);
        self::assertStringContainsString('>Warning</span>', $head);
        self::assertStringContainsString('>Error</span>', $head);
        foreach (['Tasks', 'Triggers', 'Connections', 'Tabularr', 'Configuration', 'Security', 'Health'] as $area) {
            self::assertStringContainsString('>' . $area . '</span>', $head);
        }
        self::assertStringContainsString('>×99,999</span>', $head);
    }

    public function testTableRendersARowAndExpandableDetail(): void
    {
        $html = $this->renderTable([
            $this->entry(EventType::Warning, 'Failed to load config document.', [
                'origin' => 'App\\Config\\ConnectionRegistry::load',
                'jobId' => 7,
                'id' => 3,
            ]),
        ]);

        self::assertStringContainsString('Failed to load config document.', $html);
        self::assertStringContainsString('<span class="badge badge--warning">Warning</span>', $html);
        self::assertStringContainsString('<span class="badge">Health</span>', $html);
        self::assertStringContainsString('<table class="data-table data-table--share data-table--log data-table--inset data-table--sticky">', $html);
        self::assertStringContainsString('event-detail-3', $html);
        self::assertStringContainsString('href="/tasks?job=7"', $html);
        self::assertStringContainsString('Task #7', $html);
        self::assertStringContainsString('web:12', $html);
        self::assertStringContainsString('id="events-pagination"', $html);
        self::assertStringContainsString('class="app-pagination"', $html);
        self::assertStringContainsString('1–1 of 1 event', $html);
        self::assertStringContainsString('Events Per Page', $html);
        self::assertStringContainsString('&quot;value&quot;:&quot;10&quot;', $html);
        self::assertStringContainsString('aria-label="Page 1 of 1"', $html);
        self::assertSame(3, substr_count($html, ' disabled'));
    }

    public function testPagerOffersNumberedNavigation(): void
    {
        $html = $this->renderer->render('partials/events-table.php', [
            'total' => 21,
            'totalPages' => 2,
        ] + $this->state([$this->entry(EventType::Warning, 'A warning.')]));

        self::assertStringContainsString('aria-label="Page 2"', $html);
        self::assertStringContainsString('hx-get="/settings/events/table?page=2"', $html);
    }

    /**
     * Color belongs to the level, so an area is always the plain pill. Kills: a Security row
     * that reads as an error when it records a sign-in.
     */
    public function testTheAreaBadgeIsPlainForEveryArea(): void
    {
        $html = $this->renderTable([
            $this->entry(EventType::LoginSucceeded, 'Signed in from 192.168.1.9.', ['id' => 5]),
            $this->entry(EventType::TaskFinished, 'Fix Subtitles finished.', ['id' => 6]),
            $this->entry(EventType::Error, 'Database is locked.', ['id' => 7]),
        ]);
        $html = $this->bodyOf($html);

        self::assertStringContainsString('<span class="badge">Security</span>', $html);
        self::assertStringContainsString('<span class="badge">Tasks</span>', $html);
        self::assertStringContainsString('<span class="badge">Health</span>', $html);
        self::assertSame(1, substr_count($html, 'badge--danger'), 'only the error row is red');
        self::assertStringNotContainsString('badge--warning', $html);
        self::assertStringNotContainsString('badge--accent', $html);
        self::assertStringNotContainsString('badge--info', $html);
    }

    /**
     * The Level cell reads the stored level, so a warning outside Health, such as a failed
     * task, wears the warning badge and an info row leaves the cell empty.
     */
    public function testTheLevelColumnMarksWarningsAndErrorsAndLeavesInfoEmpty(): void
    {
        $html = $this->renderTable([
            $this->entry(EventType::TaskFailed, 'Fix Subtitles failed.', ['id' => 8]),
            $this->entry(EventType::Error, 'Database is locked.', ['id' => 9]),
            $this->entry(EventType::TaskFinished, 'Fix Subtitles finished.', ['id' => 10]),
        ]);

        self::assertStringContainsString('<th class="data-table__fit">Level<span class="data-table__reserve"', $html);
        $html = $this->bodyOf($html);
        self::assertSame(1, substr_count($html, '<span class="badge badge--warning">Warning</span>'));
        self::assertSame(1, substr_count($html, '<span class="badge badge--danger">Error</span>'));
        self::assertStringNotContainsString('>Info<', $html);
        self::assertMatchesRegularExpression('/<td class="data-table__fit">\s*<\/td>/', $html, 'the info row has an empty Level cell');
        self::assertSame(3, substr_count($html, '<td colspan="6">'), 'each detail row spans all six columns');
    }

    /** A coalesced row wears its count and shows both ends of the window. */
    public function testACoalescedRowShowsItsRepeatCountAndBothTimes(): void
    {
        $html = $this->renderTable([
            $this->entry(EventType::Warning, 'Hub refused the publish.', [
                'lastAt' => '2026-08-26 12:40:00.000',
                'repeatCount' => 14,
                'id' => 4,
            ]),
        ]);

        self::assertStringContainsString('×14', $html);
        self::assertStringContainsString('<dt>First seen</dt>', $html);
        self::assertStringContainsString('<dt>Last seen</dt>', $html);
    }

    /** An unfiltered empty page says there is nothing yet, not that nothing matched. */
    public function testTheEmptyStateDistinguishesNoEventsFromNoMatches(): void
    {
        self::assertStringContainsString('No events yet.', $this->renderTable([]));
        self::assertStringContainsString(
            'No events match these filters.',
            $this->renderer->render('partials/events-table.php', ['filtered' => true] + $this->state([])),
        );
    }

    public function testEveryPageOwnedClassIsDefinedInSettingsEventsCss(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/css/app/settings-events.css');
        preg_match_all('/\.(events-[a-z0-9-]+)/', $css, $cssMatches);
        $defined = array_unique($cssMatches[1]);

        $rendered = $this->collectEventsClasses($this->renderPage([
            $this->entry(EventType::Warning, 'Failed to load config document.', ['repeatCount' => 3, 'id' => 1]),
        ]));
        self::assertNotSame([], $rendered, 'the scan found no events-* classes — it would pass vacuously');
        self::assertNotSame([], array_intersect($rendered, $defined), 'the stylesheet scan found no selectors');

        $undefined = array_values(array_diff($rendered, $defined));
        sort($undefined);
        self::assertSame(
            [],
            $undefined,
            "These classes are rendered by the Events page but defined in no selector in "
            . "settings-events.css, so they style nothing:\n  " . implode("\n  ", $undefined),
        );
    }

    /** @param array{origin?: string, jobId?: int, id?: int, lastAt?: string, repeatCount?: int} $overrides */
    private function entry(EventType $type, string $message, array $overrides = []): EventEntry
    {
        return new EventEntry(
            createdAt: '2026-08-26 12:00:00.000',
            lastAt: $overrides['lastAt'] ?? '2026-08-26 12:00:00.000',
            level: $type->level()->value,
            type: $type->value,
            message: $message,
            origin: $overrides['origin'] ?? null,
            sourceTag: 'web',
            pid: 12,
            jobId: $overrides['jobId'] ?? null,
            repeatCount: $overrides['repeatCount'] ?? 1,
            id: $overrides['id'] ?? 1,
        );
    }

    /** @param list<EventEntry> $rows */
    private function renderPage(array $rows = []): string
    {
        return $this->renderer->render('pages/settings/events.php', $this->state($rows));
    }

    /** The rows of a rendered table, without the head, whose reserved widths hold a badge of every kind. */
    private function bodyOf(string $html): string
    {
        self::assertSame(1, preg_match('~<tbody>.*</tbody>~s', $html, $body));

        return $body[0] ?? '';
    }

    /** The head of a rendered table, with the widths its columns reserve. */
    private function headOf(string $html): string
    {
        self::assertSame(1, preg_match('~<thead>.*</thead>~s', $html, $head));

        return $head[0] ?? '';
    }

    /** @param list<EventEntry> $rows */
    private function renderTable(array $rows): string
    {
        return $this->renderer->render('partials/events-table.php', $this->state($rows));
    }

    /**
     * @param list<EventEntry> $rows
     * @return array<string, mixed>
     */
    private function state(array $rows): array
    {
        return [
            'rows' => $rows,
            'total' => count($rows),
            'page' => 1,
            'perPage' => \App\Config\SettingsRegistry::EVENTS_DEFAULT_PER_PAGE,
            'totalPages' => 1,
            'minLevel' => 'info',
            'domain' => '',
            'search' => '',
            'filtered' => false,
            'values' => [],
            'defaults' => \App\Config\SettingsRegistry::SETTING_DEFAULTS,
        ];
    }

    /** @return list<string> */
    private function collectEventsClasses(string $html): array
    {
        preg_match_all('/class="([^"]*)"/', $html, $matches);

        $classes = [];
        foreach ($matches[1] as $attr) {
            foreach (preg_split('/\s+/', trim($attr)) ?: [] as $class) {
                if (str_starts_with($class, 'events-')) {
                    $classes[$class] = true;
                }
            }
        }

        return array_keys($classes);
    }
}
