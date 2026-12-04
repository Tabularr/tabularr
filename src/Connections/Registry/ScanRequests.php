<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Core\Utils\ListWords;

/** The file changes a connection is asked to scan. */
enum ScanRequests: string
{
    case Off = 'off';
    case App = 'app';
    case All = 'all';

    public function label(): string
    {
        return match ($this) {
            self::Off => 'Off',
            self::App => "Tabularr's Changes",
            self::All => 'All Changes',
        };
    }

    public function includesAppChanges(): bool
    {
        return $this !== self::Off;
    }

    /**
     * The example of a change from outside Tabularr that the texts about Scan Requests give: a
     * file that a connected media manager imports, as in "such as files that Sonarr or Radarr
     * imports", with each app named once in the given order, or a file the person copies in
     * when no media manager is connected, so a text never names an app the person did not
     * connect. Setup's Scan Requests row, its folder watching warning, and the connection
     * dialog all read it here, so they say the same.
     *
     * @param list<string> $types the type of each connection, in the stored order and with repeats
     */
    public static function importExample(array $types): string
    {
        $importers = [];
        foreach ($types as $type) {
            if (ConnectionRole::forType($type) === ConnectionRole::MediaManager) {
                $importers[ConnectionTypeCatalog::label($type)] = true;
            }
        }

        return $importers === []
            ? 'such as files that you copy into a library yourself'
            : 'such as files that ' . ListWords::joined(array_keys($importers), 'or') . ' imports';
    }
}
