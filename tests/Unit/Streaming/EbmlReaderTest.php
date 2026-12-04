<?php

declare(strict_types=1);

namespace Tests\Unit\Streaming;

use App\Streaming\EbmlReader;
use PHPUnit\Framework\TestCase;
use Tests\Support\Streaming\MatroskaFixture;

/**
 * EbmlReader's bounded integers and in-place child walk.
 */
final class EbmlReaderTest extends TestCase
{
    public function testABoundedIntIsTheValueUpToTheLimit(): void
    {
        self::assertSame(1000, EbmlReader::boundedInt("\x03\xE8", 1000));
        self::assertSame(0, EbmlReader::boundedInt('', 1000));
    }

    public function testABoundedIntPastTheLimitIsNull(): void
    {
        self::assertNull(EbmlReader::boundedInt("\x03\xE9", 1000));
    }

    /** Eight bytes from 2^63 up wrap negative in unsignedInt(), and nine are never a value. */
    public function testABoundedIntPastPhpsLargestIntegerIsNull(): void
    {
        self::assertLessThan(0, EbmlReader::unsignedInt("\x80\x00\x00\x00\x00\x00\x00\x00"));
        self::assertNull(EbmlReader::boundedInt("\x80\x00\x00\x00\x00\x00\x00\x00", PHP_INT_MAX));
        self::assertNull(EbmlReader::boundedInt("\x00\x00\x00\x00\x00\x00\x00\x00\x01", PHP_INT_MAX));
        self::assertSame(PHP_INT_MAX, EbmlReader::boundedInt("\x7F\xFF\xFF\xFF\xFF\xFF\xFF\xFF", PHP_INT_MAX));
    }

    public function testChildrenHandOverEachChildsIdAndPayload(): void
    {
        $payload = MatroskaFixture::unsigned(0xB3, 7) . MatroskaFixture::element(0xB7, 'abc');

        self::assertSame(
            [['id' => 0xB3, 'data' => "\x07"], ['id' => 0xB7, 'data' => 'abc']],
            iterator_to_array(EbmlReader::children($payload), false),
        );
    }

    /** Two million two-byte children fit in 4 MB and took more memory than a request has as a list. */
    public function testAnElementOfCountlessChildrenIsReadToALimit(): void
    {
        $before = memory_get_usage();
        $seen = 0;
        foreach (EbmlReader::children(str_repeat("\xEC\x80", 2_000_000)) as $child) {
            $seen++;
        }

        self::assertSame(10000, $seen);
        self::assertLessThan(16_000_000, memory_get_usage() - $before);
    }

    public function testChildSpansNameEachChildsIdPayloadAndSize(): void
    {
        $buffer = 'xx' . MatroskaFixture::unsigned(0xB3, 7) . MatroskaFixture::element(0xB7, 'abc');

        $spans = iterator_to_array(EbmlReader::childSpans($buffer, 2, strlen($buffer)), false);

        self::assertSame([['id' => 0xB3, 'start' => 4, 'size' => 1], ['id' => 0xB7, 'start' => 7, 'size' => 3]], $spans);
        self::assertSame('abc', substr($buffer, 7, 3));
    }

    public function testChildSpansStopAtAChildThatRunsPastTheRange(): void
    {
        $buffer = MatroskaFixture::unsigned(0xB3, 7) . MatroskaFixture::element(0xB7, 'abc');

        self::assertCount(1, iterator_to_array(EbmlReader::childSpans($buffer, 0, strlen($buffer) - 1), false));
    }

    public function testChildSpansStopAtAnUnknownSize(): void
    {
        self::assertSame([], iterator_to_array(EbmlReader::childSpans("\xB3\xFF\x01", 0, 3), false));
    }
}
