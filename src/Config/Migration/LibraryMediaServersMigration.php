<?php

declare(strict_types=1);

namespace App\Config\Migration;

use App\Config\Config;
use App\Config\Loading\ConfigDocumentLoader;
use App\Config\Model\LibraryKind;
use App\Config\Writing\ConfigJsonStore;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRole;
use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\PathScopeCondition;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Core\Utils\SettingsPath;

/**
 * Writes `media_servers` into every config.json library path that lacks it.
 *
 * A path that set `media_servers_disabled` gets an empty list, which is None. A path with a
 * non-empty `media_server_connection_ids` keeps that list. A path with neither was Automatic,
 * and it gets every media-server connection that lists a live file under it in
 * `mediaserver_files`. That is evidence the app already holds, so the migration makes no
 * network request at boot. An Automatic path no server lists anything under gets an empty
 * list and one warning, so the Events page names it once.
 *
 * The key's absence is the marker, as it is for {@see LibraryReadOnlyMigration}. It runs from
 * {@see \App\Kernel\Bootstrap::initialize()} before the settings hydrator. A settings bundle
 * import and a backup restore save their libraries through the library save, which writes the
 * key on every path, so the boot run never sees their older paths.
 * {@see migrateBundleLibraries()} and {@see migrateRestoredLibraries()} apply the same rules
 * to those libraries before the save.
 *
 * See docs/MEDIA_SERVERS.md "Which servers serve a path".
 */
final class LibraryMediaServersMigration
{
    private const string CATEGORY = self::class;
    private const string KEY = 'media_servers';
    private const string RETIRED_LIST = 'media_server_connection_ids';
    private const string RETIRED_FLAG = 'media_servers_disabled';

    public function __construct(
        private readonly ConfigJsonStore      $configJsonStore,
        private readonly ConfigDocumentLoader $configDocumentLoader,
        private readonly Config               $config,
        private readonly ConnectionRegistry   $connectionRegistry,
        private readonly MainDatabase         $mainDatabase,
        private readonly SqliteRunnerFactory  $sqliteRunnerFactory,
        private readonly VersionedCache       $versionedCache,
        private readonly LibraryProjection    $libraryProjection,
        private readonly LoggerInterface      $logger,
        private readonly ResultHandler        $resultHandler,
    ) {}

