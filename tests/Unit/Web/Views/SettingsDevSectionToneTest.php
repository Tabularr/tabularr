<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Web\Help\HelpTopics;
use PHPUnit\Framework\TestCase;

/**
 * A developer-only Settings section is marked in the info tone, its tile, its tag, and the Dev
 * badge on its link in the rail, because showing the developer options is the person's own
 * choice and nothing in them is wrong. The warning tone means something is wrong or needs care.
 */
final class SettingsDevSectionToneTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../../..';

    private const array SECTION = ['title' => 'Developer Tools', 'icon' => 'fa-code', 'description' => 'Tools for developing Tabularr.', 'tag' => 'Development', 'dev' => true];

    public function testTheSectionsTileAndTagTakeTheInfoTone(): void
    {
        [$sectionHead] = $this->shell();
        $html = $sectionHead('developer');

        self::assertStringContainsString('<span class="icon-tile icon-tile--sm icon-tile--info">', $html);
        self::assertStringContainsString('<span class="badge badge--sm badge--info">Development</span>', $html);
        self::assertStringNotContainsString('warning', $html);
    }

    public function testTheRailsDevBadgeTakesTheInfoTone(): void
    {
        [, $shellRail] = $this->shell();
        $html = $shellRail();

        self::assertStringContainsString('<span class="badge badge--sm badge--info">Dev</span>', $html);
        self::assertStringNotContainsString('warning', $html);
    }

    /** @return array{callable(string, string=): string, callable(): string} */
    private function shell(): array
    {
        $shellSections = ['developer' => self::SECTION];
        $helpTopics = HelpTopics::none();
        require self::ROOT . '/src/Web/Views/partials/settings/_shell.php';
        /** @var callable(string, string=): string $sectionHead */
        /** @var callable(): string $shellRail */

        return [$sectionHead, $shellRail];
    }
}
