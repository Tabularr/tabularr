<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\Support;

use App\Tasks\Execution\Support\ConnectionUpdateLines;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/** The card's lines while a run asks the connections, one for one title and one for many. */
#[CoversClass(ConnectionUpdateLines::class)]
final class ConnectionUpdateLinesTest extends TestCase
{
    public function testEachLineSaysWhatTheRunDoes(): void
    {
        self::assertSame('Asking connections to rescan Show (2020)…', ConnectionUpdateLines::started('/media/TV/Show (2020)'));
        self::assertSame('Waiting for Plex to list 1 moved title at its new folder before it refreshes it.', ConnectionUpdateLines::waits(1, 'Plex'));
        self::assertSame('Waiting for Plex to list 1,200 moved titles at their new folders before it refreshes them.', ConnectionUpdateLines::waits(1200, 'Plex'));
        self::assertSame('Connections asked.', ConnectionUpdateLines::finished());
    }
}
