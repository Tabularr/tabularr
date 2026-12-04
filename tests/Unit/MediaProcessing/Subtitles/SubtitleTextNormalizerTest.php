<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles;

use App\Core\Logging\LoggerInterface;
use App\MediaProcessing\Subtitles\SubtitleChangeReason;
use App\MediaProcessing\Subtitles\SubtitleTextNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SubtitleTextNormalizerTest extends TestCase
{
    private SubtitleTextNormalizer $normalizer;

    protected function setUp(): void
    {
        $this->normalizer = new SubtitleTextNormalizer(self::createStub(LoggerInterface::class));
    }

    public function testPreservesValidUtf8Text(): void
    {
        $contents = "WEBVTT\n\n00:01.000 --> 00:02.000\nZażółć gęślą jaźń — Καλημέρα\n";

        self::assertSame($contents, $this->normalizer->normalize($contents));
    }

    public function testConvertsWindows1252TextToUtf8(): void
    {
        $contents = "It\x92s a caf\xE9 \x97 na\xEFve";

        $normalized = $this->normalizer->normalize($contents);

        self::assertTrue(mb_check_encoding($normalized, 'UTF-8'));
        self::assertSame('It’s a café — naïve', $normalized);
    }

    public function testConvertsBomMarkedUtf16LittleEndianTextToUtf8(): void
    {
        $utf8 = "WEBVTT\r\n\r\n00:01.000 --> 00:02.000\r\nRésumé\r\n";
        $contents = "\xFF\xFE" . mb_convert_encoding($utf8, 'UTF-16LE', 'UTF-8');

        $normalized = $this->normalizer->normalize($contents);

        self::assertSame("WEBVTT\n\n00:01.000 --> 00:02.000\nRésumé\n", $normalized);
    }

    /**
     * Every byte-order mark in the table, one per row. `ArrayItemRemoval` takes one out at
     * a time, and a BOM that is no longer recognized is not merely left in place: its bytes
     * are not valid UTF-8, so the file falls through to the legacy CP1252 path and every
     * character in it is rewritten.
     *
     * @param non-empty-string $encoding
     */
    #[DataProvider('bomProvider')]
    public function testEveryByteOrderMarkIsRecognizedAndStripped(string $bom, string $encoding): void
    {
        $text = "Hello\n";
        $encoded = $encoding === 'UTF-8' ? $text : mb_convert_encoding($text, $encoding, 'UTF-8');

        self::assertSame($text, $this->normalizer->normalize($bom . $encoded), $encoding);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function bomProvider(): array
    {
        return [
            'UTF-32BE' => ["\x00\x00\xFE\xFF", 'UTF-32BE'],
            'UTF-32LE' => ["\xFF\xFE\x00\x00", 'UTF-32LE'],
            'UTF-8'    => ["\xEF\xBB\xBF", 'UTF-8'],
            'UTF-16BE' => ["\xFE\xFF", 'UTF-16BE'],
            'UTF-16LE' => ["\xFF\xFE", 'UTF-16LE'],
        ];
    }

    /**
     * The static pair SubFixer's reader uses names and decodes each mark as the instance does.
     *
     * @param non-empty-string $encoding
     */
    #[DataProvider('bomProvider')]
    public function testTheStaticByteOrderMarkRuleNamesAndDecodesEveryMark(string $bom, string $encoding): void
    {
        $text = "Grüße ♪\n";
        $encoded = $encoding === 'UTF-8' ? $text : mb_convert_encoding($text, $encoding, 'UTF-8');

        self::assertSame($encoding, SubtitleTextNormalizer::byteOrderMarkEncoding($bom . $encoded));
        self::assertSame($text, SubtitleTextNormalizer::byteOrderMarkToUtf8($bom . $encoded));
    }

    public function testTextWithNoByteOrderMarkHasNoEncodingAndComesBackUnchanged(): void
    {
        $cp1252 = "caf\xE9\n";

        self::assertNull(SubtitleTextNormalizer::byteOrderMarkEncoding($cp1252));
        self::assertSame($cp1252, SubtitleTextNormalizer::byteOrderMarkToUtf8($cp1252));
    }

    /**
     * The UTF-8 BOM returns the stripped text immediately. There is nothing to convert,
     * and dropping that early return hands the bytes to `mb_convert_encoding(…, 'UTF-8',
     * 'UTF-8')`, which is not the same thing for text that is already valid.
     */
    public function testAUtf8BomIsStrippedWithoutReEncoding(): void
    {
        $text = "Grüße ♪\n";

        self::assertSame($text, $this->normalizer->normalize("\xEF\xBB\xBF" . $text));
    }

    /** Line endings are normalized last, after any encoding conversion. */
    public function testLineEndingsAreNormalizedAfterDecoding(): void
    {
        $crlf = mb_convert_encoding("a\r\nb\rc\n", 'UTF-16LE', 'UTF-8');

        self::assertSame("a\nb\nc\n", $this->normalizer->normalize("\xFF\xFE" . $crlf));
    }

    /**
     * The reason list is the ledger every caller downstream reads, so it is asserted by
     * value rather than through `isModified()`. A dry run prints these reasons to the
     * user, and the trim and clean gates decide on which of them are present.
     *
     * @param list<SubtitleChangeReason> $expected
     */
    #[DataProvider('reasonProvider')]
    public function testNormalizeWithReasonsNamesEveryStepThatRan(string $contents, array $expected): void
    {
        self::assertSame($expected, $this->normalizer->normalizeWithReasons($contents)->reasons);
    }

    /** @return array<string, array{0: string, 1: list<SubtitleChangeReason>}> */
    public static function reasonProvider(): array
    {
        return [
            'UTF-8 BOM' => [
                "\xEF\xBB\xBFHello\n",
                [SubtitleChangeReason::ByteOrderMarkRemoved],
            ],
            'UTF-16LE BOM' => [
                "\xFF\xFE" . mb_convert_encoding("Hello\n", 'UTF-16LE', 'UTF-8'),
                [SubtitleChangeReason::ByteOrderMarkRemoved, SubtitleChangeReason::EncodingConverted],
            ],
            'Windows-1252' => [
                "caf\xE9 na\xEFve\n",
                [SubtitleChangeReason::EncodingConverted],
            ],
            'CRLF' => [
                "Hello\r\nthere\r\n",
                [SubtitleChangeReason::LineEndingsNormalized],
            ],
            'clean UTF-8 with LF' => [
                "Hello\nthere\n",
                [],
            ],
        ];
    }

    /**
     * The order is the order the steps ran in, because that is the order a dry run prints
     * them. The byte order mark comes off first and the line endings are fixed last.
     */
    public function testAByteOrderMarkAndCrlfAreReportedInTheOrderTheyWereFixed(): void
    {
        $normalization = $this->normalizer->normalizeWithReasons("\xEF\xBB\xBFHello\r\nthere\r\n");

        self::assertSame(
            [SubtitleChangeReason::ByteOrderMarkRemoved, SubtitleChangeReason::LineEndingsNormalized],
            $normalization->reasons,
        );
        self::assertSame("Hello\nthere\n", $normalization->text);
    }

    /** @return iterable<string, array{non-empty-string}> */
    public static function utf16Provider(): iterable
    {
        yield 'little-endian' => ['UTF-16LE'];
        yield 'big-endian' => ['UTF-16BE'];
    }

    /** @param non-empty-string $encoding */
    #[DataProvider('utf16Provider')]
    public function testUtf16WithNoByteOrderMarkIsReadAsUtf16(string $encoding): void
    {
        $text = "1\n00:00:01,000 --> 00:00:02,000\nПривет, как дела? 你好\n\n";

        $normalization = $this->normalizer->normalizeWithReasons(mb_convert_encoding($text, $encoding, 'UTF-8'));

        self::assertSame($text, $normalization->text);
        self::assertSame([SubtitleChangeReason::EncodingConverted], $normalization->reasons);
        self::assertTrue($normalization->encodingIsSure);
    }

    public function testTextWithAZeroByteThatIsNotUtf16IsNotReadAsUtf16(): void
    {
        self::assertNull(SubtitleTextNormalizer::unmarkedUtf16Encoding("1\n00:00:01,000 --> 00:00:02,000\nHi\x00\n"));
        self::assertNull(SubtitleTextNormalizer::unmarkedUtf16Encoding("Hello there\n"));
    }
}
