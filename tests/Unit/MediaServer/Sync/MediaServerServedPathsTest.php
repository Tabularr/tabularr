<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Sync;

use App\MediaServer\Sync\MediaServerServedPaths;
use PHPUnit\Framework\TestCase;

final class MediaServerServedPathsTest extends TestCase
{
    /** A path holds itself and what lies under it, and never a sibling that shares its prefix. */
    public function testAPathHoldsItselfAndItsDescendantsOnly(): void
    {
        $served = MediaServerServedPaths::of(['/media/Series/TV-MAIN/', '']);

        self::assertSame(['/media/Series/TV-MAIN'], $served->paths);
        self::assertTrue($served->holds('/media/Series/TV-MAIN'));
        self::assertTrue($served->holds('/media/Series/TV-MAIN/Show/s01e01.mkv'));
        self::assertFalse($served->holds('/media/Series/TV-MAIN-4K/Show/s01e01.mkv'));
        self::assertFalse($served->holds('/media/Series'));
        self::assertFalse(MediaServerServedPaths::of([])->holds('/media/Series/TV-MAIN/x.mkv'));
    }

    /**
     * A server folder under a served path is served whole, and a broad server folder is
     * served only through the paths inside it.
     */
    public function testWithinNarrowsAServerFolderToTheServedParts(): void
    {
        $served = MediaServerServedPaths::of(['/media/Series/TV-MAIN', '/media/Series/KIDS', '/media/Videos']);

        self::assertSame(['/media/Series/TV-MAIN/Show'], $served->within('/media/Series/TV-MAIN/Show/'));
        self::assertSame(['/media/Series/TV-MAIN', '/media/Series/KIDS'], $served->within('/media/Series'));
        self::assertSame([], $served->within('/media/Music'));
    }

    public function testATitleAnswerIsRememberedForTheRun(): void
    {
        $served = MediaServerServedPaths::of(['/media']);

        self::assertNull($served->titleAnswer(7));
        $served->rememberTitle(7, false);
        self::assertFalse($served->titleAnswer(7));
        $served->rememberTitle(7, true);
        self::assertTrue($served->titleAnswer(7));
    }
}
