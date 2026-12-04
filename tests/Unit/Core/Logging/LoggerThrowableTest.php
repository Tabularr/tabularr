<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Logging;

use App\Config\Config;
use App\Core\Exceptions\AbstractException;
use App\Core\Logging\ConsoleSink;
use App\Core\Logging\FileLogSink;
use App\Core\Logging\LogClock;
use App\Core\Logging\Logger;
use App\Core\Logging\LogThreshold;
use App\Core\Models\LogLevel;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\CollectingLogSink;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class LoggerThrowableTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('throwable');
    }

    public function testForeignThrowableLogsAtErrorWithLocation(): void
    {
        $sink = new CollectingLogSink();
        $logger = $this->makeLogger($sink, LogThreshold::Error);

        $logger->logThrowable(new \RuntimeException('boom'));

        // Only the located Error line passes the Error threshold (the debug trace is gated).
        $this->assertCount(1, $sink->records);
        $this->assertSame(LogLevel::Error, $sink->records[0]->level);
        $this->assertStringContainsString('boom :: ', $sink->records[0]->message);
        $this->assertStringNotContainsString('#0 ', $sink->records[0]->message);
    }

    public function testAbstractExceptionLevelMapping(): void
    {
        $sink = new CollectingLogSink();
        $logger = $this->makeLogger($sink, LogThreshold::Warning);

        $e = new class ('recoverable', null, 'warning') extends AbstractException {};
        // The exception validates its level only when a logger is supplied.
        $withLogger = new class ('recoverable', $logger, 'warning') extends AbstractException {};
        self::assertSame('error', $e->getLogLevel());       // no logger → defaults to error
        self::assertSame('warning', $withLogger->getLogLevel());

        $logger->logThrowable($withLogger);

        $this->assertCount(1, $sink->records);
        $this->assertSame(LogLevel::Warning, $sink->records[0]->level);
    }

    public function testTraceLandsInPerClassFileAndNotOnTheMainLine(): void
    {
        $sink = new CollectingLogSink();
        $logger = $this->makeLogger($sink, LogThreshold::Error);

        $detailPath = $this->tempDir . '/runtime_errors.log';
        $logger->registerExceptionLog(\RuntimeException::class, new FileLogSink(new \App\Core\Utils\SystemMonotonicClock(), $this->loggingConfig(), RunOptionsFactory::with(['write_log_file' => true]), $detailPath));

        $logger->logThrowable(new \RuntimeException('kaboom'));

        // The per-class detail file carries the full trace…
        $detail = (string) file_get_contents($detailPath);
        $this->assertStringContainsString('kaboom :: ', $detail);
        $this->assertStringContainsString('#0 ', $detail);

        // …but the main log line stays a single locatable line (no trace, no orphan
        // debug trace. The registered file consumed it).
        $this->assertCount(1, $sink->records);
        $this->assertStringNotContainsString('#0 ', $sink->records[0]->message);
    }

    public function testMalformedUtf8ContextDoesNotCorruptTheLine(): void
    {
        $sink = new CollectingLogSink();
        $logger = $this->makeLogger($sink, LogThreshold::Error);

        // Invalid UTF-8 in the context. JSON_INVALID_UTF8_SUBSTITUTE keeps encoding
        // working, so the line is still produced and starts with the message.
        $e = new class ('bad ctx', null, 'error', ['blob' => "\xB1\x31"]) extends AbstractException {};

        $logger->logThrowable($e);

        $this->assertCount(1, $sink->records);
        $this->assertStringStartsWith('bad ctx', $sink->records[0]->message);
        // ...and the context is still THERE. Starting with the message is satisfied just
        // as well by a line that dropped the context entirely, which is what a plain
        // json_encode does with these bytes. It returns false and the append is skipped.
        // The context is most of the diagnostic value of a logged exception.
        $this->assertStringContainsString('"blob"', $sink->records[0]->message);
    }

    /**
     * An ordinary context is appended to the message, separated by one space.
     *
     * The pair with the case above pins both sides of the encode guard: that one proves
     * a context which *cannot* be encoded cleanly is still written, this one proves a
     * context which encodes fine is not thrown away by a guard reading the wrong way.
     */
    public function testAWellFormedContextIsAppendedToTheMessage(): void
    {
        $sink = new CollectingLogSink();
        $logger = $this->makeLogger($sink, LogThreshold::Error);

        $e = new class ('lookup failed', null, 'error', ['id' => 42]) extends AbstractException {};

        $logger->logThrowable($e);

        $this->assertCount(1, $sink->records);
        $this->assertStringStartsWith('lookup failed {"id":42} :: ', $sink->records[0]->message);
    }

    /** No context, no trailing separator. An exception without one reads as before. */
    public function testAnExceptionWithNoContextGainsNoSeparator(): void
    {
        $sink = new CollectingLogSink();
        $logger = $this->makeLogger($sink, LogThreshold::Error);

        $e = new class ('plain failure', null, 'error') extends AbstractException {};

        $logger->logThrowable($e);

        $this->assertCount(1, $sink->records);
        $this->assertStringStartsWith('plain failure :: ', $sink->records[0]->message);
    }

    private function makeLogger(CollectingLogSink $sink, LogThreshold $threshold): Logger
    {
        $config = self::createStub(Config::class);
        $config->method('getStringSetting')->willReturnArgument(1);

        return new Logger(
            $threshold,
            $threshold,
            new LogClock($config),
            'test',
            0,
            new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), false),
            [$sink],
            new \App\Core\Logging\TaskLogCapture(),
        );
    }

    private function loggingConfig(): Config
    {
        $config = self::createStub(Config::class);
        $config->method('getIntSetting')->willReturn(50);
        return $config;
    }
}
