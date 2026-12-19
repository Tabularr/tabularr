<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\SubtitleManager;

use App\Core\Utils\NameMark;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextTrack;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextTrackKind;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventory;
use App\MediaProcessing\Subtitles\Inventory\SubtitleOrigin;
use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\SubtitleApply\SubtitleApplyRequest;
use App\Tasks\SubtitleApply\SubtitleApplyRoute;
use App\Tasks\SubtitleApply\SubtitleApplyRouting;
use App\Tasks\User\Subtitles\ConvertSubtitles;
use App\Web\Services\SubtitleManager\SubtitleConvertStep;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\BuildsSubtitleConvertStep;
use Tests\Support\Subtitles\BuildsSubtitlePreview;
use Tests\Support\Tasks\TaskKeys;

/**
 * Covers {@see SubtitleConvertStep} and the panel it presents: which subtitle is previewed,
 * which options the target format shows, and what the panel and the left column show.
 *
 * @phpstan-import-type ConvertPanel from \App\Web\Services\SubtitleManager\SubtitleConvertPanelPresenter
 * @phpstan-import-type RowResult from \App\Web\Services\SubtitleManager\SubtitleConvertPanelPresenter
 */
final class SubtitleConvertStepTest extends TestCase
{
    use BuildsSubtitleConvertStep;
    use BuildsSubtitlePreview;

    private SubtitleInventory $inventory;

    protected function setUp(): void
    {
        $this->buildLibrary();
        $this->seedTextTrack($this->db, $this->videoId, ['stream_order' => 6, 'track_id' => 7, 'unique_id' => '777', 'format' => 'ASS', 'codec_id' => 'S_TEXT/ASS', 'element_count' => 3, 'title' => 'English', 'language' => 'en', 'language_normalized' => 'EN']);
        file_put_contents($this->season . '/Harbor Lights - S01E04 - The Tide Table.en.ass', SubtitleConvertPreviewerTest::ASS_WITH_AD);
        clearstatcache();
        $located = $this->locator()->locate($this->externalKey('.en.ass'));
        self::assertTrue($located->isSuccess(), $located->getMessage());
        $this->inventory = new SubtitleInventory([$located->getValue()->video], [], [], false);
    }

    protected function tearDown(): void
    {
        $this->closeLibraryDatabases();
    }

    public function testAnAssFileConvertsToSrtWithTheTargetDrawnApartAndTheStyleLeftOut(): void
    {
        $step = $this->panel([$this->externalKey('.en.ass'), $this->embeddedKey('777')], '', []);
        $panel = $step['panel'];
        $keys = array_column($panel['options']['fields'], 'key');

        self::assertSame($this->externalKey('.en.ass'), $step['focus']);
        self::assertSame('srt', $panel['target']);
        self::assertNotContains('target_format', $keys, 'The panel draws the target as its own control.');
        self::assertNotContains('font', $keys, 'The ASS style belongs to SRT to ASS.');
        self::assertNotContains('languages', $keys, 'A plan replaces the video task\'s language list.');
        self::assertContains('convert_styled', $keys);
        self::assertContains('keep_original', $keys);
        self::assertSame('SRT keeps italics, bold, and the top position. Fonts, colors, karaoke timing, free positioning, drawings, and comments are dropped.', $panel['summary']);
        self::assertSame('', $panel['cleanNote']);
        self::assertEquals(['tags_converted' => 1, 'position_kept' => 1], $panel['diff']?->counts);
        self::assertSame(['Harbor Research Station'], $panel['sample']['after']['lines'] ?? null);
        self::assertTrue($panel['sample']['after']['top'] ?? false);
        self::assertNull($panel['sample']['style'] ?? null);
        self::assertSame('text', $panel['after']['kind'] ?? null);
        self::assertSame([['text' => 'Nothing dropped', 'kind' => 'muted']], $step['results'][$this->externalKey('.en.ass')]['chips']);
    }

    public function testAssAsTheTargetShowsTheStyleAndLeavesTheVideoTasksOut(): void
    {
        $step = $this->panel([$this->externalKey('.en.srt')], '', ['target_format' => 'ass', 'size' => 72, 'text_color' => '#FFD34D'], [$this->embeddedKey('777')]);
        $panel = $step['panel'];
        $keys = array_column($panel['options']['fields'], 'key');

        self::assertSame('ass', $panel['target']);
        self::assertContains('font', $keys);
        self::assertNotContains('convert_styled', $keys, 'No embedded track converts to ASS.');
        self::assertSame(['font' => 'Arial', 'size' => 72, 'color' => '#FFD34D', 'outline' => 2.5, 'shadow' => 1.0, 'margin' => 40], $panel['sample']['style'] ?? null);
        self::assertSame('ass', $panel['after']['kind'] ?? null);
        self::assertTrue($panel['options']['changed']);
    }

