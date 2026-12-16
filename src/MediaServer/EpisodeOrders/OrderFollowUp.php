<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

/**
 * A series whose order Set Episode Order set while the server still showed some of its files as
 * before, which Finish Media Server Reads reads again until the server shows each of them as its
 * list of the order gives it, or until its last read. A follow-up is stopped when two reads in a row
 * found the same files waiting, so the series' card counts the files rather than say the server is
 * still applying the order, while the later reads still look for them.
 */
final readonly class OrderFollowUp
{
    /**
     * @param int $connectionId The connection's row id.
     * @param string $serverId The id the server gave itself.
     * @param string $guid The show's GUID at the server, which the series' kept change is kept under.
     * @param int $reads How many follow-up reads were made.
     * @param list<OrderWaitingFile> $waiting The files the server did not show as its list gives them yet.
     * @param string $outcomeRest What the run said of the series besides the files that wait, such as the marks it put back.
     * @param string $outcomeKind The kind of that outcome, {@see OrderOutcome::GOOD}, {@see OrderOutcome::WARNING}, or ''.
     * @param int $setAt When the order was set, as a Unix time, 0 where the caller did not read it.
     * @param bool $stopped Whether the last read found the same files waiting as the read before it.
     * @param int $owedAt When the next owed read falls due, as a Unix time, while the series is read
     *        again before it at a time of {@see \App\Config\SettingsRegistry::MEDIASERVER_ORDER_FOLLOW_UP_BETWEEN_READS_SECONDS},
     *        and 0 when the next read is the owed one.
     */
    public function __construct(
        public int $connectionId,
        public int $titleId,
        public string $serverId,
        public string $guid,
        public int $reads,
        public array $waiting,
        public string $outcomeRest,
        public string $outcomeKind,
        public int $setAt = 0,
        public bool $stopped = false,
        public int $owedAt = 0,
    ) {}

    /** Whether this read comes between two owed reads, so it counts no owed read. */
    public function readsBetween(int $now): bool
    {
        return $this->owedAt > $now;
    }
}
