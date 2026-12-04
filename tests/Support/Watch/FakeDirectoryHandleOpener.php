<?php

declare(strict_types=1);

namespace Tests\Support\Watch;

use App\Library\Watch\DirectoryHandleOpener;

/** Hands out prepared answers, one batch per call to `answers()`. */
final class FakeDirectoryHandleOpener implements DirectoryHandleOpener
{
    /** @var list<list<array{handle: int, error: int}>> */
    public array $batches = [];

    public bool $starts = true;

    /** @var list<list<string>> */
    public array $started = [];

    public int $stops = 0;

    /** @var list<float> */
    public array $timeouts = [];

    /** @param list<array{handle: int, error: int}> ...$batches */
    public static function answering(array ...$batches): self
    {
        $opener = new self();
        $opener->batches = array_values($batches);

        return $opener;
    }

    #[\Override]
    public function start(array $paths): bool
    {
        $this->started[] = $paths;

        return $this->starts;
    }

    #[\Override]
    public function answers(float $timeoutSeconds): array
    {
        $this->timeouts[] = $timeoutSeconds;

        return array_shift($this->batches) ?? [];
    }

    #[\Override]
    public function isPending(): bool
    {
        return $this->batches !== [];
    }

    #[\Override]
    public function stop(): void
    {
        $this->stops++;
    }
}