    /** With Clean Subtitles After Conversion on, an embedded track's preview shows the clean and says the track goes back. */
    public function testAnEmbeddedTrackPreviewsItsCleanAndSaysItGoesBack(): void
    {
        $this->extracted([new EmbeddedTextTrack(6, '777', 'S_TEXT/ASS', EmbeddedTextTrackKind::Text, 't6.ass', 'ass')], ['t6.ass' => SubtitleConvertPreviewerTest::ASS_WITH_AD]);

        $step = $this->panel([$this->externalKey('.en.ass'), $this->embeddedKey('777')], $this->embeddedKey('777'), ['clean_subtitle_text' => true]);

        self::assertSame(2, $step['panel']['position']);
        self::assertSame($this->externalKey('.en.ass'), $step['panel']['previous']);
        self::assertSame(NameMark::fromStars('The task cleans the converted track too, as *Clean Subtitle Files* does.'), $step['panel']['cleanNote']);
        self::assertSame(
            [['text' => '1 removed', 'kind' => 'danger'], ['text' => 'Converted and put back', 'kind' => 'note']],
            $step['results'][$this->embeddedKey('777')]['chips'],
        );
    }

    /** A conversion cleans only when a person turns cleaning on, so by default the preview removes no cue and promises no clean. */
    public function testAnEmbeddedTrackIsNotCleanedByDefault(): void
    {
        $this->extracted([new EmbeddedTextTrack(6, '777', 'S_TEXT/ASS', EmbeddedTextTrackKind::Text, 't6.ass', 'ass')], ['t6.ass' => SubtitleConvertPreviewerTest::ASS_WITH_AD]);

        $step = $this->panel([$this->externalKey('.en.ass'), $this->embeddedKey('777')], $this->embeddedKey('777'), []);

        self::assertSame('', $step['panel']['cleanNote']);
        self::assertNotContains(['text' => '1 removed', 'kind' => 'danger'], $step['results'][$this->embeddedKey('777')]['chips']);
    }

    public function testAPresetThatSetsTheTargetIsOffered(): void
    {
        $preset = new TaskPreset(9, 'Styled ASS', TaskKeys::of(ConvertSubtitles::class), null, ['target_format' => 'ass', 'font' => 'Georgia'], '', '', null, null);

        $step = $this->panel([$this->externalKey('.en.srt')], '', ['target_format' => 'ass', 'font' => 'Georgia'], [], [$preset], '9');

        self::assertSame('9', $step['panel']['options']['preset']);
        self::assertSame(['target_format' => 'ass', 'font' => 'Georgia'], $step['panel']['options']['presets'][0]['options']);
    }

    public function testNothingRoutedLeavesThePanelEmpty(): void
    {
        $step = $this->panel([], $this->externalKey('.en.ass'), ['target_format' => 'ass'], [$this->externalKey('.en.ass')]);

        self::assertSame('', $step['focus']);
        self::assertSame('empty', $step['panel']['state']);
        self::assertSame('ASS', $step['panel']['targetLabel']);
        self::assertSame([], $step['results']);
    }

    /**
     * @param list<string> $routed the subtitles the routing sends to a task
     * @param array<string, mixed> $options
     * @param list<string> $refused subtitles listed but not routed
     * @param list<TaskPreset> $presets
     * @return array{panel: ConvertPanel, results: array<string, RowResult>, focus: string}
     */
    private function panel(array $routed, string $focus, array $options, array $refused = [], array $presets = [], string $preset = ''): array
    {
        $sources = array_map(static fn(string $key): array => ['key' => $key], [...$routed, ...$refused]);
        $request = SubtitleApplyRequest::fromArray(['sources' => $sources, 'options' => $options]);
        self::assertTrue($request->isSuccess(), $request->getMessage());
        $routes = [];
        foreach ([SubtitleOrigin::External, SubtitleOrigin::Embedded] as $kind) {
            $keys = array_values(array_filter($routed, static fn(string $key): bool => str_starts_with($key, $kind->value . ':')));
            if ($keys !== []) {
                $routes[] = new SubtitleApplyRoute($kind, 'convert', 'Convert', $keys, count($keys), []);
            }
        }
        $routing = new SubtitleApplyRouting($routes, array_map(static fn(string $key): array => ['key' => $key, 'reason' => 'Refused.'], $refused), inventory: $this->inventory);

        return $this->convertStep($this->reader(), $this->embeddedStore->root(), $presets)
            ->panel($request->getValue(), $routing, $this->inventory, [], $focus, $preset);
    }
}
