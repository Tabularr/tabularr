<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\MediaTrackLabels;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The short format names the detail band's tab summaries, its panes and its count tables show. */
final class MediaTrackLabelsTest extends TestCase
{
    public function testVideoIsTheCodecAndTheResolutionTier(): void
    {
        self::assertSame('HEVC 1080p', MediaTrackLabels::video('HEVC', 1920, 1080, null));
        // A cropped widescreen frame is still 1080p, the tier the table's Resolution column uses.
        self::assertSame('AVC 1080p', MediaTrackLabels::video('AVC', 1920, 804, null));
        self::assertSame('MPEG-4 480p', MediaTrackLabels::video('MPEG-4 Visual', 720, 480, null));
        self::assertSame('AV1', MediaTrackLabels::video('AV1', null, null, null));
        self::assertSame('4K', MediaTrackLabels::video('', 3840, 2160, null));
        // A square-pixel DVD frame names its source by the frame rate, as VideoResolution does.
        self::assertSame('MPEG-2 480p', MediaTrackLabels::video('MPEG Video', 720, 540, 23.976));
        self::assertSame('MPEG-2 576p', MediaTrackLabels::video('MPEG Video', 720, 540, 25.0));
    }

    public function testAudioUsesTheFilenameSpelling(): void
    {
        self::assertSame('EAC3', MediaTrackLabels::audio('E-AC-3'));
        self::assertSame('EAC3 Atmos', MediaTrackLabels::audio('E-AC-3', null, null, 'JOC'));
        self::assertSame('AAC', MediaTrackLabels::audio('AAC'));
        self::assertSame('', MediaTrackLabels::audio(null));
    }

    #[DataProvider('subtitles')]
    public function testSubtitlesNameTheFileType(?string $format, ?string $codecId, string $expected): void
    {
        self::assertSame($expected, MediaTrackLabels::subtitle($format, $codecId));
    }

    /** @return iterable<string, array{0: ?string, 1: ?string, 2: string}> */
    public static function subtitles(): iterable
    {
        yield 'text in a Matroska file' => ['UTF-8', 'S_TEXT/UTF8', 'SRT'];
        yield 'a SubRip track with no codec id' => ['SubRip', null, 'SRT'];
        yield 'styled text' => ['ASS', 'S_TEXT/ASS', 'ASS'];
        yield 'Blu-ray pictures' => ['PGS', 'S_HDMV/PGS', 'PGS'];
        yield 'DVD pictures' => ['VobSub', 'S_VOBSUB', 'VobSub'];
        yield 'MP4 timed text' => ['Timed Text', 'tx3g', 'TX3G'];
        yield 'an unknown format is kept' => ['Teletext', null, 'Teletext'];
    }

    public function testDistinctKeepsTheFirstOfEachLabelAndDropsBlanks(): void
    {
        self::assertSame(['EAC3', 'AAC'], MediaTrackLabels::distinct(['EAC3', '', 'AAC', 'EAC3']));
        self::assertSame(['608'], MediaTrackLabels::distinct(['608', '608']));
    }
}
