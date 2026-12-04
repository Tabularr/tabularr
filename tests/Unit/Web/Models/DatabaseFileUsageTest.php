<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Models;

use App\Web\Models\DatabaseFileUsage;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Checks disk usage with disposable byte files instead of a live database. */
final class DatabaseFileUsageTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testMissingFileHasNoMeasurementAndNoReclaimableBytes(): void
    {
        $path = $this->createTemporaryDirectory('usage') . '/absent.db';
        $usage = DatabaseFileUsage::measure('Fake database', $path, 8);

        self::assertSame('Fake database', $usage->label);
        self::assertSame($path, $usage->path);
        self::assertFalse($usage->exists);
        self::assertSame(0, $usage->bytes);
        self::assertSame(0, $usage->walBytes);
        self::assertNull($usage->reclaimableBytes);
        self::assertSame(0, $usage->totalBytes());
    }

    public function testWalContributesToTotalAndReclaimableSpaceDoesNot(): void
    {
        $path = $this->createTemporaryDirectory('usage') . '/fake.db';
        file_put_contents($path, '1234567890');
        file_put_contents($path . '-wal', '1234');
        file_put_contents($path . '-shm', 'ignored');
        $usage = DatabaseFileUsage::measure('Fake database', $path, 3);

        self::assertTrue($usage->exists);
        self::assertSame(10, $usage->bytes);
        self::assertSame(4, $usage->walBytes);
        self::assertSame(3, $usage->reclaimableBytes);
        self::assertSame(14, $usage->totalBytes());
    }

    public function testPresentEmptyFileHasZeroWalAndAnUnknownReclaimableSize(): void
    {
        $path = $this->createTemporaryFile('usage', 'empty.db');
        $usage = DatabaseFileUsage::measure('Fake database', $path);

        self::assertTrue($usage->exists);
        self::assertSame(0, $usage->bytes);
        self::assertSame(0, $usage->walBytes);
        self::assertNull($usage->reclaimableBytes);
        self::assertSame(0, $usage->totalBytes());
    }
}
