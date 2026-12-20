<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Connections\Registry\ScanRequests;

/**
 * The menu of Scan Requests in the connection dialog, whose every choice says under its name what
 * it does for the chosen service.
 *
 * A media server is asked to scan a folder and a media manager to rescan a title, so the two read
 * apart, and each sentence names the service. Setup's Scan Requests row sets every connection at
 * once, so it keeps sentences of its own.
 */
final class ScanRequestsWords
{
    /**
     * The choices of each connection type that takes scan requests, in the catalog's order.
     *
     * @return array<string, list<array{value: string, label: string, description: string}>>
     */
    public static function optionsByType(): array
    {
        $options = [];
        foreach (array_keys(ConnectionTypeCatalog::scanRequestDefaults()) as $type) {
            $options[$type] = array_map(
                static fn(ScanRequests $choice): array => ['value' => $choice->value, 'label' => $choice->label(), 'description' => self::description($choice, $type)],
                ScanRequests::cases(),
            );
        }

        return $options;
    }

    private static function description(ScanRequests $choice, string $type): string
    {
        $service = ConnectionTypeCatalog::label($type);
        if (ConnectionRole::forType($type) === ConnectionRole::MediaManager) {
            return match ($choice) {
                ScanRequests::Off => 'Asks for no rescan, so ' . $service . ' finds a change only when it rescans the title itself.',
                ScanRequests::App => 'Covers moves, renames, deletes, task output, folder path updates, and trashed files.',
                ScanRequests::All => 'Also covers changed files a library scan finds that ' . $service . ' has not listed.',
            };
        }

        return match ($choice) {
            ScanRequests::Off => 'Asks for no scan, so ' . $service . ' shows a change only after a scan of its own.',
            ScanRequests::App => 'Covers moves, renames, deletes, and task output.',
            ScanRequests::All => 'Also covers the changes from outside Tabularr that a library scan finds, when the scan changes videos, audio, or subtitles in 25 of its folders or fewer.',
        };
    }
}
