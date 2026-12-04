<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\PrivateDataFile;
use App\Core\Platform\HostPlatform;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A database, its WAL and shared-memory files and a backup are 0600 on POSIX and untouched on
 * Windows. The mode change is recorded rather than made, so both platforms' answers are pinned
 * on any development machine.
 */
final class PrivateDataFileTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dir;

    /** @var list<array{string, int}> */
    private array $changes = [];

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('private-data-file');
        $this->changes = [];
    }

    private function files(HostPlatform $platform): PrivateDataFile
    {
        return new PrivateDataFile($platform, function (string $path, int $mode): bool {
            $this->changes[] = [$path, $mode];

            return true;
        });
    }

    public function testAnExistingFileIsSetToOwnerReadAndWriteOnPosix(): void
    {
        $path = $this->dir . '/tabularr.db';
        file_put_contents($path, 'x');

        self::assertTrue($this->files(HostPlatform::Linux)->restrict($path));
        self::assertSame([[$path, 0600]], $this->changes);
    }

    public function testWindowsKeepsEveryFileAsItIs(): void
    {
        $path = $this->dir . '/tabularr.db';
        file_put_contents($path, 'x');
        $files = $this->files(HostPlatform::Windows);

        self::assertFalse($files->restrict($path));
        self::assertFalse($files->createEmpty($this->dir . '/backup.db'));
        $files->restrictDatabase($path);

        self::assertSame([], $this->changes);
        self::assertFileDoesNotExist($this->dir . '/backup.db');
    }

    public function testAMissingFileIsLeftMissing(): void
    {
        self::assertFalse($this->files(HostPlatform::MacOs)->restrict($this->dir . '/absent.db'));
        self::assertSame([], $this->changes);
        self::assertFileDoesNotExist($this->dir . '/absent.db');
    }

    public function testADatabaseIsRestrictedWithWhicheverSidecarsExist(): void
    {
        $db = $this->dir . '/runtime.db';
        file_put_contents($db, 'x');
        file_put_contents($db . '-wal', 'x');

        $this->files(HostPlatform::Linux)->restrictDatabase($db);

        self::assertSame([[$db, 0600], [$db . '-wal', 0600]], $this->changes);
    }

    public function testAnEmptyFileIsMadeAt0600ForAWriterToFill(): void
    {
        $path = $this->dir . '/backup.db';

        self::assertTrue($this->files(HostPlatform::Linux)->createEmpty($path));

        self::assertFileExists($path);
        self::assertSame(0, filesize($path));
        self::assertSame([[$path, 0600]], $this->changes);
    }

    public function testAnExistingFileIsNeverReplacedByAnEmptyOne(): void
    {
        $path = $this->dir . '/backup.db';
        file_put_contents($path, 'kept');

        self::assertFalse($this->files(HostPlatform::Linux)->createEmpty($path));

        self::assertSame('kept', file_get_contents($path));
        self::assertSame([], $this->changes);
    }

    public function testARefusedChangeIsReported(): void
    {
        $path = $this->dir . '/tabularr.db';
        file_put_contents($path, 'x');
        $files = new PrivateDataFile(HostPlatform::Linux, static fn(string $path, int $mode): bool => false);

        self::assertFalse($files->restrict($path));
    }
}
