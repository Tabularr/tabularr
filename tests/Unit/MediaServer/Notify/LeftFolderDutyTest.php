<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Notify;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaServer\Notify\LeftFolderDuty;
use App\MediaServer\Notify\MediaServerNotifier;
use App\MediaServer\Repositories\MediaServerLeftFolderRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;

/** The background runner asks about the left folders that are due until it sent one library scan, and about none while none is due. */
final class LeftFolderDutyTest extends TestCase
{
    public function testAPassEndsWithTheFirstLibraryScanItSent(): void
    {
        $clock = new SettableMonotonicClock();
        $listed = [];
        $left = self::createStub(MediaServerLeftFolderRepository::class);
        $left->method('due')->willReturnCallback(static function () use (&$listed): Result {
            return Result::successWithArray($listed);
        });
        $asked = [];
        $notifier = self::createStub(MediaServerNotifier::class);
        $notifier->method('dropLeftFolder')->willReturnCallback(static function (string ...$ask) use (&$asked): bool {
            $asked[] = $ask;

            return true;
        });
        $handler = new ResultHandler(self::createStub(LoggerInterface::class));
        $duty = new LeftFolderDuty($left, $notifier, $clock, $handler);

        self::assertSame(['left-title-folders', 0], [$duty->name(), $duty->secondsUntilNextTick()]);
        self::assertTrue($duty->tick()->isNoOp());
        $listed = [['connection' => 'plex', 'from' => '/tv/Old', 'to' => '/tv/New'], ['connection' => 'plex', 'from' => '/tv/One', 'to' => '/tv/Two']];
        $duty->tick()->log($handler, __METHOD__);
        self::assertSame([], $asked, 'The next pass is a minute away.');
        $clock->advance(60);
        self::assertTrue($duty->tick()->isSuccess());
        self::assertSame([['plex', '/tv/Old', '/tv/New']], $asked);
        $duty->shutdown();
    }

    /** A folder that needs no library scan leaves room for the next one, for at most a second of asking. */
    public function testAPassGoesOnWhileNoLibraryScanIsSentAndASecondHasNotGoneBy(): void
    {
        $clock = new SettableMonotonicClock();
        $left = self::createStub(MediaServerLeftFolderRepository::class);
        $left->method('due')->willReturn(Result::successWithArray(array_map(static fn(int $n): array => ['connection' => 'plex', 'from' => '/tv/Old ' . $n, 'to' => '/tv/New ' . $n], range(1, 9))));
        $asked = 0;
        $notifier = self::createStub(MediaServerNotifier::class);
        $notifier->method('dropLeftFolder')->willReturnCallback(static function () use (&$asked, $clock): bool {
            $asked++;
            $clock->advance(0.25);

            return false;
        });
        $duty = new LeftFolderDuty($left, $notifier, $clock, new ResultHandler(self::createStub(LoggerInterface::class)));

        self::assertTrue($duty->tick()->isSuccess());
        self::assertSame(4, $asked);
    }
}
