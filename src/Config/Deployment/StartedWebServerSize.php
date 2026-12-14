<?php

declare(strict_types=1);

namespace App\Config\Deployment;

use App\Core\Utils\CountFormatter;

/**
 * The web workers and PHP threads the running web server was started with, and the sentence
 * that says when a restart changes them.
 *
 * The rendered Caddyfile hands both numbers to every request in `$_SERVER`, so they are the ones
 * in the file the server loaded when it started, and never a second read of the settings, which a
 * save changes at once while the server keeps its numbers until it restarts. A server that was
 * not started from a rendered Caddyfile, such as `php -S` in development, names neither, and so
 * does a server with worker mode off for its workers, because it runs none.
 */
final readonly class StartedWebServerSize
{
    public const string WORKERS_VARIABLE = 'TABULARR_STARTED_WEB_WORKERS';
    public const string THREADS_VARIABLE = 'TABULARR_STARTED_PHP_THREADS';

    private function __construct(
        public ?int $workers,
        public ?int $phpThreads,
    ) {}

    /** @param array<array-key, mixed> $server The request's `$_SERVER`. */
    public static function fromServer(array $server): self
    {
        return new self(self::number($server[self::WORKERS_VARIABLE] ?? null), self::number($server[self::THREADS_VARIABLE] ?? null));
    }

    /**
     * The sentence under Web Workers while the server runs another number of workers than it
     * runs after a restart, or null when the two agree or the running number is not known.
     */
    public function workersSentence(int $afterRestart): ?string
    {
        return self::sentence($this->workers, $afterRestart, 'web worker', 'web workers');
    }

    /** The same sentence for PHP Threads. */
    public function threadsSentence(int $afterRestart): ?string
    {
        return self::sentence($this->phpThreads, $afterRestart, 'PHP thread', 'PHP threads');
    }

    private static function sentence(?int $running, int $afterRestart, string $one, string $many): ?string
    {
        if ($running === null || $running === $afterRestart) {
            return null;
        }

        return sprintf('Tabularr is running %d %s now, and runs %d after it restarts.', $running, CountFormatter::noun($running, $one, $many), $afterRestart);
    }

    private static function number(mixed $value): ?int
    {
        return is_string($value) && ctype_digit($value) && (int) $value > 0 ? (int) $value : null;
    }
}
