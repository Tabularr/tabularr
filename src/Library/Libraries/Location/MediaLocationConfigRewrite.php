<?php

declare(strict_types=1);

namespace App\Library\Libraries\Location;

use App\Config\Loading\ConfigNormalizer;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;

/**
 * The config.json half of a {@see MediaLocationMove}, as a pure function of the decoded
 * document. It moves library and work folder paths and the folders in `global_config`, and
 * keeps every connection's file matching and the display mount map true for the new
 * location.
 *
 * A connection path mapping translates a path a service reports into a local path. For
 * every connection, a mapping whose local side lies under the old prefix gets the new
 * prefix. A connection bound to a moved library path gains a mapping from the old prefix,
 * as the service spells it, to the new prefix. Afterwards a mapping or a display mount
 * whose two sides are equal translates nothing and is removed. docs/PATHS.md "Change Media
 * Location" is the design.
 */
final class MediaLocationConfigRewrite
{
    /**
     * @param array<string, mixed> $document the decoded config.json
     */
    public static function apply(array $document, MediaLocationMove $move): MediaLocationConfigChanges
    {
        $changes = [];
        $movedPaths = [];
        $boundKeys = [];

        $libraries = is_array($document['libraries'] ?? null) ? $document['libraries'] : [];
        foreach ($libraries as $libraryIndex => $library) {
            if (!is_array($library) || !is_array($library['paths'] ?? null)) {
                continue;
            }
            $paths = $library['paths'];
            foreach ($paths as $pathIndex => $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $moved = $move->rewrite(trim(Cast::toString($entry['path'] ?? '')));
                if ($moved === null) {
                    continue;
                }
                $entry['path'] = $moved;
                $paths[$pathIndex] = $entry;
                $movedPaths[] = $moved;
                foreach (self::boundConnectionKeys($entry) as $key) {
                    $boundKeys[$key] = true;
                }
            }
            $library['paths'] = $paths;
            $libraries[$libraryIndex] = $library;
        }
        if ($movedPaths !== []) {
            $document['libraries'] = $libraries;
        }

        $globalConfig = is_array($document['global_config'] ?? null) ? $document['global_config'] : [];
        foreach ($globalConfig as $setting => $value) {
            if (!is_string($value) || !PathNormalizer::isAbsolute(trim($value))) {
                continue;
            }
            $moved = $move->rewrite(trim($value));
            if ($moved === null) {
                continue;
            }
            $globalConfig[$setting] = $moved;
            $document['global_config'] = $globalConfig;
            $changes[] = new MediaLocationSettingChange(MediaLocationSettingChangeKind::SettingMoved, (string) $setting, to: $moved);
        }

        $disabledBound = [];
        $connections = is_array($document['connections'] ?? null) ? $document['connections'] : [];
        foreach ($connections as $key => $connection) {
            if (!is_array($connection)) {
                continue;
            }
            $key = (string) $key;
            $name = trim(Cast::toString($connection['name'] ?? '')) ?: $key;
            $bound = isset($boundKeys[$key]);
            $before = ConfigNormalizer::normalizePathMappings($connection['path_mappings'] ?? []);
            [$after, $connectionChanges] = self::rewriteMappings($before, $move, $bound, $name);
            if ($connectionChanges === []) {
                continue;
            }
            $connection['path_mappings'] = $after;
            $connections[$key] = $connection;
            array_push($changes, ...$connectionChanges);
            if ($bound && ($connection['enabled'] ?? true) === false) {
                $disabledBound[] = $name;
            }
        }
        $document['connections'] = $connections;

        $pathMappings = is_array($document['path_mappings'] ?? null) ? $document['path_mappings'] : [];
        $clientMounts = is_array($pathMappings['client_mounts'] ?? null) ? $pathMappings['client_mounts'] : [];
        $mountsChanged = false;
        foreach ($clientMounts as $client => $server) {
            $movedServer = $move->rewrite(Cast::toString($server));
            if ($movedServer === null) {
                continue;
            }
            $mountsChanged = true;
            $client = (string) $client;
            if (strcasecmp(PathNormalizer::normalize($client), $movedServer) === 0) {
                unset($clientMounts[$client]);
                $changes[] = new MediaLocationSettingChange(MediaLocationSettingChangeKind::MountRemoved, $client, to: $movedServer);
                continue;
            }
            $clientMounts[$client] = $movedServer;
            $changes[] = new MediaLocationSettingChange(MediaLocationSettingChangeKind::MountMoved, $client, to: $movedServer);
        }
        if ($mountsChanged) {
            $pathMappings['client_mounts'] = $clientMounts;
            $document['path_mappings'] = $pathMappings;
        }

        return new MediaLocationConfigChanges($document, $movedPaths, $changes, $disabledBound);
    }

