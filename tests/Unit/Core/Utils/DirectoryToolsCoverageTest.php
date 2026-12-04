<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Logging\LoggerInterface;
use App\Core\Utils\DirectoryTools;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Pins truncation failures and vanished-directory cleanup outcomes. */
final class DirectoryToolsCoverageTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testTruncationReclaimsBytesWithoutReplacingTheOpenFile(): void
    {
        $path = $this->createTemporaryFile('truncate', 'worker.log');
        file_put_contents($path, 'previous');
        $writer = fopen($path, 'ab');
        if ($writer === false) {
            self::fail('Cannot open the temporary log writer.');
        }
        try {
            $tools = new DirectoryTools(self::createStub(LoggerInterface::class));
            self::assertSame(8, $tools->truncate($path));
            fwrite($writer, 'next');
            fflush($writer);
            self::assertSame('next', file_get_contents($path));
        } finally {
            fclose($writer);
        }
    }

    public function testTruncationOfAnEmptyOrMissingFileReclaimsNothing(): void
    {
        $path = $this->createTemporaryFile('empty-truncate', 'empty.log');
        $tools = new DirectoryTools(self::createStub(LoggerInterface::class));
        self::assertSame([0, 0], [$tools->truncate($path), $tools->truncate($path . '.gone')]);
    }

    public function testReadOnlyFileRefusesTruncationAndKeepsItsBytes(): void
    {
        $path = $this->createTemporaryFile('readonly-truncate', 'worker.log');
        file_put_contents($path, 'previous');
        chmod($path, 0444);
        try {
            $tools = new DirectoryTools(self::createStub(LoggerInterface::class));
            self::assertSame([0, 'previous'], [$tools->truncate($path), file_get_contents($path)]);
        } finally {
            chmod($path, 0666);
        }
    }

    public function testAWalkWhoseRootHasVanishedReturnsNoEntriesAndLogsTheRefusal(): void
    {
        $root = $this->createTemporaryDirectory('vanished-walk');
        $gone = $root . '/gone';
        mkdir($gone);
        rmdir($gone);
        $messages = [];
        $logger = self::createStub(LoggerInterface::class);
        $logger->method('debug')->willReturnCallback(static function (string $message) use (&$messages): void {
            $messages[] = $message;
        });
        $tools = new DirectoryTools($logger);
        $walk = new \ReflectionMethod(DirectoryTools::class, 'walk');
        $stream = new \ReflectionMethod(DirectoryTools::class, 'stream');

        self::assertSame([], $walk->invoke($tools, $gone, true));
        $entries = $stream->invoke($tools, $gone);
        if (!is_iterable($entries)) {
            self::fail('The directory stream must be iterable.');
        }
        self::assertSame([], iterator_to_array($entries));
        self::assertCount(2, $messages);
    }

    public function testMeasurementSkipsFileSymlinksAndCountsRegularFiles(): void
    {
        $root = $this->createTemporaryDirectory('file-link');
        mkdir($root . '/tree');
        file_put_contents($root . '/outside', 'external');
        file_put_contents($root . '/tree/regular', 'local');
        self::assertTrue(symlink($root . '/outside', $root . '/tree/external-link'));
        self::assertTrue(symlink($root . '/tree/regular', $root . '/tree/internal-link'));
        file_put_contents($root . '/missing', 'temporary');
        self::assertTrue(symlink($root . '/missing', $root . '/tree/broken-link'));
        unlink($root . '/missing');
        $tools = new DirectoryTools(self::createStub(LoggerInterface::class));

        self::assertSame(['bytes' => 5, 'files' => 1, 'complete' => true], $tools->measure($root . '/tree'));
    }

    public function testADirectorySymlinkIsNotWalkedOrDeletedThrough(): void
    {
        $root = $this->createTemporaryDirectory('directory-link');
        mkdir($root . '/tree');
        mkdir($root . '/outside');
        file_put_contents($root . '/outside/keep', 'external');
        symlink($root . '/outside', $root . '/tree/link');
        $tools = new DirectoryTools(self::createStub(LoggerInterface::class));
        try {
            self::assertSame(['bytes' => 0, 'files' => 0, 'complete' => true], $tools->measure($root . '/tree'));
            self::assertSame(['files' => 0, 'removed' => true], $tools->deleteTree($root . '/tree'));
            self::assertSame('external', file_get_contents($root . '/outside/keep'));
        } finally {
            if (is_link($root . '/tree/link')) {
                PHP_OS_FAMILY === 'Windows' ? rmdir($root . '/tree/link') : unlink($root . '/tree/link');
            }
        }
    }
}
