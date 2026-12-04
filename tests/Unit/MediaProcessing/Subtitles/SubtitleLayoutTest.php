<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles;

use App\MediaProcessing\Subtitles\SubtitleLayout;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A task that rewrites a subtitle keeps the encoding, the byte order mark, and the line endings
 * the file had, because those are not what the task repairs.
 */
final class SubtitleLayoutTest extends TestCase
{
    private const string BOM = "\xEF\xBB\xBF";

    /** @return array<string, array{string, string, string}> the original, the new text, and the bytes written */
    public static function cases(): array
    {
        return [
            'a mark and Windows endings come back' => [self::BOM . "1\r\nA\r\n", "1\nB\n", self::BOM . "1\r\nB\r\n"],
            'a mark comes back with Unix endings' => [self::BOM . "1\nA\n", "1\nB\n", self::BOM . "1\nB\n"],
            'Windows endings come back with no mark' => ["1\r\nA\r\n", "1\nB\n", "1\r\nB\r\n"],
            'a plain file stays plain' => ["1\nA\n", "1\nB\n", "1\nB\n"],
            'mixed endings take the ending most lines use' => ["1\r\nA\nC\r\n", "1\nB\n", "1\r\nB\r\n"],
            'mixed endings that are mostly Unix stay Unix' => ["1\nA\r\nC\n", "1\r\nB\r\n", "1\nB\n"],
            'carriage returns alone come back' => ["1\rA\rC\r", "1\nB\n", "1\rB\r"],
            'a mark already written is not written twice' => [self::BOM . "1\nA\n", self::BOM . "1\nB\n", self::BOM . "1\nB\n"],
            'text the task wrote with Windows endings keeps no stray carriage return' => ["1\r\nA\r\n", "1\r\nB\r\n", "1\r\nB\r\n"],
            'a UTF-16 file is written in UTF-16 with its mark and Windows endings' => ["\xFF\xFE1\0\r\0\n\0A\0\r\0\n\0", "1\nB\n", "\xFF\xFE1\0\r\0\n\0B\0\r\0\n\0"],
            'a big-endian UTF-16 file stays big-endian' => ["\xFE\xFF\x001\x00\n\x00A\x00\n", "1\nB\n", "\xFE\xFF\x001\x00\n\x00B\x00\n"],
            'UTF-16 with no mark stays UTF-16 with no mark' => ["\x001\x00\r\x00\n\x00A\x00\r\x00\n", "1\nB\n", "\x001\x00\r\x00\n\x00B\x00\r\x00\n"],
            'a UTF-16 file keeps a character outside ASCII' => ["\xFF\xFE1\0\n\0A\0\n\0", "1\n\u{00E9}\n", "\xFF\xFE1\0\n\0\xE9\0\n\0"],
            'a UTF-32 file is written in UTF-32' => ["\xFF\xFE\0\0" . "1\0\0\0\r\0\0\0\n\0\0\0", "1\nB\n", "\xFF\xFE\0\0" . "1\0\0\0\r\0\0\0\n\0\0\0B\0\0\0\r\0\0\0\n\0\0\0"],
            'a Windows-1252 file the task converts keeps its Windows endings' => ["1\r\n\x93A\x94\r\n", "1\n\u{201C}A\u{201D}\n", "1\r\n\u{201C}A\u{201D}\r\n"],
            'an empty original leaves the text alone' => ['', "1\nB\n", "1\nB\n"],
        ];
    }

    #[DataProvider('cases')]
    public function testTheRewriteKeepsTheOriginalsLayout(string $original, string $text, string $expected): void
    {
        self::assertSame($expected, SubtitleLayout::of($original)->bytesFor($text));
    }

    /** A preview shows the text in UTF-8 with the original's line endings, whatever the file's encoding. */
    public function testThePreviewTextOfAUtf16FileIsUtf8WithItsLineEndings(): void
    {
        self::assertSame("1\r\nB\r\n", SubtitleLayout::of("\xFF\xFE1\0\r\0\n\0A\0\r\0\n\0")->applyTo("1\nB\n"));
    }
}
