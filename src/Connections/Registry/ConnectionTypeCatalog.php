<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Config\Model\MediaKind;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;

/**
 * The connection types the Add/Edit Connection dialog offers, with the port each one
 * usually listens on.
 *
 * Every answer comes from the type's descriptor in {@see ConnectionTypes}, which the
 * connection card also reads. A list written out in the view goes stale, and a connection
 * whose type is missing from it cannot be edited, because opening the dialog selects a type
 * the list does not hold.
 *
 * Choosing a type fills its default port only when the field is empty or still holds
 * the previous type's default. A port the user types stays unchanged.
 */
final class ConnectionTypeCatalog
{
    /**
     * Every connection type in module order, which is also the order each kind's page of
     * the connection dialog lists its own.
     *
     * @return list<array{value: string, label: string, port: int}>
     */
    public static function all(): array
    {
        $out = [];
        foreach (ConnectionTypes::all() as $descriptor) {
            $out[] = [
                'value' => $descriptor->type,
                'label' => $descriptor->label,
                'port'  => $descriptor->defaultPort,
            ];
        }

        return $out;
    }

    /**
     * One default port per type, for the browser to fill in once a type is chosen.
     *
     * @return array<string, int>
     */
    public static function defaultPorts(): array
    {
        $ports = [];
        foreach (self::all() as $type) {
            $ports[$type['value']] = $type['port'];
        }

        return $ports;
    }

    /**
     * The port a connection of this type listens on when its config.json entry names none,
     * or null for a type no module declares.
     */
    public static function defaultPort(string $type): ?int
    {
        return ConnectionTypes::find($type)?->defaultPort;
    }

    /** The type's fixed internet base URL, or null for a type the user gives an address. */
    public static function fixedBaseUrl(string $type): ?string
    {
        return ConnectionTypes::find(strtolower(trim($type)))?->fixedBaseUrl;
    }

    /**
     * The types with a fixed base URL, whose dialog asks for no address, each with its label
     * and whether it needs a key of the user's own because this build carries none.
     *
     * @return array<string, array{label: string, needs_own_key: bool}>
     */
    public static function fixedBaseUrlTypes(): array
    {
        $types = [];
        foreach (ConnectionTypes::all() as $descriptor) {
            if ($descriptor->fixedBaseUrl !== null) {
                $types[$descriptor->type] = ['label' => $descriptor->label, 'needs_own_key' => $descriptor->apiKeyUse === ApiKeyUse::Required];
            }
        }

        return $types;
    }

    /**
     * An example address under a URL path for each type whose dialog shows Base URL Path,
     * such as `http://host:8989/sonarr`. A type with a fixed base URL or no path is absent.
     *
     * @return array<string, string>
     */
    public static function basePathExamples(): array
    {
        $examples = [];
        foreach (ConnectionTypes::all() as $descriptor) {
            if ($descriptor->takesBasePath && $descriptor->fixedBaseUrl === null) {
                $examples[$descriptor->type] = 'http://host:' . $descriptor->defaultPort . '/' . $descriptor->type;
            }
        }

        return $examples;
    }

    /**
     * Where each type that declares one shows its API key, for the dialog's hint. A page on the
     * service is a path the dialog appends to the address entered, and `on_service` says so.
     *
     * `creates` says the person makes a key there, as on a media server, rather than copies the
     * one the service already shows. `earlier_steps` and `earlier_versions` name where earlier
     * versions show the key, and are empty when every version shows it at `steps`.
     *
     * @return array<string, array{steps: string, page: string, on_service: bool, creates: bool, earlier_steps: string, earlier_versions: string}>
     */
    public static function apiKeyLocations(): array
    {
        $locations = [];
        foreach (ConnectionTypes::all() as $descriptor) {
            $location = $descriptor->apiKeyLocation;
            if ($location !== null) {
                $locations[$descriptor->type] = [
                    'steps' => $location->steps,
                    'page' => $location->page,
                    'on_service' => $location->onService(),
                    'creates' => $location->onService() && $descriptor->role === ConnectionRole::MediaServer,
                    'earlier_steps' => $location->earlierSteps,
                    'earlier_versions' => $location->earlierVersions,
                ];
            }
        }

        return $locations;
    }

    /**
     * What the app can change in a service of this type, where its connection permits it.
     *
     * @return list<ConnectionChange>
     */
    public static function changesOf(string $type): array
    {
        return ConnectionTypes::find(strtolower($type))->changes ?? [];
    }

    /** The one type that offers a change, null where several do or none does. */
    public static function onlyTypeOffering(ConnectionChange $change): ?string
    {
        $types = array_keys(array_filter(self::changesByType(), static fn(array $changes): bool => in_array($change, $changes, true)));

        return count($types) === 1 ? $types[0] : null;
    }

    /** @return array<string, list<ConnectionChange>> the types that offer any, by type */
    public static function changesByType(): array
    {
        $changes = [];
        foreach (ConnectionTypes::all() as $descriptor) {
            if ($descriptor->changes !== []) {
                $changes[$descriptor->type] = $descriptor->changes;
            }
        }
        ksort($changes);

        return $changes;
    }

    /** Whether the type offers the scan request choice. */
    public static function supportsScanRequests(string $type): bool
    {
        return ConnectionTypes::find(strtolower($type))?->supportsScanRequests() ?? false;
    }

    /** The choice a connection holds when its document has no valid choice. */
    public static function scanRequestsDefault(string $type): ScanRequests
    {
        return ConnectionTypes::find(strtolower($type))->scanRequestsDefault ?? ScanRequests::Off;
    }

