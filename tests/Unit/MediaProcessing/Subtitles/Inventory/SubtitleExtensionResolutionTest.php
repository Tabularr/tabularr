<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Inventory;

use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Pins the extension mapping shared by both subtitle metadata paths. */
final class SubtitleExtensionResolutionTest extends TestCase
{
    /** @return iterable<string, array{string, string|null, string}> */
    public static function cases(): iterable
    {
        yield 'ASS codec wins over format' => ['S_TEXT/ASS', 'SubRip', 'ass'];
        yield 'SRT codec' => ['S_TEXT/UTF8', null, 'srt'];
        yield 'WebVTT codec' => ['D_WEBVTT/SUBTITLES', null, 'vtt'];
        yield 'Kate codec' => ['S_KATE', null, 'ogg'];
        yield 'MediaInfo fallback' => ['', 'SubRip', 'srt'];
        yield 'MP4 timed text codec' => ['tx3g', 'Timed Text', 'srt'];
        yield 'MP4 timed text format' => ['', 'Timed Text', 'srt'];
        yield 'unknown' => ['unknown', 'unknown', ''];
    }

    #[DataProvider('cases')]
    public function testResolvesExtension(string $codec, ?string $format, string $expected): void
    {
        self::assertSame($expected, SubtitleFormat::resolveExtension($codec, $format));
    }
}
