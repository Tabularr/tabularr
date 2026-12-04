<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Utils\GzipText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Holds that a gzip text is unpacked only when it is one whole member, and never past the most bytes given.
 */
final class GzipTextTest extends TestCase
{
    public function testAWholeTextIsUnpackedUpToTheMostBytesAndNotPastThem(): void
    {
        $text = str_repeat('Tabularr ', 1_000);
        $packed = (string) gzencode($text);

        self::assertSame($text, GzipText::inflate($packed, strlen($text), $isTooLarge));
        self::assertFalse($isTooLarge);
        self::assertNull(GzipText::inflate($packed, strlen($text) - 1, $isTooLarge));
        self::assertTrue($isTooLarge);
        self::assertSame('', GzipText::inflate((string) gzencode(''), 0));
    }

    /** Random texts of every size against PHP's own unpacking, which has no limit. */
    public function testItUnpacksWhatGzdecodeUnpacks(): void
    {
        mt_srand(20_261_127);
        for ($i = 0; $i < 300; $i++) {
            $text = $i % 3 === 0 ? random_bytes(mt_rand(1, 20_000)) : str_repeat(chr(mt_rand(32, 126)), mt_rand(0, 200_000));
            $packed = (string) gzencode($text, mt_rand(1, 9));

            self::assertSame(gzdecode($packed), GzipText::inflate($packed, 200_000), 'Text ' . $i);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function notOneWholeMember(): iterable
    {
        $packed = (string) gzencode(str_repeat('a', 50_000));
        yield 'nothing' => [''];
        yield 'not gzip' => ['{"version": 1}'];
        yield 'deflate without the gzip wrapper' => [(string) gzcompress('{"version": 1}')];
        yield 'cut short' => [substr($packed, 0, -1)];
        yield 'cut in half' => [substr($packed, 0, intdiv(strlen($packed), 2))];
        yield 'a wrong length in its trailer' => [substr($packed, 0, -4) . pack('V', 49_999)];
        yield 'a wrong check in its trailer' => [substr($packed, 0, -8) . pack('V', 0) . substr($packed, -4)];
        yield 'bytes after its end' => [$packed . "\0"];
        yield 'two members' => [$packed . $packed];
    }

    #[DataProvider('notOneWholeMember')]
    public function testATextThatIsNotOneWholeMemberIsNotUnpacked(string $packed): void
    {
        self::assertNull(GzipText::inflate($packed, 1_000_000, $isTooLarge));
        self::assertFalse($isTooLarge);
    }

    /** A few kilobytes that unpack to 256 MiB stop at the limit, with memory for the limit and one step. */
    public function testAPackedTextThatUnpacksToGigabytesStopsAtTheLimit(): void
    {
        $context = deflate_init(ZLIB_ENCODING_GZIP, ['level' => 9]);
        self::assertNotFalse($context);
        $packed = '';
        $megabyte = str_repeat("\0", 1_048_576);
        for ($i = 0; $i < 256; $i++) {
            $packed .= (string) deflate_add($context, $megabyte, ZLIB_NO_FLUSH);
        }
        $packed .= (string) deflate_add($context, '', ZLIB_FINISH);
        unset($megabyte);
        memory_reset_peak_usage();
        $before = memory_get_usage();

        self::assertNull(GzipText::inflate($packed, 8_388_608, $isTooLarge));
        self::assertTrue($isTooLarge);
        self::assertLessThan(3 * 8_388_608, memory_get_peak_usage() - $before);
    }
}
