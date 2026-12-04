<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Library\Scanner\LiveFileSnapshot;
use App\Library\Scanner\LiveFileSnapshotBuilder;
use PHPUnit\Framework\TestCase;

final class LiveFileSnapshotTest extends TestCase
{
    public function testIsUnchangedReturnsTrueWhenPathSizeMtimeAndTitlePathAllMatch(): void
    {
        $snapshot = $this->snapshot([['/lib/Show/ep.mkv', 7, 100, 200, '/lib/Show']]);

        self::assertTrue($snapshot->isUnchanged('/lib/Show/ep.mkv', 100, 200, '/lib/Show'));
    }

    public function testIsUnchangedReturnsFalseWhenPathAbsent(): void
    {
        $snapshot = LiveFileSnapshot::empty();

        self::assertFalse($snapshot->isUnchanged('/lib/Show/ep.mkv', 100, 200, '/lib/Show'));
    }

    public function testIsUnchangedReturnsFalseOnSizeMtimeOrTitlePathMismatch(): void
    {
        $snapshot = $this->snapshot([['/lib/Show/ep.mkv', 7, 100, 200, '/lib/Show']]);

        self::assertFalse($snapshot->isUnchanged('/lib/Show/ep.mkv', 999, 200, '/lib/Show'), 'size mismatch');
        self::assertFalse($snapshot->isUnchanged('/lib/Show/ep.mkv', 100, 999, '/lib/Show'), 'mtime mismatch');
        self::assertFalse($snapshot->isUnchanged('/lib/Show/ep.mkv', 100, 200, '/lib/Other'), 'title_path mismatch');
    }

    public function testIsUnchangedReturnsFalseWhenTitlePathIsNull(): void
    {
        // Mirrors the INNER JOIN semantics of hasLiveExactPathSizeMtime(): a row
        // with a NULL media_item_id (null title_path) is never a fast-path hit,
        // even if size and mtime match.
        $snapshot = $this->snapshot([['/lib/Show/ep.mkv', 7, 100, 200, null]]);

        self::assertFalse($snapshot->isUnchanged('/lib/Show/ep.mkv', 100, 200, ''));
    }

    public function testPathToIdMapIncludesEveryRowRegardlessOfTitlePath(): void
    {
        // Both linked and unlinked (null title_path) rows must appear in the map
        // so missing-file detection still soft-deletes them when they disappear.
        $snapshot = $this->snapshot([
            ['/lib/Show/a.mkv', 1, 10, 20, '/lib/Show'],
            ['/lib/Show/b.mkv', 2, 30, 40, null],
        ]);

        self::assertSame(
            ['/lib/Show/a.mkv' => 1, '/lib/Show/b.mkv' => 2],
            $snapshot->pathToIdMap(),
        );
    }

    public function testCountAndIsEmpty(): void
    {
        self::assertTrue(LiveFileSnapshot::empty()->isEmpty());
        self::assertSame(0, LiveFileSnapshot::empty()->count());

        $snapshot = $this->snapshot([['/lib/Show/a.mkv', 1, 10, 20, '/lib/Show']]);
        self::assertFalse($snapshot->isEmpty());
        self::assertSame(1, $snapshot->count());
    }

    /**
     * Files sharing a title must resolve to the SAME pooled title path. The
     * pooling is what makes the snapshot cheap, and a mis-shared index would
     * silently hand one file another file's title.
     */
    public function testPooledTitlePathsStayPerFileCorrect(): void
    {
        $snapshot = $this->snapshot([
            ['/lib/A/1.mkv', 1, 10, 20, '/lib/A'],
            ['/lib/A/2.mkv', 2, 11, 21, '/lib/A'],
            ['/lib/B/1.mkv', 3, 12, 22, '/lib/B'],
            ['/lib/C/1.mkv', 4, 13, 23, null],
        ]);

        self::assertTrue($snapshot->isUnchanged('/lib/A/1.mkv', 10, 20, '/lib/A'));
        self::assertTrue($snapshot->isUnchanged('/lib/A/2.mkv', 11, 21, '/lib/A'));
        self::assertTrue($snapshot->isUnchanged('/lib/B/1.mkv', 12, 22, '/lib/B'));
        self::assertFalse($snapshot->isUnchanged('/lib/B/1.mkv', 12, 22, '/lib/A'), 'B must not resolve to A\'s title');
        self::assertFalse($snapshot->isUnchanged('/lib/C/1.mkv', 13, 23, ''), 'null title is never a hit');
    }

    /** Only a row with no edge hash is offered for one, and a path with no row is not. */
    public function testOnlyARowWithoutAnEdgeHashIsOfferedForOne(): void
    {
        $builder = new LiveFileSnapshotBuilder();
        $builder->add('/lib/Show/hashed.mkv', 1, 10, 20, '/lib/Show');
        $builder->add('/lib/Show/empty.mkv', 2, 10, 20, '/lib/Show', false);
        $snapshot = $builder->build();

        self::assertNull($snapshot->idWithoutEdgeHash('/lib/Show/hashed.mkv'));
        self::assertSame(2, $snapshot->idWithoutEdgeHash('/lib/Show/empty.mkv'));
        self::assertNull($snapshot->idWithoutEdgeHash('/lib/Show/absent.mkv'));
        self::assertTrue($snapshot->isUnchanged('/lib/Show/empty.mkv', 10, 20, '/lib/Show'));
    }

    public function testBuilderIgnoresBlankPaths(): void
    {
        $builder = new LiveFileSnapshotBuilder();
        $builder->add('', 9, 10, 20, '/lib/Show');

        self::assertSame(0, $builder->count());
        self::assertTrue($builder->build()->isEmpty());
    }

    /**
     * @param list<array{0: string, 1: int, 2: int, 3: int, 4: string|null}> $rows
     */
    private function snapshot(array $rows): LiveFileSnapshot
    {
        $builder = new LiveFileSnapshotBuilder();
        foreach ($rows as [$path, $id, $size, $mtime, $titlePath]) {
            $builder->add($path, $id, $size, $mtime, $titlePath);
        }

        return $builder->build();
    }
}
