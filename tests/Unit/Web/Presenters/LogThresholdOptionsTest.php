<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Core\Logging\LogThreshold;
use App\Web\Presenters\LogThresholdOptions;
use PHPUnit\Framework\TestCase;

/**
 * The `minimum_log_level` / `task_log_level` dropdowns must offer every
 * {@see LogThreshold}, and the General page must build them from here.
 *
 * The omission this guards against actually shipped: both dropdowns were JSON literals
 * in the view and neither listed Notice, so a threshold the save accepted, the
 * Logger honored and Settings to Logs offered as a filter could not be chosen anywhere.
 * The word's only appearance in the interface was in a viewer dropdown listing a level
 * the user had never been given.
 */
final class LogThresholdOptionsTest extends TestCase
{
    public function testEveryThresholdIsOffered(): void
    {
        $values = array_column(LogThresholdOptions::forSelect(), 'value');

        self::assertSame(
            array_map(static fn(LogThreshold $t): string => $t->value, LogThreshold::cases()),
            $values,
            'every LogThreshold case must be selectable, in severity order',
        );
    }

    public function testNoticeIsAmongThem(): void
    {
        self::assertContains('notice', array_column(LogThresholdOptions::forSelect(), 'value'));
    }

    public function testOptionsAreOrderedLeastToMostRestrictive(): void
    {
        $ranks = array_map(
            static fn(array $option): int => (LogThreshold::from($option['value']))->rank(),
            LogThresholdOptions::forSelect(),
        );

        $sorted = $ranks;
        sort($sorted);
        self::assertSame($sorted, $ranks);
    }

    public function testLabelsAreCapitalised(): void
    {
        foreach (LogThresholdOptions::forSelect() as $option) {
            self::assertSame(ucfirst($option['value']), $option['label']);
        }
    }

    /**
     * The view must not go back to a literal list. That is the whole failure mode.
     */
    public function testTheDomainPagesBuildBothDropdownsFromThisPresenter(): void
    {
        $views = dirname(__DIR__, 4) . '/src/Web/Views/pages/settings/';
        $source = (string) file_get_contents($views . 'logs.php')
            . (string) file_get_contents($views . 'tasks.php');
        // Both pages are on the settings shell, so each dropdown sits in a section partial.
        foreach (['logs', 'tasks'] as $slug) {
            foreach (glob(dirname($views) . '/../partials/settings/' . $slug . '/*.php') ?: [] as $partial) {
                $source .= (string) file_get_contents($partial);
            }
        }

        self::assertStringContainsString('LogThresholdOptions::forSelect()', $source);
        foreach (['minimum_log_level', 'task_log_level'] as $key) {
            self::assertMatchesRegularExpression(
                '/["\']name["\'] => ["\']' . preg_quote($key, '/') . '["\'].*["\']options["\'] => \$logLevelOptions/s',
                $source,
                sprintf('%s must take its options from LogThresholdOptions.', $key),
            );
        }
    }
}
