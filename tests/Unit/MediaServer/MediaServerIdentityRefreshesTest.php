<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer;

use App\MediaServer\MediaServerIdentityRefresh;
use App\MediaServer\MediaServerIdentityRefreshes;
use PHPUnit\Framework\TestCase;

/** The composite runs every refresh it holds, in order, and with none it does nothing. */
final class MediaServerIdentityRefreshesTest extends TestCase
{
    public function testItRunsEveryRefreshInOrder(): void
    {
        $order = [];
        $first = $this->createMock(MediaServerIdentityRefresh::class);
        $first->expects(self::once())->method('refreshAll')->willReturnCallback(static function () use (&$order): void {
            $order[] = 'first';
        });
        $second = $this->createMock(MediaServerIdentityRefresh::class);
        $second->expects(self::once())->method('refreshAll')->willReturnCallback(static function () use (&$order): void {
            $order[] = 'second';
        });

        (new MediaServerIdentityRefreshes($first, $second))->refreshAll();

        self::assertSame(['first', 'second'], $order);
    }

    public function testWithNoRefreshItDoesNothing(): void
    {
        (new MediaServerIdentityRefreshes())->refreshAll();

        $this->addToAssertionCount(1);
    }
}
