<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\SubtitleManager;

use App\MediaProcessing\Subtitles\Inventory\SubtitleInventory;
use App\MediaProcessing\Subtitles\Inventory\SubtitleOrigin;
use App\Tasks\SubtitleApply\SubtitleApplyRequest;
use App\Tasks\SubtitleApply\SubtitleApplyRoute;
use App\Tasks\SubtitleApply\SubtitleApplyRouting;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\BuildsSubtitleCleanStep;
use Tests\Support\Subtitles\BuildsSubtitlePreview;

/**
 * Covers {@see \App\Web\Services\SubtitleManager\SubtitleCleanStep}: which subtitle the panel
 * previews, with which options and choices, and what the left column learns from it.
 *
 * @phpstan-import-type CleanPanel from \App\Web\Services\SubtitleManager\SubtitleCleanPanelPresenter
 * @phpstan-import-type RowResult from \App\Web\Services\SubtitleManager\SubtitleCleanPanelPresenter
 */
final class SubtitleCleanStepTest extends TestCase
{
    use BuildsSubtitleCleanStep;
    use BuildsSubtitlePreview;

    private const string ADS = "1\n00:00:10,000 --> 00:00:11,000\nwww.opensubtitles.org\n\n"
        . "2\n00:00:50,000 --> 00:00:51,000\nA normal dialogue line.\n\n";

    private SubtitleInventory $inventory;

    protected function setUp(): void
    {
        $this->buildLibrary();
        file_put_contents($this->season . '/Harbor Lights - S01E04 - The Tide Table.en.srt', self::ADS);
        clearstatcache();
        $this->inventory = $this->inventoryOf();
    }

    protected function tearDown(): void
    {
        $this->closeLibraryDatabases();
    }

    public function testThePanelPreviewsTheFirstRoutedSubtitleWhenNoneIsFocused(): void
    {
        $step = $this->panel([$this->externalKey('.en.srt'), $this->embeddedKey('333')], '');

        self::assertSame($this->externalKey('.en.srt'), $step['focus']);
        self::assertSame('ready', $step['panel']['state']);
        self::assertSame([$this->externalKey('.en.srt')], array_keys($step['results']));
        self::assertSame('1 removed', $step['results'][$this->externalKey('.en.srt')]['chips'][0]['text']);
    }

    public function testTheFocusStaysOnARoutedSubtitleAndLeavesOneThatIsNot(): void
    {
        $kept = $this->panel([$this->externalKey('.en.srt'), $this->embeddedKey('333')], $this->embeddedKey('333'));
        $moved = $this->panel([$this->externalKey('.en.srt')], $this->embeddedKey('333'));

        self::assertSame($this->embeddedKey('333'), $kept['focus']);
        self::assertSame('pending', $kept['panel']['state'], 'The track is not extracted yet.');
        self::assertSame($this->externalKey('.en.srt'), $moved['focus']);
    }

    public function testTheOptionsCoverEveryKindListedAndTheChoicesReachThePreview(): void
    {
        $identity = '10000:' . hash('sha256', 'www.opensubtitles.org');

        $step = $this->panel([$this->externalKey('.en.srt')], '', [$this->externalKey('.en.srt') => [$identity => 'keep']], [$this->embeddedKey('333')]);

        self::assertContains('subtitle_formats', array_column($step['panel']['options']['fields'], 'key'), 'A refused track still brings its task\'s options.');
        self::assertNotContains('subtitle_languages', array_column($step['panel']['options']['fields'], 'key'));
        self::assertNotNull($step['panel']['diff']);
        self::assertSame('Kept', $step['panel']['diff']->rows[0]->label);
        self::assertSame('No Change', $step['results'][$this->externalKey('.en.srt')]['chips'][0]['text']);
    }

    /**
     * @param list<string> $routed the subtitles the routing sends to a task
     * @param array<string, array<string, 'keep'|'remove'>> $choices
     * @param list<string> $refused subtitles listed but not routed
     * @return array{panel: CleanPanel, results: array<string, RowResult>, focus: string}
     */
    private function panel(array $routed, string $focus, array $choices = [], array $refused = []): array
    {
        $sources = [];
        foreach ([...$routed, ...$refused] as $key) {
            $sources[] = ['key' => $key, 'line_overrides' => $choices[$key] ?? []];
        }
        $request = SubtitleApplyRequest::fromArray(['sources' => $sources]);
        self::assertTrue($request->isSuccess(), $request->getMessage());
        $routes = [];
        foreach ([SubtitleOrigin::External, SubtitleOrigin::Embedded] as $kind) {
            $keys = array_values(array_filter($routed, static fn(string $key): bool => str_starts_with($key, $kind->value . ':')));
            if ($keys !== []) {
                $routes[] = new SubtitleApplyRoute($kind, 'clean', 'Clean', $keys, count($keys), []);
            }
        }
        $routing = new SubtitleApplyRouting($routes, array_map(static fn(string $key): array => ['key' => $key, 'reason' => 'Refused.'], $refused), inventory: $this->inventory);

        return $this->cleanStep($this->reader(), $this->library)->panel($request->getValue(), $routing, $this->inventory, [], $focus, '');
    }

    private function inventoryOf(): SubtitleInventory
    {
        $located = $this->locator()->locate($this->externalKey('.en.srt'));
        self::assertTrue($located->isSuccess(), $located->getMessage());

        return new SubtitleInventory([$located->getValue()->video], [], [], false);
    }
}
