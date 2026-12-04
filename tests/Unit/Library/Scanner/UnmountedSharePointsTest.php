<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Core\Files\ConfiguredMounts;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Scanner\UnmountedSharePoints;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * An unmounted fstab mount point counts as storage that went away only while its indexed files
 * are not on disk.
 */
final class UnmountedSharePointsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string POINT = '/srv/never-a-real-folder';

    /**
     * Points for a sample of `$sample`, of which `$present` are on disk.
     *
     * @param list<string> $sample
     * @param list<string> $present
     * @param Result<list<string>>|null $read
     * @return list<string>
     */
    private function pointsFor(array $sample, array $present, ?LoggerInterface $logger = null, ?Result $read = null): array
    {
        $fstab = $this->createTemporaryFile('fstab', 'fstab');
        file_put_contents($fstab, '//nas/share ' . self::POINT . " cifs noauto 0 0\n");
        $table = $this->createTemporaryFile('mounts', 'mounts');
        file_put_contents($table, "/dev/sda1 / ext4 rw 0 0\n");
        $repository = self::createStub(MediaFileScopeRepository::class);
        $repository->method('spreadLiveFilePathsUnderPath')->willReturn($read ?? Result::successWithArray($sample));

        return UnmountedSharePoints::withoutTheirFiles(
            // No unit folders, because Debian's nfs-common ships a .mount unit for /proc/fs/nfsd.
            (new ConfiguredMounts($fstab, $table, [], []))->unmountedPoints(),
            $repository,
            $logger ?? self::createStub(LoggerInterface::class),
            static fn(string $path): bool => in_array($path, $present, true),
        );
    }

    public function testAPointWhoseIndexedFilesAreAbsentIsUnmounted(): void
    {
        self::assertSame([self::POINT], $this->pointsFor(['/srv/never-a-real-folder/a.mkv', '/srv/never-a-real-folder/b.mkv'], []));
    }

    /** A stale or `noauto` line over a folder used directly holds its files. */
    public function testAPointHoldingThreeQuartersOfItsIndexedFilesIsNotUnmounted(): void
    {
        $sample = ['/srv/never-a-real-folder/a.mkv', '/srv/never-a-real-folder/b.mkv', '/srv/never-a-real-folder/c.mkv', '/srv/never-a-real-folder/d.mkv'];

        self::assertSame([], $this->pointsFor($sample, array_slice($sample, 0, 3)));
    }

    /** Files written back under old names while the share is away keep the point, up to two thirds of them. */
    public function testAPointHoldingTwoThirdsOfItsIndexedFilesIsUnmounted(): void
    {
        $sample = ['/srv/never-a-real-folder/a.mkv', '/srv/never-a-real-folder/b.mkv', '/srv/never-a-real-folder/c.mkv'];

        self::assertSame([self::POINT], $this->pointsFor($sample, array_slice($sample, 0, 2)));
    }

    /** With nothing indexed there, nothing says the folder is the share, so it stays refused. */
    public function testAPointWithNothingIndexedIsUnmounted(): void
    {
        self::assertSame([self::POINT], $this->pointsFor([], []));
    }

    /** A failed read keeps the point, which keeps its rows, and says so. */
    public function testAFailedReadKeepsThePointAndLogsIt(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(self::stringContains(self::POINT));

        self::assertSame([self::POINT], $this->pointsFor([], [], $logger, Result::databaseFailure('locked')));
    }
}
