<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Http;

use App\Web\Http\Request;
use PHPUnit\Framework\TestCase;

/**
 * A text from a request that holds a NUL byte reads as not sent, because PHP 8.6's stat calls
 * throw a ValueError for such a path where PHP 8.5 returns false, and no field of a form, a
 * query, or a route holds one honestly. A route or a task that reads a path therefore refuses
 * it as a missing path on both versions, before it reaches `is_file()` or `is_dir()`.
 */
final class RequestNulByteTest extends TestCase
{
    public function testAStringWithANulByteReadsAsNotSentFromEveryPlace(): void
    {
        $path = "/media/tv\0/../secret";
        $request = new Request('POST', '/x', ['folder' => $path], [], ['target' => $path], ['name' => $path]);

        self::assertSame('', $request->getStringQuery('folder'));
        self::assertSame('fallback', $request->getStringQuery('folder', 'fallback'));
        self::assertNull($request->getStringQueryOrNull('folder'));
        self::assertSame('', $request->getStringInput('target'));
        self::assertNull($request->getStringInputOrNull('target'));
        self::assertSame('', $request->getStringRoute('name'));
        self::assertSame('', $request->getStringInput('folder'));
    }

    public function testAStringWithoutANulByteReadsAsSent(): void
    {
        $request = new Request('POST', '/x', ['folder' => '/media/tv'], [], ['target' => 'Show (2020) '], ['name' => 'a']);

        self::assertSame('/media/tv', $request->getStringQuery('folder'));
        self::assertSame('Show (2020) ', $request->getStringInput('target'));
        self::assertSame('a', $request->getStringRoute('name'));
    }
}
