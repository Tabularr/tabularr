<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles;

/**
 * The encoding, the byte order mark, and the line endings of a subtitle file, which a task that
 * rewrites the file gives back to the text it writes.
 *
 * The readers decode a file to UTF-8, drop its byte order mark, and turn its line endings into
 * Unix ones, and the writers write the text as they read it, so a fix or a clean would otherwise
 * change all three in every file it touches although none is what it repairs. A file in UTF-16 or
 * UTF-32 is written back in its own encoding with its own mark, as Sync Subtitle Files writes it.
 * A file whose lines end in more than one way is written with the ending most of its lines use,
 * and a file whose lines end in carriage returns alone keeps them. A file in a legacy code page
 * such as Windows-1252 is written as UTF-8, because the readers convert it and the fix is what
 * makes it readable everywhere.
 */
final readonly class SubtitleLayout
{
    private const string UTF8_BOM = "\xEF\xBB\xBF";

    /** The byte order marks of the encodings written back, by the name `mb_convert_encoding()` takes. */
    private const array MARKS = [
        'UTF-16LE' => "\xFF\xFE",
        'UTF-16BE' => "\xFE\xFF",
        'UTF-32LE' => "\xFF\xFE\x00\x00",
        'UTF-32BE' => "\x00\x00\xFE\xFF",
    ];

    /**
     * @param string $mark The byte order mark the file opens with, or an empty string.
     * @param string|null $encoding The encoding the file is in when it is UTF-16 or UTF-32, or null for UTF-8.
     */
    private function __construct(
        private string $mark,
        private ?string $encoding,
        public string $lineEnding,
    ) {}

    /** The layout of the file as it is on disk, read from its bytes. */
    public static function of(string $originalBytes): self
    {
        $marked = SubtitleTextNormalizer::byteOrderMarkEncoding($originalBytes);
        $encoding = $marked ?? SubtitleTextNormalizer::unmarkedUtf16Encoding($originalBytes);
        if ($encoding === 'UTF-8' || !isset(self::MARKS[(string) $encoding])) {
            $encoding = null;
        }
        $mark = match (true) {
            $marked === 'UTF-8' => self::UTF8_BOM,
            $marked !== null && $encoding !== null => self::MARKS[$encoding],
            default => '',
        };

        return new self($mark, $encoding, self::lineEnding(self::asUtf8($originalBytes)));
    }

    /**
     * The line ending most of the text's lines use, with Unix endings on a tie with them and for
     * a text with no line break.
     */
    private static function lineEnding(string $text): string
    {
        $windows = substr_count($text, "\r\n");
        $counts = [
            "\n" => substr_count($text, "\n") - $windows,
            "\r\n" => $windows,
            "\r" => substr_count($text, "\r") - $windows,
        ];
        $most = max($counts);

        return $most === 0 ? "\n" : (string) array_search($most, $counts, true);
    }

    /**
     * The file's text in UTF-8, with no byte order mark, when it is in UTF-16 or UTF-32 or opens
     * with a mark, as the readers decode it, because a line break in UTF-16 or UTF-32 is two or
     * four bytes and the bytes of other characters can hold a line feed. Any other file's bytes
     * come back as they are, since a carriage return and a line feed are one byte each in UTF-8
     * and in every legacy code page, and a byte of a legacy code page is the readers' to convert.
     */
    public static function asUtf8(string $bytes): string
    {
        if (SubtitleTextNormalizer::byteOrderMarkEncoding($bytes) !== null) {
            return SubtitleTextNormalizer::byteOrderMarkToUtf8($bytes);
        }
        $unmarked = SubtitleTextNormalizer::unmarkedUtf16Encoding($bytes);

        return $unmarked === null ? $bytes : (string) mb_convert_encoding($bytes, 'UTF-8', $unmarked);
    }

    /**
     * The UTF-8 text a task writes, given the original's line endings, and its UTF-8 byte order
     * mark when it has one. A preview shows this text.
     */
    public function applyTo(string $text): string
    {
        $text = str_starts_with($text, self::UTF8_BOM) ? substr($text, strlen(self::UTF8_BOM)) : $text;
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        if ($this->lineEnding !== "\n") {
            $text = str_replace("\n", $this->lineEnding, $text);
        }

        return $this->encoding === null ? $this->mark . $text : $text;
    }

    /**
     * The bytes a task writes for this text: {@see applyTo()}, and then in the original's own
     * encoding with its own byte order mark when it is in UTF-16 or UTF-32.
     */
    public function bytesFor(string $text): string
    {
        $text = $this->applyTo($text);

        return $this->encoding === null ? $text : $this->encoded($text);
    }

    /**
     * The bytes of UTF-8 text whose lines already end as they should, in the original's own
     * encoding with its own byte order mark.
     */
    public function encoded(string $text): string
    {
        return $this->mark . ($this->encoding === null ? $text : (string) mb_convert_encoding($text, $this->encoding, 'UTF-8'));
    }
}