    /** @return Result<int> the number of paths this run wrote the key into */
    public function run(): Result
    {
        $documentResult = $this->configDocumentLoader->load($this->config->getConfigJsonPath());
        if ($documentResult->isFailure()) {
            return $documentResult;
        }

        $document = $documentResult->getValue();
        $libraries = is_array($document['libraries'] ?? null) ? $document['libraries'] : [];
        if (self::automaticPaths($libraries) === null) {
            // The outcome on every boot past the first, so it is Debug.
            return Result::successWithInt(0, 'Every library path already names its media servers.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $choicesResult = $this->choices($libraries);
        if ($choicesResult->isFailure()) {
            // Without evidence every Automatic path would become None and stop syncing. The
            // key stays absent and the retired keys stay, so ConfigNormalizer reads each path
            // as it read before, and the next start tries again.
            return Result::databaseFailure(
                'Could not read which media servers list a file under each library path. config.json keeps its old media server settings, and the next start tries again.',
            )->withCause($choicesResult)->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $choices = $choicesResult->getValue();

        $applied = ['libraries' => [], 'written' => 0, 'unserved' => []];
        $mutateResult = $this->configJsonStore->mutate(
            $this->config->getConfigJsonPath(),
            function (array $document) use ($choices, &$applied): array {
                // Decided against the document `mutate()` re-read under its own lock, so a
                // writer between the two reads keeps its value.
                if (!is_array($document['libraries'] ?? null)) {
                    return $document;
                }
                $applied = $this->apply($document['libraries'], $choices);
                $document['libraries'] = $applied['libraries'];

                return $document;
            },
        )->log($this->resultHandler, __METHOD__);
        if ($mutateResult->isFailure()) {
            return Result::runtimeFailure('Could not record the media servers of each library path in config.json: ' . $mutateResult->getMessage())
                ->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        if ($applied['written'] === 0) {
            return Result::successWithInt(0, 'Another worker recorded the media servers first.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $this->warnUnserved($applied['unserved'], $choices['servers'], 'the upgrade');
        $this->versionedCache->bump(CacheNamespace::CONFIG_LIBRARIES)->log($this->resultHandler, __METHOD__);
        $this->libraryProjection->projectLibrariesFromConfig()->log($this->resultHandler, __METHOD__);

        // Notice rather than info. The install now carries a choice it did not have, and an
        // operator reading the log should see that it was made.
        return Result::successWithInt(
            $applied['written'],
            'Recorded the media servers of ' . $applied['written'] . ' library path(s) in config.json.',
            LogLevel::Notice,
        )->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * The libraries of a settings bundle, with `media_servers` written into every path that
     * lacks it by the rules {@see run()} applies.
     *
     * `$connections` are the bundle's own, which it imports before its libraries, so a path
     * that names one keeps it.
     *
     * @param array<array-key, mixed> $libraries
     * @param array<array-key, mixed> $connections
     * @return Result<array<array-key, mixed>>
     */
    public function migrateBundleLibraries(array $libraries, array $connections): Result
    {
        return $this->migrateDocumentLibraries($libraries, $connections, 'the settings import');
    }

    /**
     * The libraries of a backup's config.json snapshot, with `media_servers` written into
     * every path that lacks it by the rules {@see run()} applies.
     *
     * A restore applies the snapshot without a restart, and the restored database is the
     * evidence. `$connections` are the snapshot's own, which the restore applies first.
     *
     * @param array<array-key, mixed> $libraries
     * @param array<array-key, mixed> $connections
     * @return Result<array<array-key, mixed>>
     */
    public function migrateRestoredLibraries(array $libraries, array $connections): Result
    {
        return $this->migrateDocumentLibraries($libraries, $connections, 'the restore');
    }

    /**
     * @param array<array-key, mixed> $libraries
     * @param array<array-key, mixed> $connections
     * @return Result<array<array-key, mixed>>
     */
    private function migrateDocumentLibraries(array $libraries, array $connections, string $occasion): Result
    {
        if (self::automaticPaths($libraries) === null) {
            return Result::successWithArray($libraries, 'Every library path of ' . $occasion . ' names its media servers.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $choicesResult = $this->choices($libraries, self::documentMediaServers($connections));
        if ($choicesResult->isFailure()) {
            return $choicesResult;
        }
        $choices = $choicesResult->getValue();

        $applied = $this->apply($libraries, $choices);
        $this->warnUnserved($applied['unserved'], $choices['servers'], $occasion);

        return Result::successWithArray(
            $applied['libraries'],
            'Recorded the media servers of ' . $applied['written'] . ' library path(s) for ' . $occasion . '.',
            LogLevel::Info,
        )->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * What each path may get: every media-server connection key, and for each Automatic path
     * the keys that list a live file under it.
     *
     * @param array<array-key, mixed> $libraries
     * @param list<string> $documentServers media-server keys the document brings with it
     * @return Result<array{servers: list<string>, evidence: array<string, list<string>>}>
     */
    private function choices(array $libraries, array $documentServers = []): Result
    {
        $serversResult = $this->mediaServers($documentServers);
        if ($serversResult->isFailure()) {
            return $serversResult;
        }
        $servers = $serversResult->getValue();
        $evidenceResult = $this->evidence(self::automaticPaths($libraries) ?? [], $servers['ids']);
        if ($evidenceResult->isFailure()) {
            return $evidenceResult;
        }

        return Result::successWithArray(
            ['servers' => $servers['keys'], 'evidence' => $evidenceResult->getValue()],
            'Read the media servers each library path may get.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Writes the key into every path of `$libraries` that lacks it.
     *
     * @param array<array-key, mixed> $libraries
     * @param array{servers: list<string>, evidence: array<string, list<string>>} $choices
     * @return array{libraries: array<array-key, mixed>, written: int, unserved: list<string>}
     */
    private function apply(array $libraries, array $choices): array
    {
        $written = 0;
        $unserved = [];
        foreach ($libraries as &$library) {
            if (!is_array($library) || !is_array($library['paths'] ?? null)) {
                continue;
            }
            $workFolder = Cast::toString($library['kind'] ?? '') === LibraryKind::WorkFolder->value;
            foreach ($library['paths'] as &$path) {
                if (!is_array($path) || array_key_exists(self::KEY, $path)) {
                    continue;
                }
                $list = $this->listFor($path, $workFolder, $choices['evidence'], $choices['servers']);
                if ($list === null) {
                    $list = [];
                    $unserved[] = Cast::toString($path['path'] ?? '');
                }
                unset($path[self::RETIRED_LIST], $path[self::RETIRED_FLAG]);
                $path[self::KEY] = $list;
                $written++;
            }
            unset($path);
        }
        unset($library);

        return ['libraries' => $libraries, 'written' => $written, 'unserved' => $unserved];
    }

    /**
     * Logs one warning per Automatic path that got no server, so the Events page names it
     * once. An install with no media server warns about nothing, because no server served
     * any path before either.
     *
     * @param list<string> $unserved
     * @param list<string> $servers
     */
    private function warnUnserved(array $unserved, array $servers, string $occasion): void
    {
        if ($servers === []) {
            return;
        }
        foreach ($unserved as $path) {
            $this->logger->warning(
                'Library path ' . LogText::path($path) . ' has no media server after ' . $occasion . ', because no server lists a file under it.'
                . ' Open the path in ' . SettingsPath::Libraries->value . ' to see which servers have its folder.',
                LogCategory::forClass(self::CATEGORY),
            );
        }
    }

    /**
     * The paths that lack the key and were Automatic, or null when no path lacks the key.
     *
     * @param array<array-key, mixed> $libraries
     * @return list<string>|null
     */
    private static function automaticPaths(array $libraries): ?array
    {
        $missing = false;
        $paths = [];
        foreach ($libraries as $library) {
            if (!is_array($library) || !is_array($library['paths'] ?? null)) {
                continue;
            }
            $workFolder = Cast::toString($library['kind'] ?? '') === LibraryKind::WorkFolder->value;
            foreach ($library['paths'] as $path) {
                if (!is_array($path) || array_key_exists(self::KEY, $path)) {
                    continue;
                }
                $missing = true;
                if (!$workFolder && !Cast::toBool($path[self::RETIRED_FLAG] ?? false) && self::retiredList($path) === []) {
                    $paths[] = Cast::toString($path['path'] ?? '');
                }
            }
        }

        return $missing ? $paths : null;
    }

    /**
     * The list one path gets, or null for an Automatic path no server lists a file under.
     *
     * @param array<array-key, mixed> $path
     * @param array<string, list<string>> $evidence matched path to the keys that list a file under it
     * @param list<string> $servers every media-server connection key
     * @return list<string>|null
     */
    private function listFor(array $path, bool $workFolder, array $evidence, array $servers): ?array
    {
        if ($workFolder || Cast::toBool($path[self::RETIRED_FLAG] ?? false)) {
            return [];
        }

        $retired = self::retiredList($path);
        if ($retired !== []) {
            // A key naming a connection that is gone fails the write's validation and leaves
            // every path unmigrated, so only known media servers are kept.
            return array_values(array_intersect($retired, $servers));
        }

        $listed = $evidence[$this->matchKey(Cast::toString($path['path'] ?? ''))] ?? [];
        // Sorted, so the list does not depend on the order SQLite returns the connections in.
        sort($listed);

        return $listed === [] ? null : $listed;
    }

    /**
     * @param array<array-key, mixed> $path
     * @return list<string>
     */
    private static function retiredList(array $path): array
    {
        $keys = [];
        foreach (is_array($path[self::RETIRED_LIST] ?? null) ? $path[self::RETIRED_LIST] : [] as $raw) {
            $key = trim(Cast::toString($raw));
            if ($key !== '' && !in_array($key, $keys, true)) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /**
     * Every media-server connection key in config.json and in `$documentServers`, and the row
     * id of each that has one.
     *
     * @param list<string> $documentServers
     * @return Result<array{keys: list<string>, ids: array<string, int>}>
     */
    private function mediaServers(array $documentServers = []): Result
    {
        $keys = [];
        foreach ($this->connectionRegistry->getConnections() as $connection) {
            if (ConnectionRole::forType($connection->type) === ConnectionRole::MediaServer) {
                $keys[] = $connection->id;
            }
        }
        $keys = array_values(array_unique([...$keys, ...$documentServers]));
        if ($keys === []) {
            return Result::successWithArray(['keys' => [], 'ids' => []], 'No media server is configured.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $runner = $this->sqliteRunnerFactory->createStatementRunner($this->mainDatabase->getDb(), $this->logger);
        $rowsResult = $runner->fetchAll(
            'SELECT id, config_key FROM connections WHERE deleted_at IS NULL',
            [],
            'mediaServers',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($rowsResult->isFailure()) {
            return $rowsResult;
        }
        $ids = [];
        foreach ($rowsResult->getValue() as $row) {
            $key = RowCast::string($row['config_key']);
            if (in_array($key, $keys, true)) {
                $ids[$key] = RowCast::int($row['id']);
            }
        }

        return Result::successWithArray(['keys' => $keys, 'ids' => $ids], 'Read the media-server connections.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * The media-server keys of a document's connections, a config.json map keyed by id or a
     * bundle's list of rows that carry it.
     *
     * @param array<array-key, mixed> $connections
     * @return list<string>
     */
    private static function documentMediaServers(array $connections): array
    {
        $keys = [];
        foreach ($connections as $key => $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = trim(Cast::toString($row['id'] ?? (is_string($key) ? $key : '')));
            if ($id !== '' && ConnectionRole::forType(Cast::toString($row['type'] ?? '')) === ConnectionRole::MediaServer) {
                $keys[] = $id;
            }
        }

        return $keys;
    }

    /**
     * For each Automatic path, the media-server keys that list a live file under it.
     *
     * It runs one `EXISTS` per path and connection, on a `file_path` range from
     * {@see PathScopeCondition}. The index hint keeps SQLite seeking the range rather than
     * walking every live file per statement. A connection that lists nothing under a path
     * walks all of its files, so the misses set the cost. 21 paths and 4 connections took
     * 8.6 s warm and 21 s cold on the 710,000-file reference library of 2026-10-17, and 33 s without
     * the hint.
     *
     * @param list<string> $paths
     * @param array<string, int> $serverIds
     * @return Result<array<string, list<string>>>
     */
    private function evidence(array $paths, array $serverIds): Result
    {
        $evidence = [];
        if ($paths === [] || $serverIds === []) {
            return Result::successWithArray($evidence, 'No path or server to look up.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $runner = $this->sqliteRunnerFactory->createStatementRunner($this->mainDatabase->getDb(), $this->logger);
        foreach ($paths as $rawPath) {
            $path = $this->matchKey($rawPath);
            $scope = PathScopeCondition::chunks([$path], [])[0] ?? null;
            if ($path === '' || $path === '/' || $scope === null || isset($evidence[$path])) {
                continue;
            }
            $evidence[$path] = [];
            foreach ($serverIds as $key => $connectionId) {
                /* sql-identifier: the index hint is a class constant and the scope is a PathScopeCondition fragment */
                $hitResult = $runner->fetchOne(
                    'SELECT EXISTS (
                        SELECT 1 FROM media_files mf' . PathScopeCondition::LIVE_SCOPE_INDEX_HINT . '
                        JOIN mediaserver_files msf ON msf.media_file_id = mf.id
                        WHERE mf.deleted_at IS NULL AND msf.connection_id = :connection_id AND (' . $scope->sql . ')
                    ) AS hit',
                    [':connection_id' => [$connectionId, SQLITE3_INTEGER], ...$scope->bindings],
                    'evidence',
                    LogCategory::forClass(self::CATEGORY),
                );
                if ($hitResult->isFailure()) {
                    return $hitResult;
                }
                if (RowCast::int($hitResult->getValue()['hit'] ?? 0) === 1) {
                    $evidence[$path][] = $key;
                }
            }
        }

        return Result::successWithArray($evidence, 'Read which media servers list a file under each path.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /** The path as `media_files.file_path` spells it, through the mount map the normalizer reads. */
    private function matchKey(string $path): string
    {
        return PathNormalizer::normalize($this->config->getMountMap()->mapClientToServer(trim($path)));
    }
}
