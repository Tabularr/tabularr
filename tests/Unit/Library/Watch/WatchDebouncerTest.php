<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Watch;

use App\Library\Watch\WatchDebouncer;
use PHPUnit\Framework\TestCase;

final class WatchDebouncerTest extends TestCase
{
    public function testFolderIsNotDueUntilTheWindowElapses(): void
    {
        $debouncer = new WatchDebouncer(5);
        $debouncer->touch('/media/Movies/A', 1000);

        self::assertSame([], $debouncer->due(1004), 'Not due before the window elapses.');
        self::assertSame(['/media/Movies/A'], $debouncer->due(1005), 'Due exactly at the window boundary.');
    }

    public function testDueRemovesTheFolderSoItFiresOnlyOnce(): void
    {
        $debouncer = new WatchDebouncer(5);
        $debouncer->touch('/media/Movies/A', 1000);

        self::assertSame(['/media/Movies/A'], $debouncer->due(1010));
        self::assertSame([], $debouncer->due(1020), 'A fired folder is not returned again.');
    }

    public function testReTouchExtendsTheWindow(): void
    {
        $debouncer = new WatchDebouncer(5);
        $debouncer->touch('/media/Movies/A', 1000); // due at 1005
        $debouncer->touch('/media/Movies/A', 1003); // re-armed, now due at 1008

        self::assertSame([], $debouncer->due(1005), 'Original window no longer applies after re-touch.');
        self::assertSame(['/media/Movies/A'], $debouncer->due(1008));
    }

    public function testPendingUnderMatchesDescendantsAndSelf(): void
    {
        $debouncer = new WatchDebouncer(5);
        $debouncer->touch('/media/Movies/A', 1000);
        $debouncer->touch('/media/Movies/B', 1000);
        $debouncer->touch('/media/Series/C', 1000);

        $under = $debouncer->pendingUnder('/media/Movies');
        sort($under);
        self::assertSame(['/media/Movies/A', '/media/Movies/B'], $under);
    }

    public function testForgetDropsFoldersWithoutFiring(): void
    {
        $debouncer = new WatchDebouncer(5);
        $debouncer->touch('/media/Movies/A', 1000);
        $debouncer->touch('/media/Movies/B', 1000);

        $debouncer->forget(['/media/Movies/A', '/media/Movies/B']);
        self::assertSame(0, count($debouncer->pendingUnder('/media')));
        self::assertSame([], $debouncer->due(2000));
    }

    public function testSetDebounceSecondsAppliesToSubsequentTouchesOnly(): void
    {
        $debouncer = new WatchDebouncer(5);
        $debouncer->touch('/media/Movies/A', 1000); // due at 1005
        $debouncer->setDebounceSeconds(10);
        $debouncer->touch('/media/Movies/B', 1000); // due at 1010

        self::assertSame(['/media/Movies/A'], $debouncer->due(1005));
        self::assertSame([], $debouncer->due(1009));
        self::assertSame(['/media/Movies/B'], $debouncer->due(1010));
    }
    /** The minimum quiet window lasts one second for zero and negative inputs. */
    public function testNonpositiveDebounceValuesUseAOneSecondWindow(): void
    {
        foreach ([-2, 0, 1] as $seconds) {
            $debouncer = new WatchDebouncer(9);
            $debouncer->setDebounceSeconds($seconds);
            $debouncer->touch('/media/Title', 100);

            self::assertSame([], $debouncer->due(100));
            self::assertSame(['/media/Title'], $debouncer->due(101));
        }
    }

    /** Pending folders follow directory boundaries and survive selective removal. */
    public function testPendingUnderIncludesTheRootAndExcludesSiblingPrefixes(): void
    {
        $debouncer = new WatchDebouncer(5);
        foreach (['/media/Movies', '/media/Movies/Title', '/media/Movies-old/Title'] as $folder) {
            $debouncer->touch($folder, 100);
        }

        self::assertSame(['/media/Movies', '/media/Movies/Title'], $debouncer->pendingUnder('/media/Movies'));
        $debouncer->forget(['/media/Movies/Title']);
        self::assertSame(['/media/Movies', '/media/Movies-old/Title'], $debouncer->due(105));
    }
}
