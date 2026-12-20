<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\SubtitleManager;

use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventory;
use App\MediaProcessing\Subtitles\Inventory\VideoSubtitles;
use App\Web\Services\SubtitleManager\SubtitleConvertPanelPresenter;
use App\Web\Services\SubtitleManager\SubtitleConvertPreview;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\BuildsSubtitleConvertStep;
use Tests\Support\Subtitles\ConvertPreviewFactory;
use Tests\Support\Subtitles\SubtitleSourceBuilder;

/**
 * Covers {@see SubtitleConvertPanelPresenter}: the file bar, what the target keeps and drops,
 * the sample cue and the left column's result, from a preview the test gives.
 */
final class SubtitleConvertPanelPresenterTest extends TestCase
{
    use BuildsSubtitleConvertStep;

    private const string ASS = "[Script Info]\nScriptType: v4.00+\n\n[V4+ Styles]\n"
        . "Format: Name, Fontname, Fontsize, PrimaryColour\nStyle: Default,Arial,20,&H00FFFFFF\n\n"
        . "[Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n"
        . "Dialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,Plain words\n"
        . "Dialogue: 0,0:00:07.00,0:00:08.00,Default,,0,0,0,,{\\fnGeorgia\\i1}Harbor sign\n";

    public function testSummaryNamesWhatTheTargetKeepsAndDrops(): void
    {
        self::assertSame(
            'Every cue takes the style the options set. ASS keeps italics, bold, underline, and the top position. Font colors are dropped.',
            SubtitleConvertPanelPresenter::summary('ass', ['Italics', 'Bold', 'Underline', 'Top position'], ['Font colors']),
        );
        self::assertSame('SRT keeps italics and bold.', SubtitleConvertPanelPresenter::summary('srt', ['Italics', 'Bold'], []));
    }

    public function testAnEmbeddedTrackShowsItsNumberTheSampleOfItsFirstChangeAndItsResult(): void
    {
        $source = SubtitleSourceBuilder::embedded(4, '/tv/Show - S01E04.mkv', SubtitleFormat::Ass, uniqueId: '777', streamOrder: 3, title: '');
        $inventory = new SubtitleInventory([new VideoSubtitles(4, '/tv/Show - S01E04.mkv', 'Show', [[1, 4]], 'The Tide Table', null, new SourceFingerprint(1000, 1_700_000_000), [$source])], [], [], false);
        $converted = ConvertPreviewFactory::real()->fromText(self::ASS, 'Show_track3_[en].ass', 'srt');
        self::assertTrue($converted->isSuccess(), $converted->getMessage());
        $preview = SubtitleConvertPreview::ready('ass', 'srt', self::ASS, $converted->getValue(), null, new SourceFingerprint(1000, 1_700_000_000));

        $panel = $this->convertPanelPresenter()->present($inventory, [$source->key()], $source->key(), $preview, $this->options(), 'ass');

        self::assertSame('S01E04', $panel['videoName']);
        self::assertSame('English, Track 3, ASS', $panel['name']);
        self::assertSame('ass', $panel['playerKind']);
        self::assertSame('SRT', $panel['targetLabel'], 'An embedded track converts to SRT whatever the external target is.');
        self::assertSame(['Harbor sign'], $panel['sample']['after']['lines'] ?? null);
        self::assertTrue($panel['sample']['after']['italic'] ?? false);
        self::assertNull($panel['sample']['style'] ?? null);
        self::assertSame(['kind' => 'text', 'text' => $converted->getValue()['afterText']], $panel['after']);
        self::assertSame(
            ['chips' => [['text' => 'Effects dropped in 1 cue', 'kind' => 'warn'], ['text' => 'Converted and put back', 'kind' => 'note']], 'changed' => true, 'fingerprint' => ['size' => 1000, 'mtime' => 1_700_000_000]],
            $panel['result'],
        );
    }

    public function testAFailedPreviewHasNoResultAndAFocusNotListedIsEmpty(): void
    {
        $source = SubtitleSourceBuilder::external(4, '/tv/Show - S01E04.en.ass');
        $inventory = new SubtitleInventory([new VideoSubtitles(4, '/tv/Show - S01E04.mkv', 'Show', [[1, 4]], 'The Tide Table', null, new SourceFingerprint(1000, 1_700_000_000), [$source])], [], [], false);

        $failed = $this->convertPanelPresenter()->present($inventory, [$source->key()], $source->key(), SubtitleConvertPreview::failed('The file cannot be read.'), $this->options(), 'srt');
        $empty = $this->convertPanelPresenter()->present($inventory, [], $source->key(), null, $this->options(), 'srt');

        self::assertSame(['failed', 'The file cannot be read.', null, null], [$failed['state'], $failed['reason'], $failed['result'], $failed['diff']]);
        self::assertSame(['empty', '', 0], [$empty['state'], $empty['focus'], $empty['videoId']]);
    }

    /** @return array{fields: list<array<string, mixed>>, values: array<string, mixed>, presets: list<array{id: int, name: string, task: string, options: array<string, mixed>, menu: array<string, string>}>, preset: string, changed: bool, saveTask: string} */
    private function options(): array
    {
        return ['fields' => [], 'values' => [], 'presets' => [], 'preset' => '', 'changed' => false, 'saveTask' => ''];
    }
}
