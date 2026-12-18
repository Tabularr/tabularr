<?php

declare(strict_types=1);

namespace App\Config\Registry;

use App\Config\Model\MediaKindGrain;
use App\Config\Model\MetadataSource;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionNeed;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\MissingApiKeyText;

/**
 * The single answer to which external providers this install has.
 *
 * The question is asked in many places: the library action menus, the scan phase plan, the
 * metadata priority list, the version-tag settings page, the column and filter builder
 * groups, and the Media Table scan menu. Answering it independently at each one gives
 * four incompatible rules. Most menus, and the JavaScript copy in `service-icons.js`, read
 * `enabled` alone. The scan planner reads `enabled` plus an address plus a non-empty
 * api_key. The connection health check reads {@see Connection::hasUsableApiKey()}. And the
 * two path dropdowns on Settings, Libraries read nothing at all, so a disabled Sonarr is
 * still offered as a path's manager.
 *
 * Those rules disagree in both directions. An enabled connection with a blank credential
 * shows up in every menu while the scan checklist drops its phase without a word, so the
 * app offers a Get Latest from Plex that plans no Plex work, and a `replace-me` placeholder
 * does the reverse. {@see Connection::isUsable()} is the one rule, and this class is the
 * one reader of it.
 *
 * Every read goes through {@see ConnectionRegistry}, which loads the stored connections through
 * {@see \App\Core\Cache\VersionedCache} under
 * {@see \App\Core\Cache\CacheNamespace::CONFIG_CONNECTIONS}, bumped by
 * {@see \App\Library\Services\LibrariesAndConnectionsSave::saveConnections()} and its siblings.
 * Adding or removing a connection therefore reaches every FrankenPHP worker on its next
 * request, and this class inherits that.
 *
 * That is why it holds no state of its own. It is resolved as a shared singleton instance,
 * so a memoized `$this->sources` would freeze the first configuration a worker ever saw and
 * outlive every later edit, which is the failure {@see ConnectionRegistry}'s own docblock
 * describes. Each call re-asks, and the work is an array filter over an already-resident
 * set rather than a load.
 */
final class ProviderAvailability
{
    public function __construct(
        private readonly ConnectionRegistry $connectionRegistry,
        private readonly ?LibraryRegistry $libraryRegistry = null,
    ) {}

