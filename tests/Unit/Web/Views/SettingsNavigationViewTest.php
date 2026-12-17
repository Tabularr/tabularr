<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/** The settings sidebar's grouped, server-first navigation contract. */
final class SettingsNavigationViewTest extends TestCase
{
    /** @return array<string, mixed> */
    private function globals(): array
    {
        return ['developmentMode' => true];
    }

    private function render(string $activeNav): string
    {
        $projectRoot = dirname(__DIR__, 4);
        $previousDocumentRoot = $_SERVER['DOCUMENT_ROOT'] ?? null;
        $_SERVER['DOCUMENT_ROOT'] = $projectRoot . '/web';

        try {
            $renderer = new CheckedViewRenderer($projectRoot . '/src/Web/Views');
            foreach ($this->globals() as $key => $value) {
                $renderer->setGlobal($key, $value);
            }

            return $renderer->render('layout.php', [
                'activeNav' => $activeNav,
                'contentHtml' => '',
                'csrfToken' => 'test-token',
                'pageTitle' => 'Settings navigation test',
                'theme' => 'dark',
            ]);
        } finally {
            if ($previousDocumentRoot === null) {
                unset($_SERVER['DOCUMENT_ROOT']);
            } else {
                $_SERVER['DOCUMENT_ROOT'] = $previousDocumentRoot;
            }
        }
    }

    public function testEveryDestinationAppearsOnceInTheApprovedGroup(): void
    {
        $xpath = $this->xpath($this->render('general'));
        $expected = [
            'media-and-library' => ['/settings/media-table', '/settings/libraries', '/settings/scanning', '/settings/connections', '/settings/metadata', '/settings/tags', '/settings/file-naming', '/settings/trash'],
            'tasks' => ['/settings/tasks', '/settings/subtitles', '/settings/task-presets', '/settings/script-tasks', '/settings/schedules', '/settings/triggers'],
            'system' => ['/settings/general', '/settings/keyboard', '/settings/desktop', '/settings/security', '/settings/notifications', '/settings/tools', '/settings/database', '/settings/backups', '/settings/system-schedules'],
            'status' => ['/settings/status', '/settings/events', '/settings/logs', '/settings/developer'],
        ];

        // One link hangs off the nav root: Setup, first, which opens the guided setup. Every
        // settings page is inside a group but About, which is the nav's last link.
        self::assertSame(1, $this->queryCount($xpath, '//nav[contains(@class, "settings-nav")]/a'));
        self::assertSame(1, $this->queryCount($xpath, '//nav[contains(@class, "settings-nav")]/*[1][self::a][@href="/setup?from=%2Fsettings%2Fgeneral"]'));
        self::assertSame(1, $this->queryCount($xpath, '//nav[contains(@class, "settings-nav")]/*[last()]/a'));
        self::assertSame(1, $this->queryCount($xpath, '//nav[contains(@class, "settings-nav")]/*[last()]/a[@href="/settings/about"]'));
        foreach ($expected as $group => $routes) {
            foreach ($routes as $route) {
                $query = sprintf('//details[@data-settings-nav-group="%s"]//a[@href="%s"]', $group, $route);
                self::assertSame(1, $this->queryCount($xpath, $query), $route . ' must appear exactly once in ' . $group . '.');
            }
            $links = $xpath->query(sprintf('//details[@data-settings-nav-group="%s"]//a/@href', $group));
            self::assertNotFalse($links);
            self::assertSame($routes, array_map(static fn(\DOMNameSpaceNode|\DOMNode $href): string => (string) $href->nodeValue, iterator_to_array($links, false)));
        }
    }

    /** Setup opened from a settings page names that page, so Exit Setup returns to it. */
    public function testTheSetupLinkNamesThePageItIsOn(): void
    {
        foreach (['file-naming' => '/setup?from=%2Fsettings%2Ffile-naming', 'about' => '/setup?from=%2Fsettings%2Fabout'] as $page => $href) {
            $xpath = $this->xpath($this->render($page));
            self::assertSame(1, $this->queryCount($xpath, sprintf('//nav[contains(@class, "settings-nav")]/*[1][self::a][@href="%s"]', $href)), $page);
        }
    }

