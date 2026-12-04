<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Models\LogLevel;
use App\Core\Utils\NulByteSweep;
use PHPUnit\Framework\TestCase;

/**
 * A value taken in from outside keeps everything but its texts with a NUL byte, and each one left
 * out is a refusal at Warning that says where it was.
 *
 * Mirrors: src/Core/Utils/NulByteSweep.php
 */
final class NulByteSweepTest extends TestCase
{
    public function testAValueWithNoNulByteIsAnsweredAsItWasGiven(): void
    {
        $value = ['ids' => [1, 2, 3], 'paths' => ['/media/a.mkv'], 'title' => 'A'];

        $sweep = NulByteSweep::of($value, 'A field of the request POST /ui/x');

        self::assertSame($value, $sweep->value);
        self::assertTrue($sweep->isClean());
    }

    public function testATextInAListIsLeftOutAndTheListIsNumberedAgain(): void
    {
        $sweep = NulByteSweep::of(['paths' => ['/media/a.mkv', "/media/b\0.mkv", '/media/c.mkv'], 'kind' => 'movie'], 'A field of the request POST /ui/x');

        self::assertSame(['paths' => ['/media/a.mkv', '/media/c.mkv'], 'kind' => 'movie'], $sweep->value);
        self::assertCount(1, $sweep->refusals);
        $refusal = $sweep->refusals[0];
        self::assertTrue($refusal->isFailure());
        self::assertSame(LogLevel::Warning, $refusal->getLogLevel());
        self::assertStringStartsWith('A field of the request POST /ui/x at `paths[1]`, /media/b\0.mkv, holds a NUL byte', $refusal->getMessage());
        self::assertStringNotContainsString("\0", $refusal->getMessage());
    }

    public function testATextInAMapIsLeftOutWithItsKeyAndAKeyWithTheByteWithItsValue(): void
    {
        $sweep = NulByteSweep::of(['files' => [['path' => "/m/a\0", 'size' => 3]], "na\0me" => 'x', 'keep' => 'y'], 'A value');

        self::assertSame(['files' => [['size' => 3]], 'keep' => 'y'], $sweep->value);
        self::assertCount(2, $sweep->refusals);
        self::assertStringStartsWith('A value at `files[0][path]`, /m/a\0,', $sweep->refusals[0]->getMessage());
        self::assertStringStartsWith('The name of a value, na\0me,', $sweep->refusals[1]->getMessage());
        self::assertSame(['files[0][path]', 'na\0me'], $sweep->places);
    }

    public function testATextAtTheRootIsAnsweredAsNull(): void
    {
        $sweep = NulByteSweep::of("/media/a\0b", 'The path');

        self::assertNull($sweep->value);
        self::assertStringStartsWith('The path, /media/a\0b, holds a NUL byte', $sweep->refusals[0]->getMessage());
    }

    public function testAnObjectAJsonDecodeMadeIsSweptToo(): void
    {
        $decoded = (object) ['from' => "/m/a\0", 'to' => '/m/b', 'edits' => [(object) ['name' => "x\0"]]];

        $sweep = NulByteSweep::of($decoded, 'A value');

        self::assertEquals((object) ['to' => '/m/b', 'edits' => [(object) []]], $sweep->value);
        self::assertCount(2, $sweep->refusals);
    }

    public function testNumbersAndOtherScalarsAreKept(): void
    {
        $value = [1, 2.5, true, null, "a\0"];

        self::assertSame([1, 2.5, true, null], NulByteSweep::of($value, 'A value')->value);
        self::assertSame(7, NulByteSweep::of(7, 'A value')->value);
    }
}
