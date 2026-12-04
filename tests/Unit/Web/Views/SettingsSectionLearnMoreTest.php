<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Web\Help\HelpSubject;
use App\Web\Help\HelpTopics;
use PHPUnit\Framework\TestCase;

/**
 * A Settings section whose help page answers what the section asks of a person ends its
 * description in a Learn More link to that part of the page.
 *
 * A section names its topic as `'help'` in `$shellSections`, and `_shell.php` draws the link
 * after the description, only while a page claims the topic. Each topic a section names is
 * claimed in the `help` header of a page whose `covers` names that section's view, so the link
 * opens the page that explains the section and not another one.
 */
final class SettingsSectionLearnMoreTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../../..';

    /** The sections that carry a link, as view, section id, and subject. */
    private const array LINKED = [
        ['src/Web/Views/pages/settings/security.php', 'authentication', HelpSubject::SignInMethods],
        ['src/Web/Views/pages/settings/security.php', 'network', HelpSubject::NetworkAndCertificates],
        ['src/Web/Views/pages/settings/media-table.php', 'path-translation', HelpSubject::ClientPathTranslation],
        ['src/Web/Views/pages/settings/tasks.php', 'file-use-checks', HelpSubject::FileUseChecks],
        ['src/Web/Views/pages/settings/scanning.php', 'safety', HelpSubject::ScanSafety],
        ['src/Web/Views/partials/settings/triggers/_sections.php', 'triggers', HelpSubject::TriggersFromOtherApps],
        ['src/Web/Views/partials/settings/script-tasks/off.php', 'turn-on', HelpSubject::ScriptTasksOff],
        ['src/Web/Views/partials/settings/script-tasks/_sections.php', 'script-tasks', HelpSubject::ScriptTaskStates],
        ['src/Web/Views/pages/settings/general.php', 'date-time', HelpSubject::DateAndTime],
        ['src/Web/Views/pages/settings/scanning.php', 'extension-groups', HelpSubject::ExtensionGroups],
    ];

    public function testASectionWithAHelpTopicEndsItsDescriptionInLearnMore(): void
    {
        $html = $this->head(['title' => 'Authentication', 'icon' => 'fa-lock', 'description' => 'Whether reaching Tabularr takes a sign-in.', 'help' => HelpSubject::SignInMethods->topic()], new HelpTopics([HelpSubject::SignInMethods->topic()]));

        self::assertStringContainsString('<p>Whether reaching Tabularr takes a sign-in. <button type="button" class="btn btn--link" data-action="help.open" data-help-topic="subject:sign-in-methods">Learn More</button></p>', $html);
    }

    public function testNoLinkDrawsWhileNoPageClaimsTheTopic(): void
    {
        $html = $this->head(['title' => 'Authentication', 'icon' => 'fa-lock', 'description' => 'Whether reaching Tabularr takes a sign-in.', 'help' => HelpSubject::SignInMethods->topic()], HelpTopics::none());

        self::assertStringContainsString('<p>Whether reaching Tabularr takes a sign-in.</p>', $html);
    }

    public function testEachLinkedSectionNamesItsTopic(): void
    {
        $named = [];
        foreach (glob(self::ROOT . '/src/Web/Views/{pages,partials}/settings/{,*/}*.php', GLOB_BRACE) ?: [] as $file) {
            $source = (string) file_get_contents($file);
            if (preg_match_all("/'([a-z0-9-]+)'\\s*=>\\s*\\[[^\\[\\]]*?'help' => HelpSubject::(\\w+)->topic\\(\\)/s", $source, $matches, PREG_SET_ORDER) > 0) {
                foreach ($matches as $match) {
                    $named[] = [substr((string) realpath($file), strlen((string) realpath(self::ROOT)) + 1), $match[1], $match[2]];
                }
            }
            if (str_contains($source, "'help' => HelpSubject::") && !str_contains($source, 'use App\Web\Help\HelpSubject;')) {
                self::fail($file . ' names a help subject without importing it.');
            }
        }
        $named = array_map(static fn(array $row): array => [str_replace('\\', '/', $row[0]), $row[1], $row[2]], $named);
        $expected = array_map(static fn(array $row): array => [$row[0], $row[1], $row[2]->name], self::LINKED);
        sort($named);
        sort($expected);

        self::assertSame($expected, $named);
    }

    public function testEachTopicIsClaimedByAPageThatCoversItsSection(): void
    {
        foreach (self::LINKED as [$view, $section, $subject]) {
            $claimers = [];
            foreach ($this->pages() as $page => [$covers, $help, $headings]) {
                foreach ($help as $topic) {
                    if (preg_replace('/#.*$/', '', $topic) === $subject->topic()) {
                        $claimers[] = $page;
                        self::assertTrue($this->covered($view, $covers), $page . ' claims ' . $subject->topic() . ' but does not cover ' . $view);
                        $anchor = str_contains($topic, '#') ? substr($topic, (int) strpos($topic, '#') + 1) : '';
                        self::assertNotSame('', $anchor, $page . ' claims ' . $subject->topic() . ' without the heading the link opens at.');
                        self::assertContains($anchor, $headings, $page . ' claims ' . $topic . ', and the page has no heading #' . $anchor . ', so the link would open at the top of the page.');
                    }
                }
            }
            self::assertCount(1, $claimers, $subject->topic() . ' for the section ' . $section . ' is claimed by one page.');
        }
    }

    /** @param array<string, mixed> $section */
    private function head(array $section, HelpTopics $topics): string
    {
        $shellSections = ['authentication' => $section];
        $helpTopics = $topics;
        require self::ROOT . '/src/Web/Views/partials/settings/_shell.php';
        /** @var callable(string, string=): string $sectionHead */

        return $sectionHead('authentication');
    }

    /** @param list<string> $covers */
    private function covered(string $view, array $covers): bool
    {
        foreach ($covers as $cover) {
            $folder = self::settingsFolder($cover);
            if ($view === $cover || str_starts_with($view, rtrim($cover, '/') . '/')
                || ($folder !== '' && (str_contains($view, '/settings/' . $folder . '/') || str_ends_with($view, '/settings/' . $folder . '.php')))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The folder and file name of the settings page that a cover such as `page:Settings.ScriptTasks`
     * names, `script-tasks`, or nothing for any other cover.
     */
    private static function settingsFolder(string $cover): string
    {
        if (!str_starts_with($cover, 'page:Settings.')) {
            return '';
        }

        return strtolower((string) preg_replace('/(?<!^)[A-Z]/', '-$0', substr($cover, strlen('page:Settings.'))));
    }

    /**
     * Each page's `covers` and `help` lists, and the anchor of each of its headings, which the
     * site and the help build make from the heading's words, lowercased, with every run of other
     * characters a dash.
     *
     * @return array<string, array{list<string>, list<string>, list<string>}>
     */
    private function pages(): array
    {
        $pages = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT . '/site/content', \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'md') {
                continue;
            }
            $text = (string) file_get_contents($file->getPathname());
            if (preg_match('/^---\n(.*?)\n---\n/s', $text, $front) !== 1) {
                continue;
            }
            $lists = ['covers' => [], 'help' => []];
            $current = null;
            foreach (explode("\n", $front[1]) as $line) {
                if (preg_match('/^(\w+):\s*$/', $line, $key) === 1) {
                    $current = $key[1];
                } elseif ($current !== null && isset($lists[$current]) && preg_match('/^\s+- (\S+)/', $line, $item) === 1) {
                    $lists[$current][] = $item[1];
                } elseif (!str_starts_with($line, ' ')) {
                    $current = null;
                }
            }
            preg_match_all('/^#{2,4} (.+)$/m', $text, $titles);
            $headings = array_map(static fn(string $title): string => trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($title)), '-'), $titles[1]);
            $pages[$file->getPathname()] = [$lists['covers'], $lists['help'], $headings];
        }

        return $pages;
    }
}
