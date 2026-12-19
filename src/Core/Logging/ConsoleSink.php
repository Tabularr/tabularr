<?php

declare(strict_types=1);

namespace App\Core\Logging;

use App\Config\Cli\RunOptions;
use App\Core\Models\LogLevel;
use App\Core\Utils\NameMark;

/**
 * The console sink, writing to stdout.
 *
 * It owns everything that touches `echo`: the words of each line, with the marks around the
 * names a message carries left out because a terminal shows no mark, the `[LEVEL]` padding, computed from the longest
 * level name, the blank-line and indent behavior of isFormatting(), the raw echo channel,
 * and the in-place progress counter's open state. Any write clears an open progress counter
 * first, so a caller does not have to close it.
 *
 * It is enabled by default only under the CLI SAPI, so logger lines never stream into an
 * HTTP response, and only when this process was not started with its console suppressed
 * through {@see ConsoleOutput}, because a detached child's stdout is a log file rather than
 * a reader. setEnabled() toggles it.
 *
 * Disabling covers every channel: the leveled write, the raw echo channel that bypasses the
 * level threshold, and the in-place progress counter. A silence that only lowered the
 * threshold would still emit the task banners, which are Echo records, and those are the
 * flood ConsoleOutput exists to stop.
 */
final class ConsoleSink implements LogSink
{
    private bool $enabled;
    private readonly int $padWidth;
    private bool $progressOpen = false;
    private int $lastProgressLength = 0;

    public function __construct(private readonly RunOptions $runOptions, ?bool $enabled = null)
    {
        $this->enabled = $enabled ?? (PHP_SAPI === 'cli' && !ConsoleOutput::isSilenced());

        $width = 0;
        foreach (LogLevel::cases() as $case) {
            $width = max($width, strlen($case->value));
        }
        $this->padWidth = $width;
    }

    public function write(LogRecord $record): void
    {
        $this->clearProgress();
        if (!$this->enabled) {
            return;
        }

        $message = NameMark::plain($record->message);
        if ($record->level === LogLevel::Echo) {
            echo $message . PHP_EOL;
            return;
        }

        if ($this->runOptions->isFormatting()) {
            $pad = str_repeat(' ', max(0, $this->padWidth - strlen($record->levelName())));
            echo $pad . '[' . $record->levelName() . '] ' . $message . PHP_EOL;
            return;
        }
        echo $message . PHP_EOL;
    }

    /** A raw stdout line on the echo channel, with no level tag and no timestamp, under locked decision 5. */
    public function writeRaw(string $message): void
    {
        $this->clearProgress();
        if (!$this->enabled) {
            return;
        }
        echo NameMark::plain($message) . PHP_EOL;
    }

    /** Whether pretty-printing is on, which drives the padding, blank lines and indent. */
    public function isFormatting(): bool
    {
        return $this->runOptions->isFormatting();
    }

    /** Emits a blank separator line, honoring the formatting toggle. */
    public function blankLine(): void
    {
        if ($this->enabled && $this->runOptions->isFormatting()) {
            echo "\n";
        }
    }

    /**
     * Writes a live in-place progress counter, such as "File: 3/57".
     *
     * It leads with a carriage return and writes no newline, so repeated calls overwrite the
     * same line. The next full write clears it first, through {@see clearProgress()}.
     */
    public function progress(string $message): void
    {
        $this->progressOpen = true;
        $this->lastProgressLength = strlen($message);
        if ($this->enabled) {
            echo "\r" . $message;
        }
    }

    /** Clears an open progress counter, padding to the length it last had. */
    public function clearProgress(bool $force = false): void
    {
        if (!$this->progressOpen && !$force) {
            return;
        }
        if ($this->enabled) {
            echo "\r" . str_repeat(' ', $this->lastProgressLength) . "\r";
        }
        $this->progressOpen = false;
    }

    public function setEnabled(bool $enabled): void
    {
        $this->enabled = $enabled;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }
}
