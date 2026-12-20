<?php

declare(strict_types=1);

namespace App\Library\TitleTags\State;

use App\Core\Utils\DbClock;

/**
 * The connections one run could not send its tag changes to, with whether each of them gave the
 * sends no answer, which {@see TitleTagSender} fills in as it drains. A send keeps only the words of
 * its failure, so the run that made it notes here what kind of failure it was.
 */
final class UnansweredSends
{
    /** @var array<int, string|null> when the first send met no answer, by connection row id, or null when a send failed for another reason */
    private array $byConnection = [];

    /** Notes that sends to the connection failed, and whether every one of them met no answer. */
    public function note(int $connectionId, bool $unanswered): void
    {
        if (!$unanswered) {
            $this->byConnection[$connectionId] = null;
        } elseif (!array_key_exists($connectionId, $this->byConnection)) {
            $this->byConnection[$connectionId] = DbClock::now();
        }
    }

    /**
     * When the first send to the connection met no answer, as a {@see DbClock} time, or null when a
     * send failed for another reason or none was made.
     */
    public function metAt(int $connectionId): ?string
    {
        return $this->byConnection[$connectionId] ?? null;
    }
}
