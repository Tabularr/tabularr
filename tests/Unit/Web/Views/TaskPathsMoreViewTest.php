<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Config\SettingsRegistry;
use PHPUnit\Framework\TestCase;

/**
 * The dashboard's path disclosure lists a run's paths up to the listed limit and counts the
 * rest, so a run over a large selection never expands into thousands of lines.
 */
final class TaskPathsMoreViewTest extends TestCase
{
    private const string PARTIAL = __DIR__ . '/../../../../src/Web/Views/partials/task-paths-more.php';

    public function testTheExpandedListStopsAtTheLimitAndCountsTheRest(): void
    {
        // The partial takes the paths past the dashboard's three-path preview.
        $beyondPreview = SettingsRegistry::TASK_TARGET_PATHS_LISTED - 3;
        $html = $this->render(array_map(static fn(int $n): string => '/media/Show/' . $n, range(1, $beyondPreview + 40)), true);

        self::assertSame($beyondPreview + 1, substr_count($html, '<span class="td-path-line"'));
        self::assertStringContainsString('/media/Show/' . $beyondPreview . '"', $html);
        self::assertStringNotContainsString('/media/Show/' . ($beyondPreview + 1) . '"', $html);
        self::assertStringContainsString('40 more paths not listed', $html);
        self::assertStringContainsString('Show Fewer Paths', $html);
    }

    public function testTheCollapsedControlNamesHowManyPathsItShows(): void
    {
        $beyondPreview = SettingsRegistry::TASK_TARGET_PATHS_LISTED - 3;

        self::assertStringContainsString('Show All Paths (2 More)', $this->render(['/a', '/b'], false));
        self::assertStringContainsString(
            'Show ' . $beyondPreview . ' More Paths',
            $this->render(array_map(static fn(int $n): string => '/p/' . $n, range(1, $beyondPreview + 1)), false),
        );
        self::assertStringNotContainsString('<button', $this->render([], false));
    }

    /** @param list<string> $paths */
    private function render(array $paths, bool $pathsExpanded): string
    {
        $pathsJobId = 7;
        ob_start();
        try {
            include self::PARTIAL;
        } finally {
            $html = (string) ob_get_clean();
        }

        return $html;
    }
}
