<?php

declare(strict_types=1);

namespace App\MediaServer\WatchHistory;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;

/**
 * The media servers whose watch history can be read now, and the reason none can when none can.
 *
 * {@see WatchHistoryServers} lists its servers through this class, and the Backups page asks it
 * whether to offer Save Watch History, so the button in the section header and the dialog it
 * opens always agree about which servers there are.
 */
final class WatchHistoryReach
{
    public function __construct(
        private readonly MediaServerWatchHistories $histories,
        private readonly ConnectionRegistry $connections,
    ) {}

    /** @return list<Connection> every enabled media server that can be asked, in their stored order */
    public function usable(): array
    {
        return array_values(array_filter(
            $this->connections->getEnabledConnections(),
            fn(Connection $connection): bool => $connection->isUsable() && $this->histories->forType($connection->type) !== null,
        ));
    }

    /**
     * Why no watch history can be saved now, as a sentence a person reads, or '' when a media
     * server can be asked. A server that is added but off is named, so the sentence says which
     * connection to turn on rather than to add one that is already there.
     */
    public function unavailableReason(): string
    {
        if ($this->usable() !== []) {
            return '';
        }
        $added = array_values(array_filter(
            $this->connections->getConnections(),
            fn(Connection $connection): bool => $this->histories->forType($connection->type) !== null,
        ));
        $page = 'the ' . NameMark::of(SettingsPath::Connections->value) . ' page';
        $off = array_values(array_filter($added, static fn(Connection $connection): bool => !$connection->enabled));
        if ($off !== []) {
            return 'Turn on ' . ListWords::joined(self::names($off), 'or') . ' on ' . $page . ' first.';
        }
        if ($added !== []) {
            return 'Give ' . ListWords::joined(self::names($added), 'or') . ' its address and API key on ' . $page . ' first.';
        }

        return 'Add ' . ListWords::joined(array_map(ConnectionTypeCatalog::label(...), $this->histories->types()), 'or') . ' on ' . $page . ' first.';
    }

    /**
     * @param list<Connection> $connections
     * @return list<string>
     */
    private static function names(array $connections): array
    {
        return array_map(static fn(Connection $connection): string => $connection->name, $connections);
    }
}
