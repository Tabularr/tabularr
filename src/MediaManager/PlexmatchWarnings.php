<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;

/**
 * Says which connected media managers replace the app's `.plexmatch` files. Sonarr's Plex metadata
 * is off by default, and when it is on Sonarr writes its own at its next refresh of the series.
 */
class PlexmatchWarnings
{
    public function __construct(
        private readonly PlexmatchConsumers $consumers,
        private readonly ConnectionRegistry $connections,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * A sentence for each of them. One that does not answer is left out, because nothing is known
     * of it.
     *
     * @return list<string>
     */
    public function all(): array
    {
        $warnings = [];
        foreach ($this->connections->getEnabledConnections() as $connection) {
            $consumer = $connection->isUsable() ? $this->consumers->forType($connection->type) : null;
            $writes = $consumer?->writesPlexmatch($connection)->log($this->resultHandler, __METHOD__);
            if ($writes !== null && $writes->isSuccess() && $writes->getValue()) {
                $warnings[] = sprintf(
                    '%s writes .plexmatch files too, and replaces Tabularr\'s at its next refresh. Turn Series Plex Match File off in %s under ' . SettingsPath::of('Settings', 'Metadata') . '.',
                    $connection->name,
                    ConnectionTypeCatalog::label($connection->type),
                );
            }
        }

        return $warnings;
    }
}
