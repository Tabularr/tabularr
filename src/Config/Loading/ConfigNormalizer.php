<?php

declare(strict_types=1);

namespace App\Config\Loading;

use App\Config\LibraryPathOverlap;
use App\Config\Model\ClientFilesystem;
use App\Config\Model\Library;
use App\Config\Model\LibraryDefaultView;
use App\Config\Model\LibraryKind;
use App\Config\Model\LibraryPath;
use App\Config\Model\MediaKind;
use App\Config\Model\MetadataSource;
use App\Config\Model\MountMap;
use App\Config\Model\PathMapper;
use App\Config\Model\TitleFolderException;
use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionChange;
use App\Connections\Registry\ConnectionFolderTimes;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\DetailsKept;
use App\Connections\Registry\ScanRequests;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\PathMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\PathReachability;

/**
 * The single implementation of connection and library normalization, for the stored libraries and
 * connections, a save, the copy of the libraries and the connections, and a two-store config.json.
 *
 * The boot path, through {@see \App\Config\Config}, and the save path, through
 * {@see \App\Library\Services\LibrariesAndConnectionsSave}, both call in here, so the validation
 * rules live in one place and produce typed {@see Connection} and {@see Library} models.
 * Those rules cover the default ports, key sanitization, matching a media type to a
 * connection type, path overlap and duplicate detection.
 *
 * Errors come back as {@see Result} failures. The boot path unwraps and rethrows one as a
 * fatal `RuntimeException`, because stored settings that do not load are boot-fatal, and the save path
 * propagates the Result to the controller.
 *
 * Both input shapes are accepted. The store and its copy key connections by id and their library paths
 * use `connection_id`. The settings UI sends connections as a list with an inner `id` and
 * its library paths use `connection_config_key`. Reading the superset of keys covers both.
 *
 * It is stateless and dependency-free, so it can be constructed directly or injected.
 */
final class ConfigNormalizer
{
    /**
     * Normalize the raw config.json `path_mappings.client_mounts` value into a typed
     * {@see MountMap}. A client root follows the explicitly selected filesystem, and a
     * value must be an absolute canonical server path. A malformed entry is dropped. An
     * absent section, read as `null`, and an empty object both yield an empty map.
     *
     * @param mixed $clientMounts the `path_mappings.client_mounts` value from config.json
     * @param mixed $clientFilesystem the `path_mappings.client_filesystem` value
     */
    public static function normalizeMountMap(mixed $clientMounts, mixed $clientFilesystem = null): MountMap
    {
        $filesystem = ClientFilesystem::tryFrom(strtolower(trim(Cast::toString($clientFilesystem))))
            ?? ClientFilesystem::from(SettingsRegistry::CONFIG_DEFAULT_CLIENT_FILESYSTEM);
        if (!is_array($clientMounts)) {
            return new MountMap([], $filesystem);
        }

        $map = [];
        foreach ($clientMounts as $prefix => $mount) {
            $prefixKey = $filesystem->normalizeRoot(Cast::toString($prefix));
            if (!$filesystem->acceptsRoot($prefixKey)) {
                continue;
            }

            $mountPath = PathNormalizer::normalize(Cast::toString($mount));
            if (!PathNormalizer::isAbsolute($mountPath)) {
                continue;
            }

            $map[$prefixKey] = $mountPath;
        }

        return new MountMap($map, $filesystem);
    }

