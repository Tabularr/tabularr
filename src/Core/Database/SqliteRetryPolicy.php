<?php

declare(strict_types=1);

namespace App\Core\Database;

final class SqliteRetryPolicy
{
    private readonly int $attempts;
    private readonly int $baseDelayUs;

    public function __construct(
        int $attempts,
        int $baseDelayUs,
    ) {
        $this->attempts = max(1, $attempts);
        $this->baseDelayUs = max(1, $baseDelayUs);
    }

    public static function defaultWrite(): self
    {
        return new self(5, 100000);
    }

    public static function defaultRead(): self
    {
        return new self(3, 50000);
    }

    public function attempts(): int
    {
        return $this->attempts;
    }

    public function baseDelayUs(): int
    {
        return $this->baseDelayUs;
    }

    /** How long the waits between the tries take together, in milliseconds, which grow by the base delay at each try. */
    public function retryWaitMs(): int
    {
        return intdiv($this->baseDelayUs * intdiv($this->attempts * ($this->attempts - 1), 2), 1000);
    }
}
