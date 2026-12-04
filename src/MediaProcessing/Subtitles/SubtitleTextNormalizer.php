<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;

/**
 * Converts subtitle payloads to the UTF-8 and LF form required by WebVTT.
 */
final class SubtitleTextNormalizer
{
    /** @var array<string, string> Each byte order mark and the encoding it names. */
    private const array BYTE_ORDER_MARKS = [
        "\x00\x00\xFE\xFF" => 'UTF-32BE',
        "\xFF\xFE\x00\x00" => 'UTF-32LE',
        "\xEF\xBB\xBF"     => 'UTF-8',
        "\xFE\xFF"         => 'UTF-16BE',
        "\xFF\xFE"         => 'UTF-16LE',
    ];

    /** How much of a file the test for UTF-16 with no byte order mark reads. */
    private const int UTF16_SAMPLE_BYTES = 4096;

    public function __construct(
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Preserves valid UTF-8 and converts common BOM-marked or legacy subtitle encodings.
     */
    public function normalize(string $contents, string $fileName = ''): string
    {
        return $this->normalizeWithReasons($contents, $fileName)->text;
    }

    /**
     * The same conversion, naming each step that had to run.
     *
     * A caller that reports what would change needs the steps themselves. Comparing
     * the payload before and after only says that something changed. `$fileName` may name
     * the language, which picks a legacy code page when no word in the text does.
     */
    public function normalizeWithReasons(string $contents, string $fileName = ''): SubtitleNormalization
    {
        /** @var list<SubtitleChangeReason> $reasons */
        $reasons = [];

        $converted = $this->convertBomMarkedText($contents, $reasons);
        $encodingIsSure = true;
        if (!mb_check_encoding($converted, 'UTF-8')) {
            $legacy = self::legacyToUtf8($converted, $fileName);
            $this->logger->debug('Read a subtitle that is not UTF-8 as ' . $legacy->encoding . ($legacy->isSure ? '' : ', a guess'), LogCategory::forClass(self::class));
            $converted = $legacy->text;
            $encodingIsSure = $legacy->isSure;
            $reasons[] = SubtitleChangeReason::EncodingConverted;
        }

        $normalized = str_replace(["\r\n", "\r"], "\n", $converted);
        if ($normalized !== $converted) {
            $reasons[] = SubtitleChangeReason::LineEndingsNormalized;
        }

        return new SubtitleNormalization($normalized, $reasons, $encodingIsSure);
    }

    /**
     * Converts Unicode encodings whose byte-order mark provides an unambiguous source encoding.
     *
     * @param list<SubtitleChangeReason> $reasons Collects the steps that ran.
     */
    private function convertBomMarkedText(string $contents, array &$reasons): string
    {
        $encoding = self::byteOrderMarkEncoding($contents);
        if ($encoding === null) {
            $unmarked = self::unmarkedUtf16Encoding($contents);
            if ($unmarked === null) {
                return $contents;
            }
            $this->logger->debug('Converting ' . $unmarked . ' subtitle with no byte order mark to UTF-8', LogCategory::forClass(self::class));
            $reasons[] = SubtitleChangeReason::EncodingConverted;

            return mb_convert_encoding($contents, 'UTF-8', $unmarked) ?: $contents;
        }

        $reasons[] = SubtitleChangeReason::ByteOrderMarkRemoved;
        if ($encoding !== 'UTF-8') {
            $this->logger->debug('Converting BOM-marked ' . $encoding . ' subtitle to UTF-8', LogCategory::forClass(self::class));
            $reasons[] = SubtitleChangeReason::EncodingConverted;
        }

        return self::byteOrderMarkToUtf8($contents);
    }

    /** The encoding named by the byte order mark the text opens with, or null when it opens with none. */
    public static function byteOrderMarkEncoding(string $contents): ?string
    {
        $bom = self::byteOrderMark($contents);

        return $bom === null ? null : self::BYTE_ORDER_MARKS[$bom];
    }

    /**
     * The text after its byte order mark, decoded to UTF-8 from the encoding the mark names.
     *
     * Text with no mark comes back unchanged. Static and logger-free for the reason
     * {@see legacyToUtf8()} is, because SubFixer's reader converts by this rule too.
     */
    public static function byteOrderMarkToUtf8(string $contents): string
    {
        $bom = self::byteOrderMark($contents);
        if ($bom === null) {
            return $contents;
        }

        $encoding = self::BYTE_ORDER_MARKS[$bom];
        $withoutBom = substr($contents, strlen($bom));

        return $encoding === 'UTF-8' ? $withoutBom : mb_convert_encoding($withoutBom, 'UTF-8', $encoding);
    }

    /**
     * UTF-16LE or UTF-16BE for UTF-16 text that opens with no byte order mark, or null.
     *
     * A subtitle's numbers, times, and spaces are ASCII, so in UTF-16 every other byte of its
     * first few kilobytes is zero, on the odd side for little-endian and on the even side for
     * big-endian. Text in any other encoding holds no zero byte.
     */
    public static function unmarkedUtf16Encoding(string $contents): ?string
    {
        if (self::byteOrderMark($contents) !== null || strlen($contents) % 2 !== 0 || !str_contains($contents, "\x00")) {
            return null;
        }
        $sample = substr($contents, 0, self::UTF16_SAMPLE_BYTES);
        $pairs = intdiv(strlen($sample), 2);
        $evenZeros = 0;
        $oddZeros = 0;
        for ($i = 0; $i < $pairs * 2; $i += 2) {
            $evenZeros += $sample[$i] === "\x00" ? 1 : 0;
            $oddZeros += $sample[$i + 1] === "\x00" ? 1 : 0;
        }
        $encoding = match (true) {
            $oddZeros * 2 >= $pairs && $evenZeros * 10 < $pairs => 'UTF-16LE',
            $evenZeros * 2 >= $pairs && $oddZeros * 10 < $pairs => 'UTF-16BE',
            default => null,
        };

        return $encoding !== null && mb_check_encoding($contents, $encoding) ? $encoding : null;
    }

    /** The byte order mark the text opens with, or null. UTF-32LE is tried before UTF-16LE, whose mark it begins with. */
    private static function byteOrderMark(string $contents): ?string
    {
        foreach (array_keys(self::BYTE_ORDER_MARKS) as $bom) {
            if (str_starts_with($contents, $bom)) {
                return $bom;
            }
        }

        return null;
    }

    /**
     * The legacy-encoding rule itself, as a pure function: bytes that are not valid UTF-8
     * in, valid UTF-8 out, read in the code page {@see LegacyEncoding} picks.
     *
     * Static and logger-free so the app's second SubRip reader,
     * {@see \App\MediaProcessing\Subtitles\Fixing\SrtFile::parseLines()}, built by a factory
     * that wires no logger, converts by the same rule instead of growing its own.
     */
    public static function legacyToUtf8(string $contents, string $fileName = ''): LegacyText
    {
        return LegacyEncoding::decode($contents, $fileName);
    }
}