    /**
     * Normalize raw connection definitions into id-keyed {@see Connection} models.
     *
     * @param array<int|string, mixed> $definitions
     * @return Result<array<string, Connection>>
     */
    public function normalizeConnections(array $definitions): Result
    {
        $normalized = [];

        foreach ($definitions as $key => $definition) {
            if (!is_array($definition)) {
                continue;
            }

            $id = self::sanitizeKey(Cast::toString($definition['id'] ?? (is_string($key) ? $key : '')));
            if ($id === '') {
                return Result::invalidArgumentFailure('Each connection must have an ID.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
            }
            if (isset($normalized[$id])) {
                return Result::invalidArgumentFailure('Duplicate connection id: ' . $id, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
            }

            $type = strtolower(trim(Cast::toString($definition['type'] ?? '')));
            // The installed catalog is the one list of connection types, so the set config
            // accepts and the sets the satellite writers accept as `service` cannot drift apart.
            $descriptor = ConnectionTypes::find($type);
            if ($descriptor === null) {
                return Result::invalidArgumentFailure('Invalid connection type for connection: ' . $id, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
            }

            // A type with a fixed base URL reaches the internet, so it keeps no address and no
            // path mapping, and a hand-edited one is dropped rather than read.
            $fixedApi = $descriptor->fixedBaseUrl !== null;
            $address = $fixedApi ? '' : trim(Cast::toString($definition['address'] ?? ''));
            if (!$fixedApi && $address === '') {
                return Result::invalidArgumentFailure('Missing connection address for connection: ' . $id, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
            }

            $port = isset($definition['port']) ? Cast::toInt($definition['port']) : 0;
            if ($port === 0) {
                $port = $descriptor->defaultPort;
            }
            if ($port < 1 || $port > 65535) {
                return Result::invalidArgumentFailure('Invalid connection port for connection: ' . $id, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
            }

            $normalized[$id] = new Connection(
                $id,
                Cast::toString($definition['name'] ?? $id),
                $type,
                self::toBool($definition['enabled'] ?? true),
                $address,
                $port,
                self::toBool($definition['ssl'] ?? false),
                self::normalizeBaseUrlPath(Cast::toString($definition['base_url'] ?? '')),
                trim(Cast::toString($definition['api_key'] ?? '')),
                self::normalizeWebUrl(Cast::toString($definition['web_url'] ?? '')),
                $fixedApi ? [] : self::normalizePathMappings($definition['path_mappings'] ?? null),
                ScanRequests::tryFrom(Cast::toString($definition['scan_requests'] ?? '')) ?? $descriptor->scanRequestsDefault ?? ScanRequests::Off,
                ConnectionChange::listFrom($definition['allowed_changes'] ?? null, $type),
                self::normalizeSignedInKeyRecord($definition['signed_in_key_sha256'] ?? null),
                self::normalizeSignedInDevice($definition['signed_in_device'] ?? null),
                DetailsKept::fromStored($definition['details_kept'] ?? null),
                Connection::followsFrom($definition['follows'] ?? null, $type),
                self::toBool($definition[ConnectionFolderTimes::FIELD] ?? true),
            );
        }

        return Result::successWithArray($normalized, '', LogLevel::Debug);
    }

    /**
     * The client identifier of the device a sign-in created, which Tabularr makes as 32
     * lowercase hex digits, or '' for anything else, so a hand-edited record names no device.
     */
    private static function normalizeSignedInDevice(mixed $device): string
    {
        $device = trim(Cast::toString($device));

        return preg_match('/\A[0-9a-f]{32}\z/', $device) === 1 ? $device : '';
    }

    /**
     * The record of a key a sign-in created, which is a SHA-256 in lowercase hex, or '' for
     * anything else, so a hand-edited record can only ever fail to match a key.
     */
    private static function normalizeSignedInKeyRecord(mixed $record): string
    {
        $record = strtolower(trim(Cast::toString($record)));

        return preg_match('/\A[0-9a-f]{64}\z/', $record) === 1 ? $record : '';
    }

    /**
     * A connection's Web URL, or '' for one whose scheme is not http or https. The URL becomes
     * a link in the app's pages, and an import, a restore and a hand edit all reach it here. A
     * URL with no scheme is kept, because Settings → Connections explains what it lacks.
     */
    private static function normalizeWebUrl(string $url): string
    {
        $url = trim($url);
        // A browser drops tabs and newlines inside a scheme, so they are dropped before reading it.
        $bare = preg_replace('/[\x00-\x20\x7f]+/', '', $url) ?? '';
        if (preg_match('/^([a-z][a-z0-9+.-]*):/i', $bare, $match) !== 1) {
            return $url;
        }
        // `nas.lan:8989` is a host and a port, which reads as a scheme until the port is seen.
        if (preg_match('/^[a-z][a-z0-9+.-]*:\d+(?:[\/?#]|$)/iD', $bare) === 1) {
            return $url;
        }

        return in_array(strtolower($match[1]), ['http', 'https'], true) ? $url : '';
    }

    /**
     * Normalize a connection's `path_mappings` into the shape
     * {@see \App\Config\Model\PathMapper} consumes.
     *
     * This is where the rules become canonical, and it is the only place. Every spelling of
     * a prefix, such as `Z:`, `Z:\` and `Z:/`, means one rule, so they are normalized
     * before the duplicate check rather than after. Otherwise a pasted trailing slash saves
     * the same route twice and every lookup asks its question twice.
     *
     * Rows sharing only the remote prefix are deliberately kept. Those are the several
     * local routes to one server tree that {@see PathMapper::toLocalCandidates()} exists to
     * try. A row missing either half is dropped rather than rejected, because the field
     * pair is meaningless alone and the editor already refuses to submit a half-filled row.
     *
     * The duplicate key is case-sensitive, unlike the library-path dedupe further down this
     * class. That asymmetry is deliberate. A library path names somewhere on this machine,
     * where `Z:` and `z:` are one folder, while a mapping's remote half names a path on
     * another machine, routinely a Linux one, where two spellings are two different
     * directories. Folding case here would discard a rule the user needs and say nothing.
     *
     * It is public because it is the single canonicalization point of a path mapping. A
     * caller writing one connection's rules straight
     * into the document must produce what a read would.
     *
     * @return list<array{remote: string, local: string}>
     */
    public static function normalizePathMappings(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $mappings = [];
        $seen = [];
        foreach ($raw as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $remote = PathMapper::normalizePrefix(Cast::toString($entry['remote'] ?? ''));
            $local = PathMapper::normalizePrefix(Cast::toString($entry['local'] ?? ''));
            if ($remote === '' || $local === '') {
                continue;
            }
            $key = $remote . "\0" . $local;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $mappings[] = ['remote' => $remote, 'local' => $local];
        }

        return $mappings;
    }

    /**
     * Normalize raw library definitions into {@see Library} models, validating each
     * path's connection reference and media type against the given connections.
     *
     * @param array<int|string, mixed> $definitions
     * @param array<string, Connection> $connections already-normalized connections, keyed
     *                                by id
     * @param bool $requirePathsExist true on the save path, where each library path must
     *                                exist on disk, and false at boot, where
     *                                DirectoryValidator checks existence separately
     * @param MountMap|null $mountMap the Windows-mount topology applied to each path before
     *                                matching, from the connection's `path_mappings`. Null
     *                                means no mapping, so it canonical-normalizes alone.
     * @param list<string> $acknowledgedPaths the paths the user chose to save despite this
     *                                machine not being able to open them. See
     *                                {@see normalizeLibraryPaths()}. It is narrow by
     *                                design, exempting the listed paths alone and never the
     *                                check.
     * @param list<string>|null $missingConnections the ids a path may name although
     *                                `$connections` has none of them, or null for any id. A
     *                                store that lost a connection must still load,
     *                                and its paths keep naming it until it is added again. A
     *                                save names the ids a stored path names.
     * @param array<string, list<string>>|null $keptBlankPaths the paths that name no folder which
     *                                may stay, by library id, or null for any. They become the
     *                                library's `refusedPaths`. Any other refuses the whole list.
     * @return Result<list<Library>>
     */
    public function normalizeLibraries(
        array $definitions,
        array $connections,
        bool $requirePathsExist = false,
        ?MountMap $mountMap = null,
        array $acknowledgedPaths = [],
        ?array $missingConnections = [],
        ?array $keptBlankPaths = [],
    ): Result {
        $normalized = [];
        $seenIds = [];
        /** @var list<array{path: string, library: string, kind: LibraryKind}> $pathEntries */
        $pathEntries = [];

        foreach ($definitions as $definition) {
            if (!is_array($definition)) {
                continue;
            }

            $name = trim(Cast::toString($definition['name'] ?? ''));
            $id = self::sanitizeKey(Cast::toString($definition['config_key'] ?? $definition['id'] ?? $name));
            if ($id === '') {
                return Result::invalidArgumentFailure('Each library must define a non-empty ID or name.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
            }
            if (isset($seenIds[$id])) {
                return Result::invalidArgumentFailure('Duplicate library id: ' . $id, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
            }
            if ($name === '') {
                $name = $id;
            }

            $kindResult = self::libraryKind($id, $definition['kind'] ?? null);
            if ($kindResult->isFailure()) {
                return $kindResult;
            }
            $kind = $kindResult->getValue();

            $refusedPaths = [];
            $pathsResult = $this->normalizeLibraryPaths(
                $id,
                $name,
                $kind,
                $definition['paths'] ?? [],
                $connections,
                $requirePathsExist,
                $pathEntries,
                $mountMap,
                $acknowledgedPaths,
                $missingConnections,
                $keptBlankPaths === null ? null : $keptBlankPaths[$id] ?? [],
                $refusedPaths,
            );
            if ($pathsResult->isFailure()) {
                return $pathsResult;
            }
            $paths = $pathsResult->getValue();

            // A work folder is the one folder a task was pointed at, and its title paths are
            // measured from that folder.
            if ($kind === LibraryKind::WorkFolder && count($paths) + count($refusedPaths) !== 1) {
                return Result::invalidArgumentFailure('The work folder ' . $id . ' must have exactly one path.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
            }

            $normalized[] = new Library($id, $name, trim(Cast::toString($definition['description'] ?? '')), $paths, $kind, $refusedPaths, LibraryDefaultView::fromConfig($definition['default_view'] ?? null));
            $seenIds[$id] = true;
        }

        $overlapResult = $this->assertNoPathOverlaps($pathEntries);
        if ($overlapResult->isFailure()) {
            return $overlapResult;
        }

        return Result::successWithArray($normalized, '', LogLevel::Debug);
    }

    /**
     * The kind an entry declares. An absent or empty `kind` is a library.
     *
     * An unknown value is refused rather than read as a library. A misspelled work folder
     * read as a library would be scanned, enriched and shown in the media table.
     *
     * @return Result<LibraryKind>
     */
    private static function libraryKind(string $libraryId, mixed $value): Result
    {
        $raw = strtolower(trim(Cast::toString($value)));
        $kind = $raw === '' ? LibraryKind::Library : LibraryKind::tryFrom($raw);
        if ($kind === null) {
            return Result::invalidArgumentFailure('Invalid kind "' . $raw . '" for library ' . $libraryId . '.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithObject($kind, '', LogLevel::Debug);
    }

    /**
     * @param mixed $rawPaths
     * @param array<string, Connection> $connections
     * @param list<array{path: string, library: string, kind: LibraryKind}> $pathEntries accumulated for the global overlap check
     * @param list<string> $acknowledgedPaths
     * @param list<string>|null $missingConnections
     * @param list<string>|null $keptBlankPaths
     * @param list<array<array-key, mixed>> $refusedPaths the entries that were kept although they name no folder
     * @return Result<list<LibraryPath>>
     */
    private function normalizeLibraryPaths(
        string      $libraryId,
        string      $libraryName,
        LibraryKind $kind,
        mixed       $rawPaths,
        array       $connections,
        bool        $requirePathsExist,
        array       &$pathEntries,
        ?MountMap   $mountMap,
        array       $acknowledgedPaths,
        ?array      $missingConnections,
        ?array      $keptBlankPaths,
        array       &$refusedPaths,
    ): Result {
        $normalized = [];
        $seenPaths = [];

        foreach ((is_array($rawPaths) ? $rawPaths : []) as $pathDefinition) {
            if (!is_array($pathDefinition)) {
                continue;
            }

            $written = Cast::toString($pathDefinition['path'] ?? '');
            $path = self::normalizePathForMatch($written, $mountMap);
            if (PathNormalizer::namesNoFolder($path)) {
                if ($keptBlankPaths === null || in_array($written, $keptBlankPaths, true)) {
                    $refusedPaths[] = $pathDefinition;
                    continue;
                }

                return Result::invalidArgumentFailure(Library::blankPathRefusal($libraryId), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
            }
            if ($requirePathsExist && !is_dir($path) && !self::wasAcknowledged($path, $acknowledgedPaths)) {
                // Saying the path does not exist is true and rarely the useful half. On
                // Windows the commonest cause is a mapped network drive, which exists for
                // the person typing it and for nobody else, so the sentence names the library
                // by the name a person gave it and the reason {@see PathReachability} gives
                // follows it.
                $reason = PathReachability::explanation($path);
                $because = PathReachability::refusesAccess($path) ? ', because Tabularr is not allowed to open the folder.' : ', because the folder does not exist.';
                $missing = PathMessage::of(
                    'The library "{library}" cannot use the path "{path}"' . ($reason->isEmpty() ? $because : ''),
                    ['{path}' => $path],
                    ['{library}' => LogText::name($libraryName)],
                );
                $missing = $reason->isEmpty() ? $missing : $missing->followedBy('. ', $reason);

                return Result::invalidArgumentFailure($missing->text(), LogLevel::Warning)
                    ->withPathMessage($missing)
                    ->withCategory(LogCategory::forClass(self::class));
            }

            $mediaTypeResult = $this->normalizeMediaType(Cast::toString($pathDefinition['media_type'] ?? MediaKind::UNKNOWN_PATH_TYPE), $libraryId, $path);
            if ($mediaTypeResult->isFailure()) {
                return $mediaTypeResult;
            }
            $mediaType = $mediaTypeResult->getValue();

            $connectionId = trim(Cast::toString($pathDefinition['connection_config_key'] ?? $pathDefinition['connection_id'] ?? ''));
            $connectionId = $connectionId === '' ? null : self::sanitizeKey($connectionId);
            if ($connectionId !== null && !self::mayBeMissing($connectionId, $connections, $missingConnections)) {
                if (!isset($connections[$connectionId])) {
                    return Result::invalidArgumentFailure('Unknown connection_id "' . $connectionId . '" in library ' . $libraryId, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
                }
                $expectedKind = ConnectionTypes::find($connections[$connectionId]->type)?->libraryKind;
                if ($expectedKind !== null && MediaKind::fromPathType($mediaType) !== $expectedKind) {
                    // The words are the dialog's, because the Add Library Path save shows them
                    // beside the fields they name.
                    $mismatch = PathMessage::of(NameMark::fromStars('{connection} holds {kinds}, so *Media Type* of {path} must be {kind}.'), ['{path}' => $path], [
                        '{connection}' => LogText::name($connections[$connectionId]->name),
                        '{kinds}'      => $expectedKind->pluralNoun(),
                        '{kind}'       => LogText::name($expectedKind->label()),
                    ]);

                    return Result::invalidArgumentFailure($mismatch->text(), LogLevel::Warning)
                        ->withPathMessage($mismatch)
                        ->withCategory(LogCategory::forClass(self::class));
                }
            }

            // The media servers that serve this path. An empty list is None. An absent key is a
            // path from a version before `media_servers`, in a two-store config.json or a bundle that is
            // imported, and it reads its retired keys as they read in that version.
            $mediaServerIds = [];
            $rawMediaServerIds = array_key_exists('media_servers', $pathDefinition)
                ? $pathDefinition['media_servers']
                : self::unmigratedMediaServers($pathDefinition, $kind, $connections);
            foreach (is_array($rawMediaServerIds) ? $rawMediaServerIds : [] as $rawId) {
                $key = trim(Cast::toString($rawId));
                if ($key === '') {
                    continue;
                }
                $key = self::sanitizeKey($key);
                if (!isset($connections[$key]) && !self::mayBeMissing($key, $connections, $missingConnections)) {
                    return Result::invalidArgumentFailure('Unknown media_servers entry "' . $key . '" in library ' . $libraryId, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
                }
                if (isset($connections[$key]) && ConnectionRole::forType($connections[$key]->type) !== ConnectionRole::MediaServer) {
                    $notAServer = PathMessage::of('Connection "{key}" is not a media server, so it cannot be bound to path: {path}', ['{path}' => $path], ['{key}' => $key]);

                    return Result::invalidArgumentFailure($notAServer->text(), LogLevel::Warning)
                        ->withPathMessage($notAServer)
                        ->withCategory(LogCategory::forClass(self::class));
                }
                if (!in_array($key, $mediaServerIds, true)) {
                    $mediaServerIds[] = $key;
                }
            }

            $dedupeKey = strtolower($path);
            if (isset($seenPaths[$dedupeKey])) {
                $duplicate = LibraryPathOverlap::refusal($path, $seenPaths[$dedupeKey], LogText::name($libraryName), LogText::name($libraryName));

                return Result::invalidArgumentFailure($duplicate->text(), LogLevel::Warning)
                    ->withPathMessage($duplicate)
                    ->withCategory(LogCategory::forClass(self::class));
            }

            $titleDepth = max(1, Cast::toInt($pathDefinition['title_depth'] ?? 1));
            $exceptionsResult = self::titleFolderExceptions($path, $titleDepth, $pathDefinition['title_folder_exceptions'] ?? null);
            if ($exceptionsResult->isFailure()) {
                return $exceptionsResult;
            }

            $normalized[] = new LibraryPath(
                $path,
                $mediaType,
                $titleDepth,
                $connectionId,
                self::toBool($pathDefinition['inotify_enabled'] ?? false),
                $mediaServerIds,
                self::episodeNotations($pathDefinition['episode_notations'] ?? null),
                // Absent means read and write, so every config written before the key
                // existed keeps its behavior. The general "Library Access" setting is what
                // decides a whole install, and it wins over this.
                self::toBool($pathDefinition['read_only'] ?? false),
                $exceptionsResult->getValue(),
                self::episodeOrder($pathDefinition['episode_order'] ?? null),
                self::toBool($pathDefinition['read_nfo'] ?? false),
                MetadataSource::tryFrom(strtolower(trim(Cast::toString($pathDefinition['metadata_source'] ?? ''))))->value ?? '',
                self::providerLanguage($pathDefinition['provider_language'] ?? null),
                self::certificationCountry($pathDefinition['certification_country'] ?? null),
                self::useOriginalTitle($pathDefinition['use_original_title'] ?? null),
            );
            $seenPaths[$dedupeKey] = $path;
            $pathEntries[] = ['path' => $path, 'library' => $libraryName, 'kind' => $kind];
        }

        return Result::successWithArray($normalized, '', LogLevel::Debug);
    }

    /**
     * Whether a path may name the id although no connection has it.
     *
     * @param array<string, Connection> $connections
     * @param list<string>|null $missingConnections
     */
    private static function mayBeMissing(string $id, array $connections, ?array $missingConnections): bool
    {
        return !isset($connections[$id]) && ($missingConnections === null || in_array($id, $missingConnections, true));
    }

    /**
     * The media servers of a path that has no `media_servers` key, read from the keys it
     * retired.
     *
     * A work folder or a path that set `media_servers_disabled` has none. A path listing
     * `media_server_connection_ids` keeps the media servers among them that still exist. A
     * path with neither was Automatic, which every media server served, so it keeps every
     * one, because reading such a path as None would stop every server syncing it.
     *
     * @param array<array-key, mixed> $pathDefinition
     * @param array<string, Connection> $connections
     * @return list<string>
     */
    private static function unmigratedMediaServers(array $pathDefinition, LibraryKind $kind, array $connections): array
    {
        if ($kind === LibraryKind::WorkFolder || self::toBool($pathDefinition['media_servers_disabled'] ?? false)) {
            return [];
        }

        $mediaServers = array_keys(array_filter(
            $connections,
            static fn(Connection $connection): bool => ConnectionRole::forType($connection->type) === ConnectionRole::MediaServer,
        ));
        $retired = [];
        foreach (is_array($pathDefinition['media_server_connection_ids'] ?? null) ? $pathDefinition['media_server_connection_ids'] : [] as $rawId) {
            $key = trim(Cast::toString($rawId));
            if ($key !== '') {
                $retired[] = self::sanitizeKey($key);
            }
        }

        return $retired === [] ? $mediaServers : array_values(array_intersect($retired, $mediaServers));
    }

    /**
     * The title folder exceptions of one library path, validated.
     *
     * An absent key is none. Each entry names one folder directly under the path, never a
     * slash, `.` or `..`, and a depth from 0 to {@see TitleFolderException::MAX_TITLE_DEPTH}.
     * Two entries naming one folder are refused, comparing as library paths do. An entry
     * equal to what the path's own depth gives is dropped, so the list holds only real
     * exceptions. A folder missing on disk is kept, because a share can be down.
     *
     * A name is not trimmed, because a folder name may begin or end with a space.
     *
     * @return Result<list<TitleFolderException>>
     */
    private static function titleFolderExceptions(string $path, int $titleDepth, mixed $raw): Result
    {
        if ($raw === null) {
            return Result::successWithArray([], '', LogLevel::Debug);
        }
        if (!is_array($raw)) {
            return self::refuseException(PathMessage::of('The title folder exceptions of path {path} must be a list.', ['{path}' => $path]));
        }

        $exceptions = [];
        $seen = [];
        foreach ($raw as $entry) {
            if (!is_array($entry)) {
                return self::refuseException(PathMessage::of('Each title folder exception of path {path} must name a folder and a depth.', ['{path}' => $path]));
            }
            $folder = Cast::toString($entry['folder'] ?? '');
            if (PathNormalizer::isBlank($folder)) {
                return self::refuseException(PathMessage::of('A title folder exception of path {path} names no folder.', ['{path}' => $path]));
            }
            if (str_contains($folder, '/') || str_contains($folder, '\\') || $folder === '.' || $folder === '..') {
                return self::refuseException(PathMessage::of('The title folder exception "{folder}" of path {path} must name one folder directly under the path.', ['{path}' => $path], ['{folder}' => $folder]));
            }
            $rawDepth = $entry['title_depth'] ?? null;
            $depth = is_int($rawDepth) || (is_string($rawDepth) && preg_match('/^\d+$/', $rawDepth) === 1) ? (int) $rawDepth : -1;
            if ($depth < 0 || $depth > TitleFolderException::MAX_TITLE_DEPTH) {
                return self::refuseException(PathMessage::of(
                    'The title folder exception "{folder}" of path {path} must set a depth from 0 to {most}.',
                    ['{path}' => $path],
                    ['{folder}' => $folder, '{most}' => (string) TitleFolderException::MAX_TITLE_DEPTH],
                ));
            }
            $key = PathNormalizer::onDiskKey($folder);
            if (isset($seen[$key])) {
                return self::refuseException(PathMessage::of('Path {path} names the folder "{folder}" in two title folder exceptions.', ['{path}' => $path], ['{folder}' => $folder]));
            }
            $seen[$key] = true;
            // A depth counted from the folder reads one component more than it says.
            if ($depth + 1 === $titleDepth) {
                continue;
            }
            $exceptions[] = new TitleFolderException($folder, $depth);
        }

        return Result::successWithArray($exceptions, '', LogLevel::Debug);
    }

    /**
     * The failure for an invalid title folder exception, which carries its sentence with the path
     * kept apart, so the Libraries dialogs name the path as Show Paths As says.
     *
     * @return Result<list<TitleFolderException>>
     */
    private static function refuseException(PathMessage $message): Result
    {
        return Result::invalidArgumentFailure($message->text(), LogLevel::Warning)
            ->withPathMessage($message)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The episode notations a library path reads, normalized to one of the two spellings.
     *
     * Anything unrecognized becomes strict, which is what the path read before this key
     * existed. A typo in a stored value must not quietly turn on a reading that writes episode
     * numbers a name does not carry.
     */
    private static function episodeNotations(mixed $value): string
    {
        return strtolower(trim(Cast::toString($value))) === SettingsRegistry::LIBRARY_EPISODE_NOTATIONS_EXTENDED
            ? SettingsRegistry::LIBRARY_EPISODE_NOTATIONS_EXTENDED
            : SettingsRegistry::LIBRARY_EPISODE_NOTATIONS_DEFAULT;
    }

    /** The episode order a library path names, and none for an absent or unknown value. */
    private static function episodeOrder(mixed $value): string
    {
        $order = strtolower(trim(Cast::toString($value)));

        return in_array($order, SettingsRegistry::LIBRARY_EPISODE_ORDERS, true) ? $order : SettingsRegistry::LIBRARY_EPISODE_ORDER_DEFAULT;
    }

    /** The language tag a library path asks the metadata providers in, and none for what is no tag. */
    private static function providerLanguage(mixed $value): string
    {
        return preg_match('/^([a-z]{2,3})(?:-([a-z]{2}))?$/i', trim(Cast::toString($value)), $tag) === 1
            ? strtolower($tag[1]) . (isset($tag[2]) ? '-' . strtoupper($tag[2]) : '')
            : '';
    }

    /** Whether a library path's titles are the ones they were released under, and no choice for an absent or empty value. */
    private static function useOriginalTitle(mixed $value): ?bool
    {
        return $value === null || $value === '' ? null : self::toBool($value);
    }

    /** The country code a library path names, and none for what is no code. */
    private static function certificationCountry(mixed $value): string
    {
        $code = strtoupper(trim(Cast::toString($value)));

        return preg_match('/^[A-Z]{2}$/', $code) === 1 ? $code : '';
    }

    /**
     * Whether the user has explicitly said to save this particular unopenable path.
     *
     * The exemption is per path and never a mode. A user pointing a library at a NAS that
     * is asleep, or at a drive only their own login session can see, has a real library the
     * app cannot open right now, and refusing it outright is the wall this exists to
     * remove. A save must not then wave through every other broken path in the same
     * submission. The neighboring typo is still a typo and is caught here as before.
     *
     * It matches with {@see PathNormalizer::equalsOnDisk()} rather than `in_array()`. The
     * acknowledgment travels back from the browser as the string the user was shown, and on
     * Windows the casing of what they were shown and what they typed need not agree. That
     * is a filesystem-identity question, and this app has one authority for it.
     *
     * @param list<string> $acknowledgedPaths
     */
    private static function wasAcknowledged(string $path, array $acknowledgedPaths): bool
    {
        foreach ($acknowledgedPaths as $acknowledged) {
            if ($acknowledged !== '' && PathNormalizer::equalsOnDisk($acknowledged, $path)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<array{path: string, library: string, kind: LibraryKind}> $pathEntries
     * @return Result<null>
     */
    private function assertNoPathOverlaps(array $pathEntries): Result
    {
        $count = count($pathEntries);
        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 1; $j < $count; $j++) {
                if (!PathNormalizer::pathsOverlap($pathEntries[$i]['path'], $pathEntries[$j]['path'])) {
                    continue;
                }

                $workFolderOverlap = self::workFolderOverlap($pathEntries[$i], $pathEntries[$j]);
                if ($workFolderOverlap !== null) {
                    return Result::invalidArgumentFailure($workFolderOverlap->text(), LogLevel::Warning)
                        ->withPathMessage($workFolderOverlap)
                        ->withCategory(LogCategory::forClass(self::class));
                }

                $overlap = LibraryPathOverlap::refusal(
                    $pathEntries[$i]['path'],
                    $pathEntries[$j]['path'],
                    LogText::name($pathEntries[$i]['library']),
                    LogText::name($pathEntries[$j]['library']),
                );

                return Result::invalidArgumentFailure($overlap->text(), LogLevel::Warning)
                    ->withPathMessage($overlap)
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::success('', LogLevel::Debug);
    }

    /**
     * The refusal for two overlapping paths when one of them is a work folder, or null when
     * neither is.
     *
     * It names the work folder, because the user removes it before the save can pass. Its
     * title paths were measured from its own folder, so its identity cannot move into an
     * entry with a different root. Paths compare case-folded on every host, so on a
     * case-sensitive one a different folder can collide, and the sentence says so.
     *
     * @param array{path: string, library: string, kind: LibraryKind} $left
     * @param array{path: string, library: string, kind: LibraryKind} $right
     */
    private static function workFolderOverlap(array $left, array $right): ?PathMessage
    {
        if ($left['kind'] !== LibraryKind::WorkFolder && $right['kind'] !== LibraryKind::WorkFolder) {
            return null;
        }

        [$workFolder, $other] = $left['kind'] === LibraryKind::WorkFolder ? [$left, $right] : [$right, $left];
        $otherPath = strtolower($other['path']);
        $workFolderPath = strtolower($workFolder['path']);
        $relation = match (true) {
            PathNormalizer::equalsOnDisk($other['path'], $workFolder['path']) => 'is',
            $otherPath === $workFolderPath                                  => 'differs only by case from',
            PathNormalizer::isDescendantOrSelf($otherPath, $workFolderPath) => 'is inside',
            default                                                         => 'contains',
        };

        return PathMessage::of(
            'The path "{path}" ({library}) ' . $relation . ' the work folder "{workFolder}" at "{workFolderPath}". Remove the work folder first.',
            ['{path}' => $other['path'], '{workFolderPath}' => $workFolder['path']],
            ['{library}' => $other['library'], '{workFolder}' => $workFolder['library']],
        );
    }

    /**
     * Canonical-normalize a configured library path for matching, applying the
     * Windows-mount mapping first when one is supplied. The mount map runs before the
     * normalize, and a null map means canonical-normalize alone.
     */
    private static function normalizePathForMatch(string $path, ?MountMap $mountMap): string
    {
        $trimmed = trim($path);
        $mapped = $mountMap !== null ? $mountMap->mapClientToServer($trimmed) : $trimmed;

        return PathNormalizer::normalize($mapped);
    }

    /**
     * A path's `media_type`, lowercased: a {@see MediaKind} value, or `unknown` for a path
     * with no kind. A refusal names the library, the value as written, what it may be, and
     * the path, which it carries apart from the words, so it follows Show Paths As.
     *
     * @return Result<string>
     */
    private function normalizeMediaType(string $written, string $libraryId, string $path): Result
    {
        $mediaType = strtolower(trim($written));
        if ($mediaType !== MediaKind::UNKNOWN_PATH_TYPE && MediaKind::fromPathType($mediaType) === null) {
            $allowed = array_map(static fn(MediaKind $kind): string => $kind->value, MediaKind::cases());
            $invalid = PathMessage::of(
                'A path of library {library} has media_type "{written}", which may be {allowed}, or {unknown}: {path}',
                ['{path}' => $path],
                ['{library}' => $libraryId, '{written}' => $written, '{allowed}' => implode(', ', $allowed), '{unknown}' => MediaKind::UNKNOWN_PATH_TYPE],
            );

            return Result::invalidArgumentFailure($invalid->text(), LogLevel::Warning)
                ->withPathMessage($invalid)
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithString($mediaType, '', LogLevel::Debug);
    }

    /**
     * Sanitize a config key, meaning a connection or library id, into a lowercase slug.
     *
     * It is static because
     * {@see \App\Connections\Registry\ConnectionRegistry::getConnection()} also uses it to
     * resolve a connection by id.
     */
    public static function sanitizeKey(string $value): string
    {
        $value = strtolower(trim($value));
        $value = preg_replace('/[^a-z0-9._-]+/', '-', $value);
        return trim((string) $value, '-.');
    }

    /**
     * Normalize a connection base-URL path to `''` or to a path with a leading slash.
     *
     * It is part of a web address and names nothing on a disk, so a backslash a person typed is a
     * slash on every system, and {@see PathNormalizer}, which keeps one on Linux, is not asked. A
     * value saved as `/\sonarr` before that is read as `/sonarr`.
     *
     * It is static because
     * {@see \App\Connections\Registry\ConnectionRegistry::buildConnectionBaseUrl()} also uses it.
     */
    public static function normalizeBaseUrlPath(string $value): string
    {
        $value = trim(str_replace('\\', '/', $value), "/ \t\n\r\0\x0B");

        return $value === '' ? '' : '/' . $value;
    }

    private static function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_numeric($value)) {
            return (int) $value === 1;
        }
        if (is_string($value)) {
            return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true);
        }

        return false;
    }
}
