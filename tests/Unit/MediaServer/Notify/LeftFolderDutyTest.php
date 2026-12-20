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

/** The background runner asks about one left folder a pass, and about none while no read saw a file there. */
final class LeftFolderDutyTest extends TestCase
{
    public function testAPassAsksAboutTheFirstFolderAReadSaw(): void
    {
        $clock = new SettableMonotonicClock();
        $listed = [];
        $left = self::createStub(MediaServerLeftFolderRepository::class);
        $left->method('listed')->willReturnCallback(static function () use (&$listed): Result {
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
}
