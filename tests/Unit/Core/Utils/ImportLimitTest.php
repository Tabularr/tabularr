<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Utils\ImportLimit;
use PHPUnit\Framework\TestCase;

/** Covers {@see ImportLimit}: the size every Import from File refuses past, and how a text is measured. */
final class ImportLimitTest extends TestCase
{
    public function testATextAtTheLimitIsTakenAndOnePastItIsRefusedByItsSize(): void
    {
        self::assertNull(ImportLimit::refusal(ImportLimit::MOST_BYTES, 'preset'));
        // The limit is written to the same two decimals as the size, so a text one byte past it
        // does not read as the same size as the limit.
        self::assertSame('The preset is 2.00 MB, and a preset takes at most 2.00 MB.', ImportLimit::refusal(ImportLimit::MOST_BYTES + 1, 'preset'));
        self::assertSame('The tracks preset is 25.32 MB, and a tracks preset takes at most 2.00 MB.', ImportLimit::refusal((int) (25.32 * 1024 * 1024), 'tracks preset'));
    }

    /** A form sends each line end as CRLF, so a text is measured with LF line ends, and a lone CR or LF counts as one byte. */
    public function testATextIsMeasuredWithLfLineEnds(): void
    {
        self::assertSame(5, ImportLimit::bytesOf("a\nb\nc"));
        self::assertSame(5, ImportLimit::bytesOf("a\r\nb\r\nc"));
        self::assertSame(5, ImportLimit::bytesOf("a\rb\nc"));
        self::assertSame(5, ImportLimit::bytesOf('é…'), 'Bytes, not characters.');
    }
}