    public function testTheActiveGroupIsOpenOnTheServerRenderedFirstPaint(): void
    {
        $xpath = $this->xpath($this->render('file-naming'));

        self::assertSame(1, $this->queryCount($xpath, '//details[@data-settings-nav-group="media-and-library" and @open and @data-active-group]'));
        self::assertSame(1, $this->queryCount($xpath, '//details[@data-settings-nav-group="media-and-library"]//a[contains(concat(" ", @class, " "), " is-active ") and @href="/settings/file-naming"]'));
        self::assertSame(1, $this->queryCount($xpath, '//details[@data-settings-nav-group="status" and @open and @data-open-by-default]'));
        self::assertSame(1, $this->queryCount($xpath, '//details[@data-settings-nav-group="status"]//a[@href="/settings/events"]'));
    }

    /**
     * Every page the sidebar leads to, as the `activeNav` its controller renders with.
     *
     * The topbar gear used to carry its own hand-written copy of this list, and Trash.
     * the page added last. Was missing from it, so the gear went dark on the very page
     * it had navigated to. The list now has one owner in layout.php; this provider is
     * the test's independent statement of what belongs in it, and
     * {@see testTheSidebarHasNoDestinationThisTestDoesNotName} fails if the sidebar
     * grows a link that was never added here.
     *
     * @return iterable<string, array{string}>
     */
    public static function sidebarDestinations(): iterable
    {
        foreach ([
            'media-table-settings',
            'libraries',
            'scanning',
            'connections',
            'metadata',
            'title-tags',
            'task-config',
            'subtitles',
            'task-presets',
            'script-tasks',
            'file-naming',
            'schedules',
            'triggers',
            'notifications',
            'general',
            'keyboard',
            'tools',
            'database',
            'backups',
            'system-schedules',
            'security',
            'desktop',
            'about',
            'status',
            'events',
            'logs',
            'trash',
            'developer',
        ] as $activeNav) {
            yield $activeNav => [$activeNav];
        }
    }

    #[DataProvider('sidebarDestinations')]
    public function testTheTopbarGearIsLitOnEverySettingsPage(string $activeNav): void
    {
        $xpath = $this->xpath($this->render($activeNav));

        self::assertSame(
            1,
            $this->queryCount($xpath, '//a[contains(@class, "topbar-settings-btn") and contains(concat(" ", @class, " "), " is-active ")]'),
            'The topbar Settings button must be lit on ' . $activeNav . '.',
        );
        self::assertSame(
            1,
            $this->queryCount($xpath, '//nav[contains(@class, "settings-nav")]//a[contains(concat(" ", @class, " "), " is-active ")]'),
            'Exactly one sidebar link must be marked active on ' . $activeNav . '.',
        );
    }

    public function testTheTopbarGearIsDarkAwayFromSettings(): void
    {
        // The gear is a destination indicator, not decoration: on the Media Table it
        // says "you are not in Settings", which is the statement the `is-active` class makes.
        $xpath = $this->xpath($this->render('media-table'));

        self::assertSame(1, $this->queryCount($xpath, '//a[contains(@class, "topbar-settings-btn")]'));
        self::assertSame(0, $this->queryCount($xpath, '//a[contains(@class, "topbar-settings-btn") and contains(concat(" ", @class, " "), " is-active ")]'));
    }

    public function testTheSidebarHasNoDestinationThisTestDoesNotName(): void
    {
        // Counting is what makes the provider above complete rather than merely correct:
        // a new settings link with no entry there would otherwise pass every assertion by
        // never being rendered active at all.
        $xpath = $this->xpath($this->render('general'));
        $expected = iterator_count(self::sidebarDestinations());

        self::assertSame(
            $expected,
            $this->queryCount($xpath, '//nav[contains(@class, "settings-nav")]//a[starts-with(@href, "/settings/")]'),
            'A settings page was added to the sidebar without being added to sidebarDestinations().',
        );
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML($html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($document);
    }

    private function queryCount(DOMXPath $xpath, string $query): int
    {
        $nodes = $xpath->query($query);
        self::assertNotFalse($nodes);

        return $nodes->count();
    }
}
