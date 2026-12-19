<?php

declare(strict_types=1);

namespace App\Core\Logging;

use App\Core\Models\LogLevel;
use App\Core\Utils\NameMark;

/**
 * One immutable log event.
 *
 * It is built once per Logger::log() call, so every sink renders from the same record, and
 * it carries the process identity of source tag and pid, so the shared app.log attributes
 * each line to a specific worker.
 *
 * The rendered lines are not byte-identical across sinks. {@see ConsoleSink} renders
 * `message` directly and keeps its ANSI color, while the persisting sinks
 * {@see FileLogSink} and {@see TaskLogCapture} strip it. The strip lives in those sinks,
 * because this class has no class dependencies.
 *
 * The timestamp is a pre-formatted display string in the configured timezone, produced by
 * {@see LogClock} under locked decision 10. The class is a value object with no class
 * dependencies, so it can be constructed at a call site.
 */
final readonly class LogRecord
{
    /**
     * Task records carry the job, process and sequence identity in both durable formats.
     * The shared file and saved capture identify the same line for live viewer deduplication.
     * A web request's records carry its request id, which the response's `X-Request-Id`
     * repeats. Records outside a job and a request keep their existing format.
     */
    public function __construct(
        public LogLevel $level,
        public string $message,
        public string $timestamp,
        public string $sourceTag = '',
        public int $pid = 0,
        public ?string $category = null,
        public ?string $origin = null,
        public ?string $subtype = null,
        public int $jobId = 0,
        public int $sequence = 0,
        public string $requestId = '',
        /** Ties this line's Events row to the rows its causes made, or null for a line of its own. */
        public ?EventChain $eventChain = null,
    ) {}

    /** The uppercased level name for the line prefix, such as INFO or WARNING. */
    public function levelName(): string
    {
        return strtoupper($this->level->value);
    }

    /**
     * A per-script log line, shaped `[LEVEL] 2026-07-11 14:32:05.123 +02:00: message`. A name the
     * message carries in a {@see NameMark} is written as plain words, so a search of the file finds it.
     */
    public function toLine(): string
    {
        return '[' . $this->levelName() . '] ' . $this->timestamp . ': ' . $this->jobIdentity() . $this->requestIdentity() . NameMark::plain($this->renderedMessage());
    }

    /** An app.log line, which adds `[sourceTag:pid]` after the timestamp to name the source. */
    public function toMainLogLine(): string
    {
        return '[' . $this->levelName() . '] ' . $this->timestamp
            . ' [' . $this->sourceTag . ':' . $this->pid . ']: ' . $this->jobIdentity() . $this->requestIdentity() . NameMark::plain($this->renderedMessage());
    }

    /** Identifies the same record in the file log and the stored task capture. */
    private function jobIdentity(): string
    {
        return $this->jobId > 0 ? '[job=' . $this->jobId . ' pid=' . $this->pid . ' seq=' . $this->sequence . '] ' : '';
    }

    /** Names the web request that wrote the line, so a quoted `X-Request-Id` finds its lines. */
    private function requestIdentity(): string
    {
        return $this->requestId !== '' ? '[req=' . $this->requestId . '] ' : '';
    }

    /**
     * The category bracket plus an optional origin suffix.
     *
     * Identity does not live in {@see $message}, so a message that starts with `[Foo]`
     * renders that bracket as part of the message text.
     */
    public function renderedMessage(): string
    {
        $message = $this->categoryPrefix() . $this->message;
        $originSuffix = $this->originSuffix();
        if ($originSuffix === '') {
            return $message;
        }

        return $message . $originSuffix;
    }

    private function categoryPrefix(): string
    {
        $name = $this->category;
        if ($name === null || $name === '') {
            $name = $this->shortClassFromOrigin();
        }
        if ($name === '') {
            return '';
        }

        return '[' . $name . '] ';
    }

    private function originSuffix(): string
    {
        if (!$this->shouldRenderOrigin()) {
            return '';
        }
        $short = $this->shortMethodFromOrigin();
        if ($short === '') {
            return '';
        }

        return ' [' . $short . ']';
    }

    private function shouldRenderOrigin(): bool
    {
        return match ($this->level) {
            LogLevel::Debug, LogLevel::Verbose, LogLevel::Warning, LogLevel::Error => true,
            default => false,
        };
    }

    private function shortClassFromOrigin(): string
    {
        $origin = $this->origin;
        if ($origin === null || $origin === '') {
            return '';
        }
        $class = str_contains($origin, '::') ? explode('::', $origin, 2)[0] : $origin;
        $pos = strrpos($class, '\\');

        return $pos === false ? $class : substr($class, $pos + 1);
    }

    private function shortMethodFromOrigin(): string
    {
        $origin = $this->origin;
        if ($origin === null || $origin === '') {
            return '';
        }
        if (!str_contains($origin, '::')) {
            return $this->shortClassFromOrigin();
        }
        [$class, $method] = explode('::', $origin, 2);
        $pos = strrpos($class, '\\');
        $shortClass = $pos === false ? $class : substr($class, $pos + 1);

        return $shortClass . '::' . $method;
    }
}
