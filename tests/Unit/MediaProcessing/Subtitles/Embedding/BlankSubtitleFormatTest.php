<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Embedding;

use App\MediaProcessing\Subtitles\Embedding\BlankSubtitleFormat;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerFormat;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerLayout;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerTrack;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\TrackKind;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\TrackProperties;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Covers format detection from muxer codec identifiers and ambiguous layouts. */
final class BlankSubtitleFormatTest extends TestCase
{
    /** @return iterable<string, array{list<string>, BlankSubtitleFormat}> */
    public static function subtitleLayouts(): iterable
    {
        yield 'Matroska ASS' => [['S_TEXT/ASS', 'S_TEXT/ASS'], BlankSubtitleFormat::Ass];
        yield 'Matroska SSA' => [['S_TEXT/SSA'], BlankSubtitleFormat::Ssa];
        yield 'Matroska WebVTT' => [['S_TEXT/WEBVTT'], BlankSubtitleFormat::Vtt];
        yield 'Matroska SubRip' => [['S_TEXT/UTF8'], BlankSubtitleFormat::Srt];
        yield 'ffprobe ASS' => [['ass'], BlankSubtitleFormat::Ass];
        yield 'ffprobe SSA' => [['ssa'], BlankSubtitleFormat::Ssa];
        yield 'ffprobe WebVTT' => [['webvtt'], BlankSubtitleFormat::Vtt];
        yield 'ffprobe SubRip' => [['subrip'], BlankSubtitleFormat::Srt];
        yield 'case normalization' => [['s_text/ass'], BlankSubtitleFormat::Ass];
        yield 'mixed text formats' => [['S_TEXT/ASS', 'S_TEXT/UTF8'], BlankSubtitleFormat::Srt];
        yield 'mixed styled formats' => [['S_TEXT/ASS', 'S_TEXT/SSA'], BlankSubtitleFormat::Srt];
        yield 'styled and bitmap' => [['S_TEXT/ASS', 'S_HDMV/PGS'], BlankSubtitleFormat::Srt];
        yield 'bitmap and styled' => [['S_HDMV/PGS', 'S_TEXT/ASS'], BlankSubtitleFormat::Srt];
        yield 'unknown codec' => [['unknown'], BlankSubtitleFormat::Srt];
        yield 'MP4 timed text' => [['mov_text'], BlankSubtitleFormat::Srt];
        yield 'no subtitles' => [[], BlankSubtitleFormat::Srt];
    }

    /** @param list<string> $codecs */
    #[DataProvider('subtitleLayouts')]
    public function testAutomaticMatchesSupportedSubtitlesOrFallsBack(array $codecs, BlankSubtitleFormat $expected): void
    {
        $tracks = [new ContainerTrack(0, TrackKind::Video, 'V_MPEG4/ISO/AVC', '1', 'und', new TrackProperties())];
        foreach ($codecs as $ordinal => $codec) {
            $tracks[] = new ContainerTrack($ordinal + 1, TrackKind::Subtitles, $codec, (string) ($ordinal + 2), 'eng', new TrackProperties());
        }

        self::assertSame($expected, BlankSubtitleFormat::automaticFor(new ContainerLayout(ContainerFormat::Matroska, $tracks)));
    }
}
