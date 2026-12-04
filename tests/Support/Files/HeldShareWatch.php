<?php

declare(strict_types=1);

namespace Tests\Support\Files;

use App\Core\Files\ShareWatch;

/**
 * A {@see ShareWatch} a test finishes by hand: waiting until {@see answer()} or {@see giveUp()}.
 * `$ended` says whether its owner ended it. Each has a pid of its own, as each child does.
 */
final class HeldShareWatch implements ShareWatch
{
    private static int $lastPid = 100_000;

    public bool $ended = false;

    public readonly int $pid;

    public function __construct()
    {
        $this->pid = ++self::$lastPid;
    }

    /** Whether the child would still run: it has neither had its answers nor been ended. */
    public function running(): bool
    {
        return !$this->ended && $this->state === null;
    }

    private ?bool $state = null;

    /** The share answered. */
    public function answer(): void
    {
        $this->state = true;
    }

    /** The child stopped waiting without an answer. */
    public function giveUp(): void
    {
        $this->state = false;
    }

    #[\Override]
    public function poll(): ?bool
    {
        return $this->ended ? false : $this->state;
    }

    #[\Override]
    public function end(): void
    {
        $this->ended = true;
    }

    #[\Override]
    public function pid(): int
    {
        return $this->pid;
    }
}
