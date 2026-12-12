<?php

declare(strict_types=1);

namespace Tests\Support\Logging;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use Throwable;

/**
 * A {@see LoggerInterface} double that keeps the backtrace of its latest error line, with each
 * frame's arguments, so a test can read what every frame under that line holds.
 *
 * @phpstan-type Frame array{function: string, class?: string, args?: array<int, mixed>}
 */
final class BacktraceLogger implements LoggerInterface
{
    /** @var list<Frame> */
    public array $frames = [];

    public function echo(string|array $message): void {}

    public function debug(string|array $message, ?string $category = null, ?string $origin = null): void {}

    public function verbose(string|array $message, ?string $category = null, ?string $origin = null): void {}

    public function info(string|array $message, ?string $category = null, ?string $origin = null): void {}

    public function notice(string|array $message, ?string $category = null, ?string $origin = null): void {}

    public function warning(string|array $message, ?string $category = null, ?string $origin = null): void {}

    public function error(string|array $message, ?string $category = null, ?string $origin = null): void
    {
        $this->frames = debug_backtrace();
    }

    public function log(LogLevel $level, string|array $message, ?string $category = null, ?string $origin = null, ?string $subtype = null, ?\App\Core\Logging\EventChain $chain = null): void {}

    public function logThrowable(Throwable $e, bool $logToMain = true): void {}

    public function detail(string $message, ?string $category = null): void {}
}
