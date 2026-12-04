<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Process\ToolCrash;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ToolCrashTest extends TestCase
{
    /** @return iterable<string, array{bool, ?int, ?int, bool}> */
    public static function ends(): iterable
    {
        yield 'an abort' => [true, 6, -1, false];
        yield 'a segmentation fault' => [true, 11, -1, false];
        yield 'a kill' => [false, 9, -1, false];
        yield 'a request to end' => [false, 15, -1, false];
        yield 'an exit code of its own' => [false, null, 1, false];
        yield 'a high exit code off Windows' => [false, null, 0xC0000005, false];
        yield 'an access violation' => [true, null, 0xC0000005, true];
        yield 'an access violation as PHP may give it' => [true, null, 0xC0000005 - 0x100000000, true];
        yield 'a heap corruption' => [true, null, 0xC0000374, true];
        yield 'a logoff' => [false, null, 0xC0000142, true];
        yield 'a read error on a page of the file' => [false, null, 0xC0000006, true];
        yield 'memory the machine ran out of' => [false, null, 0xC000012D, true];
        yield 'Ctrl+C' => [false, null, 0xC000013A, true];
        yield 'an ordinary failure' => [false, null, 1, true];
        yield 'no exit code' => [false, null, null, true];
    }

    #[DataProvider('ends')]
    public function testOnlyAFaultOfItsOwnIsACrash(bool $crash, ?int $signal, ?int $exitCode, bool $windows): void
    {
        self::assertSame($crash, ToolCrash::is($signal, $exitCode, $windows));
    }
}
