<?php

declare(strict_types=1);

namespace Tests\Support\Logging;

use App\Core\Events\EventBuffer;
use App\Core\Logging\LogRecord;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;

/** Pins routine diagnostics and verifies that they produce no health events. */
trait AssertsNormalLogs
{
    /** @param Result<mixed> $result */
    private function assertNormalResult(Result $result, string $message): void
    {
        self::assertSame($message, $result->getMessage());
        self::assertSame(LogLevel::Info, $result->getLogLevel());
        $logger = new SpyLogger();
        $result->log(new ResultHandler($logger));
        $this->assertNormalLog($logger, $message);
    }

    /** Sends the driven path's records through the Events sink. */
    private function assertNormalLog(SpyLogger $logger, string $message): void
    {
        self::assertContains($message, $logger->messagesAt(LogLevel::Info));
        $events = new EventBuffer();
        foreach ($logger->entries as $entry) {
            foreach (is_array($entry['message']) ? $entry['message'] : [$entry['message']] as $line) {
                $events->write(new LogRecord($entry['level'], $line, 't', 'test', 1));
            }
        }
        self::assertSame([], $events->drain());
    }
}