    /**
     * One API token's path mappings after the move, and each change. A token
     * binds no library path, so only the local sides move, and a mapping that then translates
     * nothing is removed.
     *
     * @param list<array{remote: string, local: string}> $mappings
     * @return array{list<array{remote: string, local: string}>, list<MediaLocationSettingChange>}
     */
    public static function moveTokenMappings(array $mappings, MediaLocationMove $move, string $name): array
    {
        return self::rewriteMappings($mappings, $move, false, $name);
    }

    /**
     * One connection's mappings after the move, and each change.
     *
     * @param list<array{remote: string, local: string}> $mappings
     * @return array{list<array{remote: string, local: string}>, list<MediaLocationSettingChange>}
     */
    private static function rewriteMappings(array $mappings, MediaLocationMove $move, bool $bound, string $name): array
    {
        $changes = [];
        $after = [];
        $coversOld = false;
        $ancestor = null;

        foreach ($mappings as $mapping) {
            $local = PathNormalizer::normalize($mapping['local']);
            $movedLocal = $move->rewrite($local);
            if ($movedLocal !== null) {
                $coversOld = $coversOld || $local === $move->oldPrefix;
                if (PathNormalizer::normalize($mapping['remote']) === $movedLocal) {
                    $changes[] = new MediaLocationSettingChange(MediaLocationSettingChangeKind::MappingDropped, $name, $mapping['remote']);
                    continue;
                }
                $after[] = ['remote' => $mapping['remote'], 'local' => $movedLocal];
                $changes[] = new MediaLocationSettingChange(MediaLocationSettingChangeKind::MappingMoved, $name, $mapping['remote'], $mapping['local'], $movedLocal);
                continue;
            }
            if (str_starts_with($move->oldPrefix, $local . '/') && ($ancestor === null || strlen($local) > strlen(PathNormalizer::normalize($ancestor['local'])))) {
                $ancestor = $mapping;
            }
            $after[] = $mapping;
        }

        if ($bound && !$coversOld) {
            $remote = $move->oldPrefix;
            if ($ancestor !== null) {
                $ancestorLocal = PathNormalizer::normalize($ancestor['local']);
                $remote = PathNormalizer::normalize($ancestor['remote']) . substr($move->oldPrefix, strlen($ancestorLocal));
            }
            if ($remote !== $move->newPrefix) {
                $after[] = ['remote' => $remote, 'local' => $move->newPrefix];
                $changes[] = new MediaLocationSettingChange(MediaLocationSettingChangeKind::MappingAdded, $name, $remote, to: $move->newPrefix);
            }
        }

        return [ConfigNormalizer::normalizePathMappings($after), $changes];
    }

    /**
     * The connection keys a library path entry binds: its media manager and its media servers.
     *
     * @param array<mixed> $entry
     * @return list<string>
     */
    private static function boundConnectionKeys(array $entry): array
    {
        $keys = [];
        $manager = trim(Cast::toString($entry['connection_id'] ?? ''));
        if ($manager !== '') {
            $keys[] = $manager;
        }
        foreach (is_array($entry['media_servers'] ?? null) ? $entry['media_servers'] : [] as $server) {
            $server = trim(Cast::toString($server));
            if ($server !== '') {
                $keys[] = $server;
            }
        }

        return $keys;
    }
}
