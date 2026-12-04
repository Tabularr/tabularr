<?php

declare(strict_types=1);

namespace App\Tasks\Jobs;

use App\Core\Files\SameFileOnDisk;
use App\Core\Utils\PathNormalizer;

/**
 * What the disk answered about the spellings one database step compares.
 *
 * The step reads its rows once to ask about them, then holds the answers while it compares them
 * again inside its transaction, so no disk is asked under the database's writer lock. A pair that
 * turns up only then counts as one file and is {@see missed()}, and the step runs again.
 */
final class SpellingAnswers
{
    /** @var array<string, bool> */
    private array $answers = [];

    private bool $held = false;

    private bool $missed = false;

    /**
     * @param \Closure(string): string $key {@see SameFileOnDisk::key()}.
     * @param \Closure(string, string): bool $isOneOnDisk {@see SameFileOnDisk::isOne()}.
     */
    public function __construct(
        private readonly \Closure $key,
        private readonly \Closure $isOneOnDisk,
    ) {}

    /** Lets the next comparisons ask the disk. */
    public function open(): void
    {
        $this->held = false;
        $this->missed = false;
    }

    /** Keeps the next comparisons to the answers there are. */
    public function hold(): void
    {
        $this->held = true;
    }

    /** Whether a comparison since {@see hold()} had no answer. */
    public function missed(): bool
    {
        return $this->missed;
    }

    /** Whether the two paths name one file. */
    public function isOne(string $first, string $second): bool
    {
        $first = PathNormalizer::normalize($first);
        $second = PathNormalizer::normalize($second);
        if ($first === $second) {
            return true;
        }
        if (($this->key)($first) !== ($this->key)($second)) {
            return false;
        }

        $pair = $first . "\0" . $second;
        if ($this->held && !isset($this->answers[$pair])) {
            $this->missed = true;

            return true;
        }

        return $this->answers[$pair] ??= ($this->isOneOnDisk)($first, $second);
    }

    /** Whether `$ancestor` is `$path` or a folder above it. */
    public function holds(string $ancestor, string $path): bool
    {
        $within = SameFileOnDisk::prefixAsDeepAs($ancestor, $path);

        return $within !== null && $this->isOne($ancestor, $within);
    }
}
