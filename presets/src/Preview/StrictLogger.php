<?php

declare(strict_types=1);

namespace PresetSite\Preview;

use App\Core\Logging\EventChain;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use RuntimeException;
use Throwable;

/**
 * Stops the drawing on anything the app would warn of, so no preview is quietly wrong.
 */
final class StrictLogger implements LoggerInterface
{
    public function echo(string|array $message): void {}

    public function debug(string|array $message, ?string $category = null, ?string $origin = null): void {}

    public function verbose(string|array $message, ?string $category = null, ?string $origin = null): void {}

    public function info(string|array $message, ?string $category = null, ?string $origin = null): void {}

    public function notice(string|array $message, ?string $category = null, ?string $origin = null): void {}

    public function warning(string|array $message, ?string $category = null, ?string $origin = null): void
    {
        $this->stop($message);
    }

    public function error(string|array $message, ?string $category = null, ?string $origin = null): void
    {
        $this->stop($message);
    }

    public function log(LogLevel $level, string|array $message, ?string $category = null, ?string $origin = null, ?string $subtype = null, ?EventChain $chain = null): void
    {
        if ($level === LogLevel::Warning || $level === LogLevel::Error) {
            $this->stop($message);
        }
    }

    public function logThrowable(Throwable $e, bool $logToMain = true): void
    {
        throw new RuntimeException($e->getMessage(), 0, $e);
    }

    public function detail(string $message, ?string $category = null): void {}

    /**
     * @param string|array<mixed> $message
     */
    private function stop(string|array $message): never
    {
        throw new RuntimeException(is_string($message) ? $message : (string) json_encode($message));
    }
}