    /**
     * Whether this install can get data from `$source` at all.
     *
     * MediaInfo is always available. It reads the files themselves, so it has no connection
     * to be missing. See {@see MetadataSource::needsConnection()}. NFO files are available once a
     * library path reads them.
     */
    public function has(MetadataSource $source): bool
    {
        if ($source->value === MetadataSource::NFO) {
            return $this->nfoPaths()['reading'] > 0;
        }
        if (!$source->needsConnection()) {
            return true;
        }

        foreach ($source->connectionTypes() as $type) {
            if ($this->hasConnectionType($type)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether every group of `$need` has a usable connection, which is the one answer to "what
     * does this need, and is it connected" for a task on Run Task, a schedule on System Schedules,
     * a feature on Setup's Features step, a notification event, and a row of Setup. A need of
     * nothing is met.
     */
    public function meets(ConnectionNeed $need): bool
    {
        return $this->unservedTypes($need) === [];
    }

    /**
     * What a page says where the work lives while `$need` is not met, such as "Needs a media
     * manager or media server", or an empty string when it is met. The work does not run while it
     * is not met, so it starts on its own once a connection is added. A connection that would meet
     * the need but holds no API key is named instead, as in `The connection "Plex" has no API
     * key`, because the need's sentence would tell a person who has the connection that they have
     * none, and Run Task names it the same way.
     */
    public function unmetSentence(ConnectionNeed $need): string
    {
        $unserved = $this->unservedTypes($need);
        if ($unserved === []) {
            return '';
        }
        $keyless = MissingApiKeyText::clause($this->keylessConnections($unserved));

        return $keyless !== '' ? ucfirst($keyless) : $need->sentence();
    }

    /**
     * The types of the first group of `$need` that no usable connection serves, or an empty list
     * when every group is served. Run Task names these on a refused task's tile.
     *
     * @return list<string>
     */
    public function unservedTypes(ConnectionNeed $need): array
    {
        foreach ($need->typeGroups() as $types) {
            foreach ($types as $type) {
                if ($this->hasConnectionType($type)) {
                    continue 2;
                }
            }

            return $types;
        }

        return [];
    }

    /** Whether at least one usable connection of this `connections.type` exists. */
    public function hasConnectionType(string $type): bool
    {
        return $this->usableConnections($type) !== [];
    }

    /**
     * Whether a usable connection of this `connections.type` keeps Detailed details, so the
     * provider's Details group has rows behind it. See {@see \App\Connections\Registry\DetailsKept}.
     */
    public function keepsDetails(string $type): bool
    {
        foreach ($this->usableConnections($type) as $connection) {
            if ($connection->keepsDetails()) {
                return true;
            }
        }

        return false;
    }

    /** Whether any media manager connection is usable. */
    public function hasMediaManager(): bool
    {
        foreach (ConnectionRole::MediaManager->types() as $type) {
            if ($this->hasConnectionType($type)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a usable media manager keeps seasons and episodes or discs and tracks, as Sonarr
     * and Lidarr do and Radarr does not, so the Season / Disc and Episode / Track groups of the
     * media managers have rows behind them.
     */
    public function hasMediaManagerWithVolumes(): bool
    {
        foreach (self::mediaManagerTypesWithVolumes() as $type) {
            if ($this->hasConnectionType($type)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The media manager types whose library holds titles of seasons or discs, in catalog order.
     *
     * @return list<string>
     */
    public static function mediaManagerTypesWithVolumes(): array
    {
        return array_values(array_filter(
            ConnectionRole::MediaManager->types(),
            static fn(string $type): bool => ConnectionTypes::find($type)?->libraryKind?->grain() === MediaKindGrain::VolumeAndEntry,
        ));
    }

    /**
     * Every metadata source with data behind it, in {@see MetadataSource} order.
     *
     * @return list<MetadataSource>
     */
    public function sources(): array
    {
        return array_values(array_filter(
            MetadataSource::cases(),
            fn(MetadataSource $source): bool => $this->has($source),
        ));
    }

    /**
     * {@see sources()} as plain strings, for the view payloads and the JavaScript
     * bootstrap that drive menu visibility.
     *
     * @return list<string>
     */
    public function sourceKeys(): array
    {
        return MetadataSource::toValues($this->sources());
    }

    /**
     * Usable connection count per metadata source, so the priority list can mark a source
     * the user cannot actually get data from.
     *
     * It is keyed by {@see MetadataSource} value, so sonarr, radarr and lidarr collapse
     * into the one `servarr` row the merge ranks. `mediainfo` is absent by construction,
     * because it has no connection type, and the priority list treats a missing connection
     * as a gap only where one is expected. `nfo` counts the library paths that read their NFO files.
     *
     * @return array<string, int>
     */
    public function counts(): array
    {
        $reading = $this->nfoPaths()['reading'];
        $counts = $reading > 0 ? [MetadataSource::NFO => $reading] : [];
        foreach ($this->usableConnections() as $connection) {
            $source = MetadataSource::forConnectionType(strtolower($connection->type));
            if ($source === null) {
                continue;
            }
            $counts[$source->value] = ($counts[$source->value] ?? 0) + 1;
        }

        return $counts;
    }

    /**
     * How many library paths read their NFO files, of all there are.
     *
     * @return array{reading: int, of: int}
     */
    public function nfoPaths(): array
    {
        $paths = ['reading' => 0, 'of' => 0];
        foreach ($this->libraryRegistry?->getLibraries() ?? [] as $library) {
            foreach ($library->paths as $path) {
                $paths['of']++;
                $paths['reading'] += $path->readsNfo() ? 1 : 0;
            }
        }

        return $paths;
    }

    /**
     * The media server types with a usable connection, in the catalog's order.
     *
     * @return list<string>
     */
    public function mediaServerTypes(): array
    {
        return array_values(array_filter(
            ConnectionRole::MediaServer->types(),
            fn(string $type): bool => $this->hasConnectionType($type),
        ));
    }

    /**
     * The distinct `connections.type` values this install can reach, for a consumer that
     * reasons in connection types rather than metadata sources, chiefly
     * {@see \App\Library\ValueObjects\ScanPlan::fromGates()}.
     *
     * A type that feeds no metadata, such as Tdarr, is included. This answers what is
     * reachable rather than what ranks in the merge, and a caller that cares only about
     * providers already ignores the rest.
     *
     * @return list<string>
     */
    public function connectionTypes(): array
    {
        $types = [];
        foreach ($this->usableConnections() as $connection) {
            $type = strtolower(trim($connection->type));
            if ($type !== '') {
                $types[$type] = true;
            }
        }

        return array_keys($types);
    }

    /**
     * The enabled connections of `$types` that hold no API key, in their stored order. A caller
     * with no usable connection names these, because "no connection is enabled" is untrue of them.
     *
     * @param list<string> $types `connections.type` values
     * @return list<Connection>
     */
    public function keylessConnections(array $types): array
    {
        return array_values(array_filter(
            $this->connectionRegistry->getEnabledConnections(),
            static fn(Connection $connection): bool => $connection->lacksApiKey()
                && in_array(strtolower(trim($connection->type)), $types, true),
        ));
    }

    /**
     * The enabled connections of `$types` that cannot be used, such as a Sonarr whose key is
     * blank, in their stored order. Its rows stay, and a reader that reads them per file, as a
     * media manager column does, reads none of them while it cannot be used.
     *
     * @param list<string> $types `connections.type` values
     * @return list<Connection>
     */
    public function unusableConnections(array $types): array
    {
        return array_values(array_filter(
            $this->connectionRegistry->getEnabledConnections(),
            static fn(Connection $connection): bool => !$connection->isUsable()
                && in_array(strtolower(trim($connection->type)), $types, true),
        ));
    }

    /**
     * The usable connections themselves, optionally narrowed to one `connections.type`,
     * in their stored order.
     *
     * It serves a caller that needs the connection rather than merely the fact that one
     * exists. {@see \App\Connections\Servarr\Services\FilenameLayoutPuller} pulls a naming format from
     * a Sonarr, and Settings, File Naming names the one it pulls from. Asking
     * {@see ConnectionRegistry::getEnabledConnections()} directly keeps a fifth copy of the
     * rule: with an enabled but keyless Sonarr those two offer a Pull button that can only
     * fail, next to a version-tag push button this class has already grayed out.
     *
     * Order matters as much as membership. `getEnabledConnections()[0]` is the first
     * enabled connection, which on an install whose first Sonarr is half-configured is a
     * connection the pull cannot use while a working one sits behind it. The first entry
     * here is the first one that can answer.
     *
     * @return list<Connection>
     */
    public function usableConnections(?string $type = null): array
    {
        $wanted = $type === null ? null : strtolower(trim($type));

        return array_values(array_filter(
            $this->connectionRegistry->getEnabledConnections(),
            static fn(Connection $connection): bool => $connection->isUsable()
                && ($wanted === null || strtolower(trim($connection->type)) === $wanted),
        ));
    }
}
