<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Help;

use App\Web\Config\Icon;
use PHPUnit\Framework\TestCase;
use Site\Content\ContentScanner;
use Site\Menu\Menu;

/**
 * Holds every `_group.md` of the site's content to a line and an icon the app can draw.
 *
 * The Help page shows each group with its icon and its line. The site's header check reads
 * only the icon's shape, because the site knows nothing of the app, so this test is where a
 * misspelled icon fails, rather than as `Icon::Help` drawn in its place.
 */
final class HelpGroupHeadersTest extends TestCase
{
    private const string CONTENT = __DIR__ . '/../../../../site/content';

    public function testEveryGroupHasALineAndAnIconTheAppHas(): void
    {
        $scan = (new ContentScanner(self::CONTENT))->scan();
        $groups = 0;
        foreach (array_keys(Menu::SECTIONS) as $section) {
            foreach ($scan['menu'][$section] ?? [] as $group) {
                $groups++;
                $key = $section . '/' . $group['slug'];
                $details = $scan['groups'][$key] ?? ['description' => '', 'icon' => ''];
                self::assertNotSame('', $details['description'], $key . '/_group.md has no description.');
                self::assertNotNull(
                    Icon::tryFrom($details['icon']),
                    $key . '/_group.md names the icon "' . $details['icon'] . '", which is no case of App\Web\Config\Icon.',
                );
            }
        }

        self::assertGreaterThan(0, $groups, 'The scan found no group, so this test checks nothing.');
    }
}
