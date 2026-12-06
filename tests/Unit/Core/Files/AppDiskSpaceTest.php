<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Config\Config;
use App\Core\Files\AppDiskSpace;
use App\Core\Files\DirectoryWriteProbe;
use App\Core\Files\WriteProbeResult;
use PHPUnit\Framework\TestCase;

/**
 * The disk of the data root's databases and runtime folder counts as full when its free space
 * is under a mebibyte, or when it has space and no file can be made there, which is a disk whose
 * inodes are all taken, as the page for a visitor on a full disk reads it.
 */
final class AppDiskSpaceTest extends TestCase
{
    private const string NO_INODES = 'fopen(/data/runtime/.tabularr-write-probe-1): Failed to open stream: No space left on device';

    public function testADiskWithRoomAndFilesIsNotFull(): void
    {
        self::assertFalse($this->space(['/db' => 5e9, '/data/runtime' => 5e9], WriteProbeResult::writable(2))->isFull());
    }

    public function testADiskWhoseBlocksAreTakenIsFull(): void
    {
        self::assertTrue($this->space(['/db' => 4096, '/data/runtime' => 5e9], WriteProbeResult::writable(2))->isFull());
        self::assertTrue($this->space(['/db' => 5e9, '/data/runtime' => 1000], WriteProbeResult::writable(2))->isFull());
    }

    public function testADiskWithSpaceWhereNoFileCanBeMadeIsFull(): void
    {
        self::assertTrue($this->space(['/db' => 5e9, '/data/runtime' => 5e9], WriteProbeResult::notWritable(self::NO_INODES, 2))->isFull());
    }

    /** A folder Tabularr may not write is the start's verdict, `failed`, and not a full disk. */
    public function testARefusedFolderIsNotAFullDisk(): void
    {
        self::assertFalse($this->space(['/db' => 5e9, '/data/runtime' => 5e9], WriteProbeResult::notWritable('Permission denied', 2))->isFull());
    }

    public function testAFreeSpaceThatCannotBeReadLeavesTheAnswerToTheWrite(): void
    {
        self::assertFalse($this->space(['/db' => false, '/data/runtime' => false], WriteProbeResult::writable(2))->isFull());
        self::assertTrue($this->space(['/db' => false, '/data/runtime' => false], WriteProbeResult::notWritable(self::NO_INODES, 2))->isFull());
    }

    /** @param array<string, float|int|false> $free */
    private function space(array $free, WriteProbeResult $write): AppDiskSpace
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn('/db');
        $config->method('getDataDir')->willReturn('/data');
        $probe = self::createStub(DirectoryWriteProbe::class);
        $probe->method('probe')->willReturn($write);

        return new AppDiskSpace($config, $probe, static fn(string $folder): float|int|false => $free[$folder] ?? 5e9);
    }
}
