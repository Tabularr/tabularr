<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Core\Logging\LogThreshold;
use App\Web\Presenters\LogViewerToolbar;
use PHPUnit\Framework\TestCase;

/**
 * The Settings to Logs viewer toolbar. Its two lists are what the page renders at first
 * paint AND what /ui/logs/state hands back to refresh the open viewer, so they are
 * pinned here once for both.
 */
final class LogViewerToolbarTest extends TestCase
{
    private LogViewerToolbar $toolbar;

    protected function setUp(): void
    {
        $this->toolbar = new LogViewerToolbar();
    }

    public function testLevelsBelowTheWriteThresholdAreOfferedButNotSelectable(): void
    {
        $state = $this->toolbar->state(['app.log'], 'app.log', LogThreshold::Info);

        $disabled = [];
        foreach ($state['levels'] as $option) {
            if ($option['disabled']) {
                $disabled[] = $option['value'];
            }
        }

        self::assertSame(['DEBUG', 'VERBOSE'], $disabled, 'Only levels under the floor are unselectable.');
        self::assertCount(6, $state['levels'], 'Every level stays listed — unselectable, not hidden.');
        self::assertStringContainsString(
            'logging is set to "Info"',
            $state['levels'][0]['title'],
            'The disabled option says why, naming the configured level.',
        );
    }

    public function testLoweringTheThresholdMakesTheFinerLevelsSelectableAgain(): void
    {
        // The bug this guards: a level lowered to Debug under Settings to General left the
        // viewer still refusing Debug, because the toolbar was only ever built once.
        $state = $this->toolbar->state(['app.log'], 'app.log', LogThreshold::Debug);

        foreach ($state['levels'] as $option) {
            self::assertFalse($option['disabled'], $option['value'] . ' must be selectable at minimum_log_level=debug.');
            self::assertSame('', $option['title']);
        }
        self::assertSame('DEBUG', $state['defaultLevel'], 'The viewer opens at the finest level the log carries.');
        self::assertSame('debug', $state['minLevel']);
    }

    public function testTheViewerOpensAtTheFloorRatherThanBelowIt(): void
    {
        self::assertSame('WARNING', $this->toolbar->state([], '', LogThreshold::Warning)['defaultLevel']);
        self::assertSame('INFO', $this->toolbar->state([], '', LogThreshold::Info)['defaultLevel']);
    }

    public function testSilentLeavesEveryLevelUnselectableAndStillOpensSomewhere(): void
    {
        // `silent` outranks every filterable level: nothing is being written at all, so no
        // floor is honest. The viewer must still name a level rather than an empty string.
        $state = $this->toolbar->state(['app.log'], 'app.log', LogThreshold::Silent);

        foreach ($state['levels'] as $option) {
            self::assertTrue($option['disabled'], $option['value'] . ' cannot be selected when nothing is written.');
        }
        self::assertSame('DEBUG', $state['defaultLevel']);
    }

    public function testTheFileListIsTheLiveNamesInListingOrder(): void
    {
        $state = $this->toolbar->state(['app.log', 'run.log'], 'app.log', LogThreshold::Info);

        self::assertSame(
            [
                ['value' => 'app.log', 'label' => 'app.log'],
                ['value' => 'run.log', 'label' => 'run.log'],
            ],
            $state['files'],
        );
    }

    public function testTheDefaultFileIsTheMainLogWhenItIsPresentAndTheFirstOtherwise(): void
    {
        self::assertSame(
            'app.log',
            $this->toolbar->state(['run.log', 'app.log'], 'app.log', LogThreshold::Info)['defaultFile'],
        );
        self::assertSame(
            'run.log',
            $this->toolbar->state(['run.log'], 'app.log', LogThreshold::Info)['defaultFile'],
            'A log directory without the main log still opens on something.',
        );
        self::assertSame(
            '',
            $this->toolbar->state([], 'app.log', LogThreshold::Info)['defaultFile'],
            'An empty log directory selects nothing — the page renders no viewer at all.',
        );
    }
}
