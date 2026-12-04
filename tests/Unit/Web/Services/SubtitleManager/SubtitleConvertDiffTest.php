<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\SubtitleManager;

use App\Config\Config;
use App\Core\Utils\DisplayUtils;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaningOptions;
use App\Web\Presenters\Diff\CueDiffRow;
use App\Web\Services\SubtitleManager\SubtitleConvertDiff;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\ConvertPreviewFactory;
use Tests\Support\Subtitles\SubtitleCleanerFactory;

/**
 * Covers {@see SubtitleConvertDiff}: each source cue is paired with what it became, with the
 * converter's kind and a note that names what was kept and dropped.
 *
 * @phpstan-import-type Converted from \App\Web\Services\SubtitleManager\SubtitleConvertPreview
 */
final class SubtitleConvertDiffTest extends TestCase
{
    private const string HEAD = "[Script Info]\nScriptType: v4.00+\n\n[V4+ Styles]\n"
        . "Format: Name, Fontname, Fontsize, PrimaryColour\nStyle: Default,Arial,20,&H00FFFFFF\n\n"
        . "[Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n";

    public function testEachCueCarriesItsKindAndWhatTheConversionKeptOrDropped(): void
    {
        $diff = SubtitleConvertDiff::rows($this->convert(self::HEAD
            . "Dialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,Plain words\n"
            . "Dialogue: 0,0:00:03.00,0:00:04.00,Default,,0,0,0,,{\\i1}Leaning{\\i0}\\Nand broken\n"
            . "Dialogue: 0,0:00:05.00,0:00:06.00,Default,,0,0,0,,{\\an8}Up top\n"
            . "Dialogue: 0,0:00:07.00,0:00:08.00,Default,,0,0,0,,{\\an8\\fnGeorgia\\c&H55D5F5&}Harbor sign\n"
            . "Dialogue: 0,0:00:09.00,0:00:10.00,Default,,0,0,0,,{\\k40}Llé{\\k35}vame\n", 'test.ass', 'srt'), null);

        self::assertSame(['same', 'tags_converted', 'position_kept', 'effects_dropped', 'effects_dropped'], array_map(static fn(CueDiffRow $row): string => $row->kind, $diff->rows));
        self::assertSame('Italics and line break converted.', $diff->rows[1]->reason);
        self::assertSame('Font and color dropped. Top position kept.', $diff->rows[3]->reason);
        self::assertSame('Karaoke timing dropped.', $diff->rows[4]->reason);
        self::assertSame(['{\\i1}Leaning{\\i0}', 'and broken'], $diff->rows[1]->before[0]->lines, 'A markup cue keeps its tags and breaks at \\N.');
        self::assertSame(['<i>Leaning</i>', 'and broken'], ($diff->rows[1]->after[0] ?? null)?->lines);
        self::assertTrue($diff->rows[1]->before[0]->markup);
        self::assertSame(['tags_converted' => 1, 'position_kept' => 1, 'effects_dropped' => 2], $diff->counts);
        self::assertSame(1, $diff->sameCount);
        self::assertSame(1, $diff->rows[0]->run, 'An unchanged cue folds into its run.');
    }

    public function testACueTheConverterLeftOutSaysWhy(): void
    {
        $diff = SubtitleConvertDiff::rows($this->convert(self::HEAD
            . "Comment: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,Part B\n"
            . "Dialogue: 0,0:00:03.00,0:00:04.00,Default,,0,0,0,,{\\p1}m 0 0 l 100 0 100 100\n"
            . "Dialogue: 0,0:00:05.00,0:00:06.00,Default,,0,0,0,,Twice\n"
            . "Dialogue: 0,0:00:06.00,0:00:07.00,Default,,0,0,0,,Twice\n", 'test.ass', 'srt'), null);

        self::assertSame(['dropped', 'dropped', 'same', 'dropped'], array_map(static fn(CueDiffRow $row): string => $row->kind, $diff->rows));
        self::assertSame('A comment, which no player shows.', $diff->rows[0]->reason);
        self::assertSame('A drawing or an empty cue, which has no text to keep.', $diff->rows[1]->reason);
        self::assertSame('Joined to the cue before it, which shows the same text.', $diff->rows[3]->reason);
        self::assertSame([], $diff->rows[0]->after);
        self::assertSame(1, $diff->afterCount);
    }

    public function testSrtToAssPairsAStartTheHundredthsRounded(): void
    {
        $diff = SubtitleConvertDiff::rows($this->convert(
            "1\n00:00:01,234 --> 00:00:02,000\n<i>Rounded</i>\n\n2\n00:00:03,005 --> 00:00:04,000\nPlain\n",
            'test.srt',
            'ass',
        ), null);

        self::assertSame(['tags_converted', 'same'], array_map(static fn(CueDiffRow $row): string => $row->kind, $diff->rows));
        self::assertSame(['{\\i1}Rounded{\\i0}'], ($diff->rows[0]->after[0] ?? null)?->lines);
        self::assertNotSame([], $diff->rows[1]->after);
    }

    public function testACueTheTasksCleanRemovedSaysSo(): void
    {
        $converted = $this->convert(self::HEAD
            . "Dialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,Subtitles by www.opensubtitles.org\n"
            . "Dialogue: 0,0:00:30.00,0:00:32.00,Default,,0,0,0,,A normal dialogue line.\n", 'Show_track2_[en].ass', 'srt');
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn(dirname(__DIR__, 5));
        [$clean] = SubtitleCleanerFactory::pipeline($config, self::createStub(DisplayUtils::class));
        $cleaned = $clean->fromText($converted['afterText'], 'Show_track2_[en].srt', SubtitleCleaningOptions::fromValues([], false));
        self::assertTrue($cleaned->isSuccess(), $cleaned->getMessage());

        $diff = SubtitleConvertDiff::rows($converted, $cleaned->getValue());

        self::assertSame(['removed', 'same'], array_map(static fn(CueDiffRow $row): string => $row->kind, $diff->rows));
        self::assertStringStartsWith('Clean removed it. ', $diff->rows[0]->reason);
        self::assertSame(1, $diff->afterCount);
    }

    /** @return Converted */
    private function convert(string $text, string $name, string $target): array
    {
        $result = ConvertPreviewFactory::real()->fromText($text, $name, $target);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }
}
