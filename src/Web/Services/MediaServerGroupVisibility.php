<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\Model\MetadataSource;
use App\Config\Registry\ProviderAvailability;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\DetailsKept;
use App\Core\Utils\ListWords;
use App\MediaServer\MediaServerService;
use App\MediaServer\Support\MediaServerColumnGroups;
use App\MetadataProvider\Support\MetadataProviderColumnGroups;
use App\Nfo\Source\NfoColumnGroups;

/**
 * Reports whether an external source group has a usable connection.
 *
 * Presentation code annotates group lists with the result. MediaFilterRuleResolver and
 * StyleEvaluator suspend rules on unavailable sources without changing stored presets.
 * Media manager groups require any usable media manager, and the Season / Disc and Episode / Track
 * groups one whose library holds seasons or discs, as Sonarr's and Lidarr's do. While one manager is
 * usable and another enabled one is not, {@see unusableConnections()} names the other, whose files
 * read none of the group's values. Media server and metadata provider
 * groups require a connection of their own type, and NFO groups a library path that reads its NFO
 * files. A metadata provider's Details group requires a connection of its type that keeps
 * Detailed details, which {@see DetailsKept::SETTING} sets.
 */
final class MediaServerGroupVisibility implements SourceGroupVisibility
{
    /** The media manager groups that only a library of seasons or discs fills. */
    private const array VOLUME_GROUPS = ['mediamanager_volume', 'mediamanager_entry'];

    public function __construct(private readonly ProviderAvailability $providerAvailability) {}

    /**
     * The services with at least one usable connection.
     *
     * @return list<MediaServerService>
     */
    public function connectedServices(): array
    {
        return array_map(MediaServerService::from(...), $this->providerAvailability->mediaServerTypes());
    }

    /**
     * Whether `$groupKey` has every connection it needs.
     *
     * Groups unrelated to a media manager or a media server are always available.
     */
    public function isGroupVisible(string $groupKey): bool
    {
        if (in_array($groupKey, self::VOLUME_GROUPS, true)) {
            return $this->providerAvailability->hasMediaManagerWithVolumes();
        }
        if (str_starts_with($groupKey, 'mediamanager_')) {
            return $this->providerAvailability->hasMediaManager();
        }
        $provider = MetadataProviderColumnGroups::parse($groupKey);
        if ($provider !== null && $provider['grain'] === MetadataProviderColumnGroups::DETAILS) {
            return $this->providerAvailability->keepsDetails($provider['type']);
        }
        if ($provider !== null) {
            return $this->providerAvailability->hasConnectionType($provider['type']);
        }
        if (NfoColumnGroups::isGroup($groupKey)) {
            return $this->providerAvailability->has(MetadataSource::from(MetadataSource::NFO));
        }

        $parsed = MediaServerColumnGroups::parse($groupKey);
        if ($parsed === null) {
            return true;
        }

        return in_array($parsed['service'], $this->connectedServices(), true);
    }

    /**
     * The enabled media managers that cannot be used while another one keeps the group visible,
     * each named as Settings, Connections names it. A Season / Disc or Episode / Track group names
     * only the managers whose library holds seasons or discs, because no other one has its rows.
     */
    public function unusableConnections(string $groupKey): array
    {
        if (!str_starts_with($groupKey, 'mediamanager_') || !$this->isGroupVisible($groupKey)) {
            return [];
        }
        $types = in_array($groupKey, self::VOLUME_GROUPS, true)
            ? ProviderAvailability::mediaManagerTypesWithVolumes()
            : ConnectionRole::MediaManager->types();
        $names = [];
        foreach ($this->providerAvailability->unusableConnections($types) as $connection) {
            $name = trim($connection->name);
            $names[$connection->id] = $name !== '' ? $name : (ConnectionTypes::find($connection->type)->label ?? $connection->type);
        }

        return $names;
    }

    /**
     * Marks every group with its current connection availability.
     *
     * @param array<int, array<string, mixed>> $groups
     * @return array<int, array<string, mixed>>
     */
    public function annotateGroupList(array $groups, string $keyField): array
    {
        return array_map(
            function (array $group) use ($keyField): array {
                $key = $group[$keyField] ?? null;
                if (!is_string($key)) {
                    $group['available'] = true;
                    return $group;
                }

                $group['available'] = $this->isGroupVisible($key);
                $requiredConnection = self::requiredConnectionLabel($key);
                if ($requiredConnection !== null) {
                    $group['required_connection'] = $requiredConnection;
                }
                // NFO files are a library path's to read, so no connection brings them.
                if (NfoColumnGroups::isGroup($key)) {
                    $group['needs_nfo_path'] = true;
                }
                // A setting of the connection brings a Details group, so the builders say which
                // one rather than asking for a connection that may already exist.
                $setting = self::requiredSetting($key);
                if ($setting !== null) {
                    $group['unavailable_title'] = $setting['title'];
                    $group['unavailable_until'] = $setting['until'];
                }

                return $group;
            },
            $groups,
        );
    }

    /**
     * The sentences that say which setting brings a group, or null for a group a connection
     * brings by itself. `title` is the grayed source's sentence, and `until` the clause a
     * builder's warning ends with.
     *
     * @return array{title: string, until: string}|null
     */
    public static function requiredSetting(string $groupKey): ?array
    {
        if (!MetadataProviderColumnGroups::isDetails($groupKey)) {
            return null;
        }
        $label = MetadataProviderColumnGroups::typeLabel(MetadataProviderColumnGroups::parse($groupKey)['type'] ?? '');

        return ['title' => DetailsKept::bringsDetailsSentence($label), 'until' => DetailsKept::detailsUntilClause($label)];
    }

    /**
     * Why nothing of a group can be read, as a sentence without its full stop: that no
     * connection of the provider keeps Detailed details for a Details group, and
     * {@see missingSentence()} for any other.
     */
    public static function missingGroupSentence(string $groupKey): ?string
    {
        if (MetadataProviderColumnGroups::isDetails($groupKey)) {
            return DetailsKept::missingSentence(MetadataProviderColumnGroups::typeLabel(MetadataProviderColumnGroups::parse($groupKey)['type'] ?? ''));
        }
        $label = self::requiredConnectionLabel($groupKey);

        return $label === null ? null : self::missingSentence($label);
    }

    /** Why nothing of a source can be read, by the name {@see requiredConnectionLabel()} gives it. */
    public static function missingSentence(string $label): string
    {
        return $label === MetadataSource::from(MetadataSource::NFO)->label()
            ? 'No library path reads NFO files'
            : $label . ' is not connected';
    }

    /** Returns the connection name required by an external source group. */
    public static function requiredConnectionLabel(string $groupKey): ?string
    {
        if (in_array($groupKey, self::VOLUME_GROUPS, true)) {
            return ListWords::joined(array_map(
                static fn(string $type): string => ConnectionTypes::find($type)->label ?? $type,
                ProviderAvailability::mediaManagerTypesWithVolumes(),
            ), 'or');
        }
        if (str_starts_with($groupKey, 'mediamanager_')) {
            return 'Media Manager';
        }
        $provider = MetadataProviderColumnGroups::parse($groupKey);
        if ($provider !== null) {
            return MetadataProviderColumnGroups::typeLabel($provider['type']);
        }
        if (NfoColumnGroups::isGroup($groupKey)) {
            return MetadataSource::from(MetadataSource::NFO)->label();
        }

        $parsed = MediaServerColumnGroups::parse($groupKey);

        return $parsed === null ? null : $parsed['service']->label();
    }
}
