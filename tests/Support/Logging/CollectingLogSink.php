<?php

declare(strict_types=1);

namespace Tests\Support\Logging;

use App\Core\Logging\LogRecord;
use App\Core\Logging\LogSink;

/**
 * A silent, in-memory {@see LogSink} test double. The standard way for a test to
 * give a Logger a sink it can assert against without touching the filesystem.
 */
final class CollectingLogSink implements LogSink
{
    /** @var list<LogRecord> */
    public array $records = [];

    public function write(LogRecord $record): void
    {
        $this->records[] = $record;
    }

    /** @return list<string> the rendered `[LEVEL] … : message` lines. */
    public function lines(): array
    {
        return array_map(static fn(LogRecord $r): string => $r->toLine(), $this->records);
    }

    /** @return list<string> just the message bodies, in order. */
    public function messages(): array
    {
        return array_map(static fn(LogRecord $r): string => $r->message, $this->records);
    }
}
