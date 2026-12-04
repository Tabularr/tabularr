<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Config\Config;
use App\Core\Files\DeviceIdentity;
use App\Core\Files\FileTransfer;
use App\Core\Files\TransferOptions;
use App\Core\Files\WritePolicy;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\MonotonicClock;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeTempFileRegistry;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The last of the three read-only layers, and the one no caller can route around.
 *
 * The launch refuses a writing task by name and the batch loop skips a refused item, but
 * neither sees a destination the task worked out for itself, such as a copy into a read-only
 * library from a writable one. Every media byte passes here, so this is where that is caught.
 *
 * Each case asserts the disk as well as the `Result`. A refusal that returns a failure while
 * the bytes already moved is the failure mode worth writing tests for, and it is why the
 * check runs before the device is even decided.
 *
 * See docs/LIBRARY_ACCESS.md "The three layers".
 */
final class FileTransferReadOnlyTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $readOnlyRoot;
    private string $writableRoot;

    protected function setUp(): void
    {
        $root = $this->createTemporaryDirectory('transfer-read-only');
        $this->readOnlyRoot = $root . '/Archive';
        $this->writableRoot = $root . '/Movies';
        mkdir($this->readOnlyRoot, 0777, true);
        mkdir($this->writableRoot, 0777, true);
    }

    public function testAMoveOutOfAReadOnlyLibraryIsRefusedAndMovesNothing(): void
    {
        $source = $this->fileIn($this->readOnlyRoot, 'Dune.mkv');
        $destination = $this->writableRoot . '/Dune.mkv';

        $result = $this->transfer()->move($source, $destination, TransferOptions::labeled('move'));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('This library is read only', $result->getMessage());
        self::assertFileExists($source, 'a refused move must leave the source where it was');
        self::assertFileDoesNotExist($destination);
    }

    public function testAMoveIntoAReadOnlyLibraryIsRefused(): void
    {
        $source = $this->fileIn($this->writableRoot, 'Dune.mkv');
        $destination = $this->readOnlyRoot . '/Dune.mkv';

        $result = $this->transfer()->move($source, $destination, TransferOptions::labeled('move'));

        self::assertTrue($result->isFailure());
        self::assertFileExists($source);
        self::assertFileDoesNotExist($destination);
    }

    /**
     * A copy reads its source and leaves it byte for byte as it was, so only the destination
     * is asked about. Reading a read-only library is the whole proposition of the setting,
     * and refusing this would take away a copy out of an archive into a working library.
     */
    public function testACopyOutOfAReadOnlyLibraryIntoAWritableOneIsAllowed(): void
    {
        $source = $this->fileIn($this->readOnlyRoot, 'Dune.mkv');
        $destination = $this->writableRoot . '/Dune.mkv';

        $result = $this->transfer()->copy($source, $destination, TransferOptions::labeled('copy'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFileExists($source);
        self::assertFileExists($destination);
    }

    public function testACopyIntoAReadOnlyLibraryIsRefusedAndWritesNothing(): void
    {
        $source = $this->fileIn($this->writableRoot, 'Dune.mkv');
        $destination = $this->readOnlyRoot . '/Dune.mkv';

        $result = $this->transfer()->copy($source, $destination, TransferOptions::labeled('copy'));

        self::assertTrue($result->isFailure());
        self::assertFileDoesNotExist($destination);
    }

    public function testARenameInsideAReadOnlyLibraryIsRefused(): void
    {
        $source = $this->fileIn($this->readOnlyRoot, 'Dune.mkv');
        $destination = $this->readOnlyRoot . '/Dune (2021).mkv';

        $result = $this->transfer()->rename($source, $destination);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('This library is read only', $result->getMessage());
        self::assertFileExists($source);
        self::assertFileDoesNotExist($destination);
    }

    /** The general setting refuses every path, and its own sentence is what the user reads. */
    public function testGlobalReadOnlyRefusesAMoveBetweenTwoOtherwiseWritableLibraries(): void
    {
        $source = $this->fileIn($this->writableRoot, 'Dune.mkv');
        $destination = $this->writableRoot . '/Moved.mkv';

        $result = $this->transfer(FixedWritePolicy::globallyReadOnly())
            ->move($source, $destination, TransferOptions::labeled('move'));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString(WritePolicy::GLOBAL_READ_ONLY_MESSAGE, $result->getMessage());
        self::assertFileExists($source);
    }

    /** A move between two writable paths behaves exactly as it did before the layer existed. */
    public function testAMoveBetweenTwoWritablePathsStillWorks(): void
    {
        $source = $this->fileIn($this->writableRoot, 'Dune.mkv');
        $destination = $this->writableRoot . '/Dune (2021).mkv';

        $result = $this->transfer()->move($source, $destination, TransferOptions::labeled('move'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFileDoesNotExist($source);
        self::assertFileExists($destination);
    }

    private function transfer(?WritePolicy $writePolicy = null): FileTransfer
    {
        $deviceIdentity = self::createStub(DeviceIdentity::class);
        $deviceIdentity->method('sameDevice')->willReturn(true);

        return new FileTransfer(
            $deviceIdentity,
            self::createStub(MonotonicClock::class),
            self::createStub(LoggerInterface::class),
            self::createStub(Config::class),
            new FakeTempFileRegistry(),
            $writePolicy ?? FixedWritePolicy::readOnlyUnder([$this->readOnlyRoot]),
            \Tests\Support\FileTransferFactory::inheritedPermissions(),
            new \App\Core\Utils\DirectoryMaker(),
        );
    }

    private function fileIn(string $directory, string $name): string
    {
        $path = $directory . '/' . $name;
        file_put_contents($path, 'bytes');

        return $path;
    }
}
