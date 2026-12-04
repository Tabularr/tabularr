<?php

declare(strict_types=1);

namespace App\MetadataProvider;

use App\Config\Registry\ProviderAvailability;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionRole;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\ServedConnection;
use App\MetadataProvider\Repositories\MetadataProviderOwedFetchRepository;

/**
 * Which metadata provider connections a save of connections turned on, so each one owes every
 * title it holds no answer for.
 *
 * A plain scan's provider pass covers the titles that scan found and the owed list, so a title
 * found while TMDB or TheTVDB was off, or before it was added, was never in a pass of it, and the
 * scans after it turned on had nothing to do for it. A provider that becomes usable in a save,
 * because Setup or the Connections page added it, turned it back on, or gave it a key, or because
 * a restore or a settings file brought it, owes each such title, and the next scan that covers
 * the title asks the provider about it and searches by name for it when no source names it. See
 * docs/LIBRARY_SCAN_CONTRACT.md "A metadata provider turned on after a scan".
 *
 * The connections ride in the save bracket's list of {@see ServedConnection}, as entries that
 * serve no library and are not media servers, so {@see \App\Library\Libraries\LibraryConnectionServing}
 * passes over them and a restore parks them with the rest.
 */
class ProvidersTurnedOn
{
    public function __construct(
        private readonly ProviderAvailability $availability,
        private readonly ConnectionRepository $connections,
        private readonly MetadataProviderOwedFetchRepository $owed,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Each metadata provider connection that can answer now, as an entry of the save bracket.
     *
     * @return list<ServedConnection>
     */
    public function usable(): array
    {
        $usable = [];
        foreach ($this->availability->usableConnections() as $connection) {
            if (ConnectionRole::forType($connection->type) !== ConnectionRole::MetadataProvider) {
                continue;
            }
            $id = $this->connections->getIdByConfigKey($connection->id)->log($this->resultHandler, __METHOD__);
            $usable[] = new ServedConnection($connection->id, $id->isSuccess() ? $id->getValue() : 0, $connection->type, [], false);
        }

        return $usable;
    }

    /**
     * Owes each connection that can answer now and could not in `$before` every movie and series
     * title it holds no answer for, and returns the types of those connections, once each.
     *
     * @param list<ServedConnection> $before
     * @return list<string>
     */
    public function oweTurnedOn(array $before): array
    {
        $types = [];
        foreach ($this->usable() as $connection) {
            if (self::wasUsable($connection, $before)) {
                continue;
            }
            if ($connection->id > 0) {
                $owed = $this->owed->oweUnanswered($connection->id)->log($this->resultHandler, __METHOD__);
                if ($owed->isSuccess()) {
                    $this->logger->info(
                        'The metadata provider ' . $connection->key . ' was turned on, so it owes the ' . $owed->getValue() . ' movie and series titles it held no answer for, and the next scan that covers each asks it.',
                        LogCategory::forClass(self::class),
                    );
                }
            }
            $types[$connection->type] = true;
        }

        return array_keys($types);
    }

    /** @param list<ServedConnection> $before */
    private static function wasUsable(ServedConnection $connection, array $before): bool
    {
        foreach ($before as $earlier) {
            if ($earlier->key === $connection->key && $earlier->type === $connection->type && !$earlier->server && $earlier->libraries === []) {
                return true;
            }
        }

        return false;
    }
}
