<?php

declare(strict_types=1);

namespace App\Connections\Bazarr;

use App\Config\Model\MediaKind;
use App\Connections\Registry\ApiKeyLocation;
use App\Connections\Registry\ConnectionModule;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Core\Utils\SettingsPath;

/**
 * The Bazarr adapter's connection type, a subtitle manager that downloads subtitles for the
 * series of one Sonarr and the movies of one Radarr.
 *
 * Bazarr's API answers in the same shape from 1.5.4 to 1.6, which is what this adapter reads.
 * docs/SUBTITLE_MANAGER_CONNECTIONS.md describes the role.
 */
final class BazarrModule implements ConnectionModule
{
    public static function descriptors(): array
    {
        return [
            new ConnectionTypeDescriptor(
                'bazarr',
                ConnectionRole::SubtitleManager,
                'Bazarr',
                6767,
                'bazarr',
                null,
                // Bazarr 1.6.1 moved General under Application, and the old address leads there,
                // so one link opens the key's page in both while the hint names both paths.
                apiKeyLocation: new ApiKeyLocation(
                    SettingsPath::of('Settings', 'Application', 'General', 'Security', 'API Key'),
                    '/settings/general',
                    SettingsPath::of('Settings', 'General', 'Security', 'API Key'),
                    'before 1.6.1',
                ),
                followsKinds: [MediaKind::Series, MediaKind::Movie],
            ),
        ];
    }

    public static function services(): array
    {
        return [
            BazarrConnectionTester::class,
            BazarrDetector::class,
            BazarrDownloadHistory::class,
            BazarrFollowedManagers::class,
            BazarrSubtitleHistory::class,
            BazarrSubtitleRejection::class,
            BazarrSubtitleResync::class,
            BazarrWebhookSetup::class,
        ];
    }
}
