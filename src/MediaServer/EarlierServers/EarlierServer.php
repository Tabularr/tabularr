<?php

declare(strict_types=1);

namespace App\MediaServer\EarlierServers;

/**
 * What the app keeps about one server a media server connection reached before, by its own id:
 * the locks and episode order changes the app made there, the watch history saves of it, whether
 * Get Recent Changes from Managers and Servers holds a cursor of it, and whether a record of the app's watch writes is kept.
 */
final readonly class EarlierServer
{
    public function __construct(
        public string $serverId,
        public int $locks = 0,
        public int $orderChanges = 0,
        public int $saves = 0,
        public bool $cursor = false,
        public bool $writeLog = false,
    ) {}

    /** Whether anything is kept about it. */
    public function holdsAnything(): bool
    {
        return $this->locks > 0 || $this->orderChanges > 0 || $this->saves > 0 || $this->cursor || $this->writeLog;
    }

    /** @return array{server_id: string, locks: int, order_changes: int, saves: int, cursor: bool, write_log: bool} */
    public function toArray(): array
    {
        return [
            'server_id'     => $this->serverId,
            'locks'         => $this->locks,
            'order_changes' => $this->orderChanges,
            'saves'         => $this->saves,
            'cursor'        => $this->cursor,
            'write_log'     => $this->writeLog,
        ];
    }
}
