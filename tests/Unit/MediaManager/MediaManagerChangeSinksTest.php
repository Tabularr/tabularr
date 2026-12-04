<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager;

use App\MediaManager\MediaManagerChangeSink;
use App\MediaManager\MediaManagerChangeSinks;
use App\MediaManager\TitleMoveWatch;
use PHPUnit\Framework\TestCase;

/** Every sink hears every change, with the arguments it was given, in module order. */
final class MediaManagerChangeSinksTest extends TestCase
{
    public function testEverySinkHearsEachChangeInOrder(): void
    {
        $heard = [];
        $sinks = new MediaManagerChangeSinks($this->recorder('first', $heard), $this->recorder('second', $heard));
        $changes = [['kind' => 'folder', 'oldPath' => '/a', 'newPath' => '/b']];

        $sinks->afterMoveOrRename($changes, false);
        $sinks->afterCopy(['/copy']);
        $sinks->afterInPlaceChange(['/edit']);
        $sinks->afterDelete(['/gone']);

        self::assertSame([
            ['first', 'afterMoveOrRename', [$changes, false, null]],
            ['second', 'afterMoveOrRename', [$changes, false, null]],
            ['first', 'afterCopy', [['/copy']]],
            ['second', 'afterCopy', [['/copy']]],
            ['first', 'afterInPlaceChange', [['/edit']]],
            ['second', 'afterInPlaceChange', [['/edit']]],
            ['first', 'afterDelete', [['/gone']]],
            ['second', 'afterDelete', [['/gone']]],
        ], $heard);
    }

    public function testTheWatchesOfEverySinkBecomeOne(): void
    {
        $first = self::createStub(MediaManagerChangeSink::class);
        $first->method('beforeTitleFolderMove')->willReturn(new TitleMoveWatch([1 => 40]));
        $second = self::createStub(MediaManagerChangeSink::class);
        $second->method('beforeTitleFolderMove')->willReturn(new TitleMoveWatch([2 => 7]));

        $watch = (new MediaManagerChangeSinks($first, $second))->beforeTitleFolderMove(['/title'], true);

        self::assertSame([1 => 40, 2 => 7], $watch->sinceCommandIds);
        self::assertSame(7, $watch->sinceCommandId(2));
        self::assertNull($watch->sinceCommandId(9));
    }

    /** @param list<array{string, string, list<mixed>}> $heard */
    private function recorder(string $name, array &$heard): MediaManagerChangeSink
    {
        $sink = self::createStub(MediaManagerChangeSink::class);
        foreach (['afterMoveOrRename', 'afterCopy', 'afterInPlaceChange', 'afterDelete'] as $method) {
            $sink->method($method)->willReturnCallback(static function (mixed ...$arguments) use ($name, $method, &$heard): void {
                $heard[] = [$name, $method, $arguments];
            });
        }

        return $sink;
    }
}