    /** Whether the type offers {@see DetailsKept::SETTING} in its connection dialog. */
    public static function keepsDetails(string $type): bool
    {
        return ConnectionTypes::find(strtolower(trim($type)))->keepsDetails ?? false;
    }

    /** Whether the type offers {@see ConnectionFolderTimes::LABEL} in its connection dialog. */
    public static function setsFolderTimes(string $type): bool
    {
        return ConnectionTypes::find(strtolower(trim($type)))->setsFolderTimes ?? false;
    }

    /**
     * The types that offer {@see ConnectionFolderTimes::LABEL}, in the catalog's order.
     *
     * @return list<string>
     */
    public static function folderTimesTypes(): array
    {
        return array_values(array_filter(array_column(self::all(), 'value'), self::setsFolderTimes(...)));
    }

    /**
     * The library kinds of the media managers a type follows, one connection of each, which only
     * a subtitle manager declares.
     *
     * @return list<MediaKind>
     */
    public static function followsKinds(string $type): array
    {
        return ConnectionTypes::find(strtolower(trim($type)))->followsKinds ?? [];
    }

    /**
     * For each type that follows media managers, the kinds it follows with the media manager types
     * of each kind, which the connection dialog offers the connections of.
     *
     * @return array<string, list<array{kind: string, types: list<string>, label: string}>>
     */
    public static function followsByType(): array
    {
        $byType = [];
        foreach (array_column(self::all(), 'value') as $type) {
            foreach (self::followsKinds($type) as $kind) {
                $managers = array_values(array_filter(
                    ConnectionRole::MediaManager->types(),
                    static fn(string $manager): bool => ConnectionTypes::find($manager)?->libraryKind === $kind,
                ));
                $byType[$type][] = [
                    'kind'  => $kind->value,
                    'types' => $managers,
                    'label' => ListWords::joined(array_map(self::label(...), $managers), 'or'),
                ];
            }
        }

        return $byType;
    }

    /**
     * The types that offer {@see DetailsKept::SETTING}, in the catalog's order.
     *
     * @return list<string>
     */
    public static function detailsTypes(): array
    {
        return array_values(array_filter(array_column(self::all(), 'value'), self::keepsDetails(...)));
    }

    /**
     * The types whose service has no API key, for the dialog to hide the key field.
     *
     * @return list<string>
     */
    public static function keylessTypes(): array
    {
        $types = [];
        foreach (ConnectionTypes::all() as $descriptor) {
            if ($descriptor->apiKeyUse === ApiKeyUse::None) {
                $types[] = $descriptor->type;
            }
        }
        return $types;
    }

    /** @return array<string, string> */
    public static function scanRequestDefaults(): array
    {
        $defaults = [];
        foreach (self::all() as $entry) {
            if (self::supportsScanRequests($entry['value'])) {
                $defaults[$entry['value']] = self::scanRequestsDefault($entry['value'])->value;
            }
        }
        return $defaults;
    }

    /**
     * The product's name in its brand casing, from the type's descriptor. A type no module
     * declares falls back to `ucfirst`.
     *
     * Public because anything naming a connection type to a user asks the same question,
     * including {@see \App\MediaManager\MediaManagerUpdateOptionsResolver}.
     */
    public static function label(string $type): string
    {
        return ConnectionTypes::find($type)->label ?? ucfirst($type);
    }

    /**
     * The product's name for a type a module declares, or null for any other string.
     *
     * A name another server reported goes through this before a user reads it, so only a
     * name this app declares reaches the page.
     */
    public static function declaredLabel(string $type): ?string
    {
        return ConnectionTypes::find($type)?->label;
    }

    /** The key of the logo a type's terms require in its credit, or null for its name in text. */
    public static function attributionLogo(string $type): ?string
    {
        return ConnectionTypes::find($type)->attributionLogo ?? null;
    }

    /**
     * Where each media manager's own details come from, keyed by its type, such as `thetvdb` for
     * Sonarr, from each descriptor's `detailsSource`.
     *
     * @return array<string, string>
     */
    public static function detailsSources(): array
    {
        $sources = [];
        foreach (ConnectionRole::MediaManager->types() as $type) {
            $source = ConnectionTypes::find($type)?->detailsSource;
            if ($source !== null) {
                $sources[$type] = $source;
            }
        }

        return $sources;
    }

    /** The page a type's terms require a direct link to wherever its data shows, or null. */
    public static function attributionUrl(string $type): ?string
    {
        return ConnectionTypes::find($type)->attributionUrl ?? null;
    }

    /**
     * The name a type's credit gives, which is its label unless its terms ask for another, as
     * TVDB's ask for "TheTVDB" in the credit that links to its site. Null for an unknown type.
     */
    public static function attributionName(string $type): ?string
    {
        $descriptor = ConnectionTypes::find($type);

        return $descriptor === null ? null : ($descriptor->attributionName ?? $descriptor->label);
    }

    /** The trimmed connection name, or its type's label when the name is empty. */
    public static function displayName(string $connectionName, string $type): string
    {
        $name = trim($connectionName);

        return $name !== '' ? $name : self::label($type);
    }

    /** The app's noun for a tag, plural when the count is not one. */
    public static function tagNoun(string $type, int $count = 1): string
    {
        $noun = ConnectionTypes::find($type)->tagNoun ?? 'tag';

        return CountFormatter::noun($count, $noun, $noun . 's');
    }
}
