<?php

declare(strict_types=1);

namespace App\MediaServer\WatchHistory\PutBack;

/** One saved watch history with the renames made since. */
final readonly class WatchPutBackPart
{
    /**
     * @param list<string> $shown The files the server listed when the history was saved.
     * @param list<array{0: string, 1: string}> $moves Each rename's two paths, in their order.
     * @param bool $changed Whether the server was told something else that moves marks.
     * @param list<string> $without The series of the save that are put back, or whose marks a later save holds, by the server's id.
     * @param bool $done Whether the save was put back, or given up, while another save of the run waits for its server.
     */
    public function __construct(
        public string $connectionKey,
        public string $save,
        public array $shown,
        public array $moves,
        public bool $changed = false,
        public array $without = [],
        public bool $done = false,
    ) {}

    /** Whether anything moved the marks the save holds, and they are not put back yet. */
    public function owes(): bool
    {
        return !$this->done && ($this->changed || $this->moves !== []);
    }

    /** Where the file that was at a path when the history was saved is now. */
    public function now(string $path): string
    {
        foreach ($this->moves as [$from, $to]) {
            if ($path === $from) {
                $path = $to;
            }
        }

        return $path;
    }

    /** @return list<string> The names the server's files have no more. */
    public function left(): array
    {
        return array_values(array_diff(array_column($this->moves, 0), $this->expected()));
    }

    /** @return list<string> The files the server listed then, where they are now. */
    public function expected(): array
    {
        return array_values(array_unique(array_map($this->now(...), $this->shown)));
    }
}
