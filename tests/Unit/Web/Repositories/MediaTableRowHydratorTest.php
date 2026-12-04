<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Repositories;

use App\Web\Repositories\MediaTableRowHydrator;
use PHPUnit\Framework\TestCase;

/**
 * Row hydration, which never touches the disk. Check Files on Disk asks later, through
 * {@see \App\Web\Services\MediaDiskCheck}, which `MediaDiskCheckTest` covers.
 */
final class MediaTableRowHydratorTest extends TestCase
{
    /** @return array<string, mixed> */
    private function rowFor(int $id, string $filePath): array
    {
        return [
            'id'         => $id,
            'filename'   => basename($filePath),
            'file_path'  => $filePath,
            'file_mtime' => 123,
            'file_size'  => 456,
        ];
    }

    /**
     * A file the disk lacks hydrates as present and unchanged, because a block of rows never
     * waits on a share.
     */
    public function testAMissingFileHydratesAsPresentAndUnchanged(): void
    {
        $rows = (new MediaTableRowHydrator())->hydrateRows([$this->rowFor(1, '//no-such-host/media/gone.mkv')]);

        self::assertTrue($rows[0]->exists);
        self::assertFalse($rows[0]->stale);
    }

    /** Rows keep their order and their fields. */
    public function testRowsKeepTheirOrderAndFields(): void
    {
        $rows = (new MediaTableRowHydrator())->hydrateRows([$this->rowFor(2, '/media/b.mkv'), $this->rowFor(1, '/media/a.mkv')]);

        self::assertSame([2, 1], array_map(static fn($row): int => $row->id, $rows));
        self::assertSame('/media/b.mkv', $rows[0]->filePath);
        self::assertSame(456, $rows[0]->fileSize);
    }

    /** A single row hydrates the same way. */
    public function testHydrateOneHydratesAsPresentAndUnchanged(): void
    {
        $row = (new MediaTableRowHydrator())->hydrateOne($this->rowFor(3, '//no-such-host/media/gone.mkv'));

        self::assertSame(3, $row->id);
        self::assertTrue($row->exists);
        self::assertFalse($row->stale);
    }
}
