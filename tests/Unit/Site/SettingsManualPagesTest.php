<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use PHPUnit\Framework\TestCase;
use Site\Content\AppNames;
use Tests\Support\Site\SettingsPages;
use Tests\Support\Site\WritesSiteContent;

/**
 * Holds the manual's Settings group to one page per settings page, each claiming that page's
 * help topic, and proves the check finds each fault.
 */
final class SettingsManualPagesTest extends TestCase
{
    use WritesSiteContent;

    private const string SITE = __DIR__ . '/../../../site';

    public function testEverySettingsPageHasItsPageInTheSettingsGroup(): void
    {
        $pages = new SettingsPages(self::SITE . '/content', AppNames::fromFile(self::SITE . '/' . AppNames::FILE));

        self::assertCount(27, $pages->settingsPageIds(), 'The check read too few settings pages to have read the names file.');
        self::assertSame([], $pages->check());
    }

    public function testAGroupOfOnePagePerSettingsPagePasses(): void
    {
        $root = $this->writeSite([
            'manual/settings/_group.md'  => self::group('Settings', 1),
            'manual/settings/general.md' => self::settingsPage('General', 1, 'Settings.General'),
            'manual/settings/logs.md'    => self::settingsPage('Logs', 2, 'Settings.Logs', '#log-viewer'),
            'guides/start/_group.md'     => self::group('Start', 1),
            'guides/start/table.md'      => self::page('Table', 1, '', "help: page:MediaTable\n"),
        ]);

        self::assertSame([], $this->check($root));
    }

    public function testASettingsPageWithNoPageFails(): void
    {
        $root = $this->writeSite([
            'manual/settings/_group.md'  => self::group('Settings', 1),
            'manual/settings/general.md' => self::settingsPage('General', 1, 'Settings.General'),
        ]);

        self::assertSame(['page:Settings.Logs has no page in manual/settings that claims it'], $this->check($root));
    }

    public function testAClaimOutsideTheGroupAndAGroupPageWithoutOneFail(): void
    {
        $root = $this->writeSite([
            'manual/settings/_group.md'  => self::group('Settings', 1),
            'manual/settings/general.md' => self::settingsPage('General', 1, 'Settings.General'),
            'manual/settings/bundle.md'  => self::page('Bundle', 2, '', "help: dialog:bundle-export\n"),
            'guides/start/_group.md'     => self::group('Start', 1),
            'guides/start/logs.md'       => self::page('Logs', 1, '', "help: page:Settings.Logs\n"),
        ]);

        self::assertSame([
            'guides/start/logs.md claims the help topic page:Settings.Logs, and a settings page opens its page in manual/settings',
            'manual/settings/bundle.md claims no settings page, and each page of manual/settings is the help of one',
            'page:Settings.Logs has no page in manual/settings that claims it',
        ], $this->check($root));
    }

    public function testTwoClaimsAnUnknownPageADuplicateAndAMissingCoverFail(): void
    {
        $root = $this->writeSite([
            'manual/settings/_group.md' => self::group('Settings', 1),
            'manual/settings/a.md'      => self::page('A', 1, '', "covers: [page:Settings.General, page:Settings.Logs]\nhelp: [page:Settings.General, page:Settings.Logs]\n"),
            'manual/settings/b.md'      => self::settingsPage('B', 2, 'Settings.Nowhere'),
            'manual/settings/c.md'      => self::settingsPage('C', 3, 'Settings.General'),
            'manual/settings/d.md'      => self::settingsPage('D', 4, 'Settings.General'),
            'manual/settings/e.md'      => self::page('E', 5, '', "covers: content\nhelp: page:Settings.Logs\n"),
        ]);

        self::assertSame([
            'manual/settings/a.md claims 2 settings pages, and a page of manual/settings claims one',
            'manual/settings/b.md claims page:Settings.Nowhere, which no settings page has',
            'manual/settings/d.md claims page:Settings.General, which manual/settings/c.md already claims',
            'manual/settings/e.md does not cover page:Settings.Logs, the settings page it claims',
        ], $this->check($root));
    }

    /** @return list<string> */
    private function check(string $root): array
    {
        $names = new AppNames([AppNames::HELP_PAGES => [
            'MediaTable'       => ['label' => 'Media Table'],
            'Settings.General' => ['label' => 'Settings → General'],
            'Settings.Logs'    => ['label' => 'Settings → Logs'],
        ]]);

        return (new SettingsPages($root . '/content', $names))->check();
    }

    private static function settingsPage(string $title, int $order, string $id, string $anchor = ''): string
    {
        return self::page($title, $order, "## Log viewer\n", "covers: [page:{$id}]\nhelp: page:{$id}{$anchor}\n");
    }
}
