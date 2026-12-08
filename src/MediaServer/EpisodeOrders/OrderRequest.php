<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

/** What one run of Set Episode Order in Media Servers is asked for. */
final readonly class OrderRequest
{
    /**
     * @param array<int, OrderWish> $wishes The order each series is to follow, by title.
     * @param bool $save Whether every account's watch history of the series is saved first.
     * @param bool $putBack Whether the marks a change moved are put back from that save.
     * @param bool $dryRun Whether it only says what it would do.
     * @param list<int> $preserve The titles whose watch history is saved and put back, every one of
     *                            `$wishes` when empty. The dialog names only those whose change can move it.
     */
    public function __construct(
        public array $wishes,
        public bool $save,
        public bool $putBack,
        public bool $dryRun = false,
        public array $preserve = [],
    ) {}

    /** Whether the watch history of a title is saved before its change, and put back after it where that is asked. */
    public function preserves(int $titleId): bool
    {
        return $this->save && ($this->preserve === [] || in_array($titleId, $this->preserve, true));
    }
}
