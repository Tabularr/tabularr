<?php

declare(strict_types=1);

namespace App\Core\Logging;

use App\Core\Models\LogLevel;
use Throwable;

/**
 * A logger that writes nothing, for work done twice whose second pass logs what it finds, as a task
 * that works out the names of its next files ahead and works each one out again in that file's own step.
 */
final class DiscardingLogger implements LoggerInterface
{
    #[\Override]
    public function echo(string|array $message): void {}

    #[\Override]
    public function debug(string|array $message, ?string $category = null, ?string $origin = null): void {}

    #[\Override]
    public function verbose(string|array $message, ?string $category = null, ?string $origin = null): void {}

    #[\Override]
    public function info(string|array $message, ?string $category = null, ?string $origin = null): void {}

    #[\Override]
    public function notice(string|array $message, ?string $category = null, ?string $origin = null): void {}

    #[\Override]
    public function warning(string|array $message, ?string $category = null, ?string $origin = null): void {}

    #[\Override]
    public function error(string|array $message, ?string $category = null, ?string $origin = null): void {}

    #[\Override]
    public function log(LogLevel $level, string|array $message, ?string $category = null, ?string $origin = null, ?string $subtype = null, ?EventChain $chain = null): void {}

    #[\Override]
    public function logThrowable(Throwable $e, bool $logToMain = true): void {}

    #[\Override]
    public function detail(string $message, ?string $category = null): void {}
}
