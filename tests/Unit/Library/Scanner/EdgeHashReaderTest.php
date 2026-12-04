<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Scanner\EdgeHashProcessor;
use App\Library\Scanner\EdgeHashReader;
use PHPUnit\Framework\TestCase;

/**
 * A row written outside a scan gets the edge hash its file has, and a file that cannot be read
 * gets none, logged at notice as the scan logs it.
 */
final class EdgeHashReaderTest extends TestCase
{
    public function testAFileThatCannotBeReadHasNoHashAndIsLoggedAtNotice(): void
    {
        $processor = self::createStub(EdgeHashProcessor::class);
        $processor->method('calculate')->willReturn(
            Result::fileSystemFailure('Failed to open file for edge hash: /lib/Unreadable.mkv', LogLevel::Warning),
        );
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('log')
            ->with(LogLevel::Notice, self::stringContains('Failed to open file for edge hash'));

        self::assertNull($this->reader($processor, $logger)->forFile('/lib/Unreadable.mkv'));
    }

    public function testAReadableFileHasItsHash(): void
    {
        $processor = $this->createMock(EdgeHashProcessor::class);
        $processor->expects(self::once())->method('calculate')->with('/lib/A.mkv')
            ->willReturn(Result::successWithString("\x00edge\x20"));
        $logger = self::createStub(LoggerInterface::class);

        self::assertSame("\x00edge\x20", $this->reader($processor, $logger)->forFile('/lib/A.mkv'));
    }

    private function reader(EdgeHashProcessor $processor, LoggerInterface $logger): EdgeHashReader
    {
        return new EdgeHashReader($processor, new ResultHandler($logger));
    }
}
