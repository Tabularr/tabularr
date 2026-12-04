<?php

declare(strict_types=1);

namespace App\Library\RecentChanges;

/**
 * The titles the changes of one part name so far, counted as a feed reads its pages, so a media
 * server's part ends once it names {@see $most} titles.
 *
 * A title is the title folder a reported file belongs to, which `$titleOf` finds, and a file no
 * library holds names no title. A part stops only between two pages, so it can name one page's
 * worth of titles more than `$most`.
 */
final class ChangedTitles
{
    /** @var array<string, true> */
    private array $titles = [];

    /**
     * @param int $most the titles after which the part ends
     * @param \Closure(string): ?string $titleOf the title folder of a file the service reported, or null when no library holds it
     */
    public function __construct(
        public readonly int $most,
        private readonly \Closure $titleOf,
    ) {}

    /** @param list<ConnectionChange> $changes */
    public function add(array $changes): void
    {
        foreach ($changes as $change) {
            foreach ([...$change->present, ...$change->gone] as $path) {
                $title = ($this->titleOf)($path);
                if ($title !== null) {
                    $this->titles[$title] = true;
                }
            }
        }
    }

    public function count(): int
    {
        return count($this->titles);
    }

    public function reachedMost(): bool
    {
        return count($this->titles) >= $this->most;
    }
}
