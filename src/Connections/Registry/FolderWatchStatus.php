<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Core\Utils\NameMark;

/** Whether the media server monitors the folders bound to its connection. */
enum FolderWatchStatus: string
{
    case Yes = 'yes';
    case Some = 'some';
    case No = 'no';
    case Unknown = 'unknown';

    /**
     * The changes this server misses, empty when it misses none. It is measured over the
     * library paths bound to the connection, the only paths its scan requests can name.
     *
     * @param string $example the change from outside Tabularr it names, from {@see ScanRequests::importExample()}
     */
    public function warning(ScanRequests $requests, string $example): string
    {
        return $this->warningFor($requests, 'this server', 'It', $example);
    }

    /**
     * The same warning with the server named, which Setup's choices for every connection give
     * for each server that would miss changes, as in "New and moved files stay unknown to Plex
     * until its next scan. Plex does not watch the folders of its library paths, and Scan
     * Requests is Off."
     *
     * @param string $example the change from outside Tabularr it names, from {@see ScanRequests::importExample()}
     */
    public function namedWarning(ScanRequests $requests, string $server, string $example): string
    {
        return $this->warningFor($requests, $server, $server, $example);
    }

    /** Whether this server misses changes under the choice, which every warning text follows. */
    private function misses(ScanRequests $requests): bool
    {
        return $requests !== ScanRequests::All && ($this === self::Some || $this === self::No);
    }

    /**
     * @param string $object how the first sentence names the server
     * @param string $subject how the second sentence starts with it
     */
    private function warningFor(ScanRequests $requests, string $object, string $subject, string $example): string
    {
        if (!$this->misses($requests)) {
            return '';
        }
        $folders = $this === self::Some ? 'some of the folders of its library paths' : 'the folders of its library paths';

        return $requests === ScanRequests::App
            ? 'Files added or moved outside Tabularr, ' . $example . ', stay unknown to ' . $object . ' until its next scan. ' . $subject . ' does not watch ' . $folders . NameMark::fromStars(', and *Scan Requests* covers only Tabularr\'s changes.')
            : 'New and moved files stay unknown to ' . $object . ' until its next scan. ' . $subject . ' does not watch ' . $folders . NameMark::fromStars(', and *Scan Requests* is *Off*.');
    }

    /**
     * The same warning as a short line, empty when this server misses nothing. The Connections
     * table shows it under the choice, with {@see self::tip()} as its hover.
     */
    public function note(ScanRequests $requests): string
    {
        return match (true) {
            !$this->misses($requests) => '',
            $requests === ScanRequests::App => 'Misses files from outside Tabularr',
            default => 'Misses new and moved files',
        };
    }

    /**
     * The same warning in one sentence that fits a hover, empty when this server misses
     * nothing.
     */
    public function tip(ScanRequests $requests): string
    {
        if (!$this->misses($requests)) {
            return '';
        }
        $watched = $this === self::Some ? 'only some of its folders' : 'none of its folders';
        $missed = $requests === ScanRequests::App ? 'files from outside Tabularr' : 'new and moved files';

        return 'This server watches ' . $watched . ', so ' . $missed . ' wait for its next scan.';
    }

    /**
     * Every warning by Scan Requests choice and then by status, for the connection dialog.
     *
     * @param string $example the change from outside Tabularr they name, from {@see ScanRequests::importExample()}
     * @return array<string, array<string, string>>
     */
    public static function warningsByChoice(string $example): array
    {
        $warnings = [];
        foreach ([ScanRequests::Off, ScanRequests::App] as $requests) {
            foreach ([self::No, self::Some] as $status) {
                $warnings[$requests->value][$status->value] = $status->warning($requests, $example);
            }
        }
        return $warnings;
    }
}
