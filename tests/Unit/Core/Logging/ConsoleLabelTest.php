<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Logging;

use App\Core\Logging\ConsoleSink;
use App\Core\Logging\LogRecord;
use App\Core\Logging\TaskLogCapture;
use App\Core\Models\LogLevel;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\Logging\ConsoleLabelOutput;
use Tests\Support\RunOptionsFactory;

/** Pins console and durable label rendering to the captured caller output. */
final class ConsoleLabelTest extends TestCase
{
    /** Compares both console modes and durable formats with the captured caller output. */
    #[DataProviderExternal(ConsoleLabelOutput::class, 'cases')]
    public function testCallerOutputMatchesMaster(
        string $label,
        LogLevel $level,
        string $message,
        ?string $origin,
        string $formattedConsole,
        string $plainConsole,
        string $scriptLog,
        string $mainLog,
        string $taskLog,
    ): void {
        $record = new LogRecord(
            $level,
            $message,
            '2026-10-19 05:00:00.000 -07:00',
            'wo241',
            42,
            $label,
            $origin,
        );

        foreach ([[true, $formattedConsole], [false, $plainConsole]] as [$formatting, $expected]) {
            $sink = new ConsoleSink(RunOptionsFactory::with(['formatting' => $formatting]), true);
            ob_start();
            $sink->write($record);
            $output = (string) ob_get_clean();

            self::assertSame($expected . PHP_EOL, $output);
        }

        self::assertSame($scriptLog, $record->toLine());
        self::assertSame($mainLog, $record->toMainLogLine());

        $capture = new TaskLogCapture();
        $capture->write($record);
        self::assertSame($taskLog, $capture->flushJobLogBuffer());
    }
}
