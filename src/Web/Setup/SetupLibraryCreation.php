<?php

declare(strict_types=1);

namespace App\Web\Setup;

use App\Config\Config;
use App\Config\Model\Library;
use App\Config\Model\LibraryDefaultView;
use App\Config\Model\LibraryIds;
use App\Config\Model\MediaKind;
use App\Config\Registry\LibraryRegistry;
use App\Connections\Registry\ConnectionPathMappingStore;
use App\Core\Files\DiskOps;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Access\LibraryRootWriteVerifier;
use App\Library\Services\LibraryConfigSyncService;
use App\Library\Services\LibraryWriteOrigin;

/**
 * Creates the libraries the Libraries step has checked, through the library and path services
 * the Libraries page uses.
 *
 * A folder a connection names that this machine does not have arrives with the folder the user
 * chose for it. That pair is written first as a path mapping on the connection, the record the
 * path mapping dialog edits, and the library path is the chosen folder. Every library is then
 * added in one save, under the rules every library save follows. A save refused after that puts
 * the path mappings back, so it leaves nothing behind. Title Folders, Access, and Monitoring
 * take the path dialog's defaults, and NFO reading takes Read NFO Files from the Connections step.
 * A library the step's Add Library dialog adds takes the Default View of its folder's media type. Nothing is scanned: the First Scan
 * step or the Start First Scan button scans the new libraries, and no schedule does before that.
 *
 * Every folder is asked about through {@see UnreachableRootGuard} first, so a share that is
 * asleep refuses the save after the patience rather than holding it.
 */
class SetupLibraryCreation
{
    /** The key of the folder of a library the step's Add Library dialog adds, which `app/setup-libraries` writes. */
    public const string DIALOG_PATH_KEY = 'new';

    public function __construct(
        private readonly LibraryConfigSyncService   $libraryConfigSyncService,
        private readonly ConnectionPathMappingStore $mappingStore,
        private readonly LibraryRootWriteVerifier   $libraryRootWriteVerifier,
        private readonly LibraryRegistry            $libraryRegistry,
        private readonly UnreachableRootGuard       $rootGuard,
        private readonly ResultHandler              $resultHandler,
        private readonly Config                     $config,
    ) {}

    /**
     * @param list<mixed> $plans each checked library as the step posts it, see {@see entryFor()}
     * @param array<array-key, mixed> $chosen the folder chosen for each missing folder, by its key
     * @return Result<list<Library>> the libraries created
     */
    public function create(array $plans, array $chosen): Result
    {
        $held = $this->libraryConfigSyncService->heldRefusal(LibraryWriteOrigin::ConfigFile);
        if ($held !== null) {
            return $held;
        }

        $entries = [];
        $mappings = [];
        $takenIds = array_map(static fn(Library $library): string => $library->id, $this->libraryRegistry->getLibrariesAndWorkFolders());
        foreach ($plans as $plan) {
            $entry = $this->entryFor(is_array($plan) ? $plan : [], $chosen, $takenIds, $mappings);
            if ($entry->isFailure()) {
                return $entry;
            }
            $entries[] = $entry->getValue();
        }
        if ($entries === []) {
            return Result::successWithArray([], 'No library was checked.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $unanswered = $this->folderRefusal($entries, $mappings);
        if ($unanswered !== null) {
            return $unanswered;
        }

        $before = [];
        $refusal = null;
        foreach ($mappings as $connectionId => $rules) {
            $before[$connectionId] = $this->mappingStore->mappingsFor($connectionId);
            $written = $this->writeMappings($before[$connectionId], $connectionId, $rules);
            if ($written->isFailure()) {
                unset($before[$connectionId]);
                $refusal = $written;
                break;
            }
        }
        if ($refusal !== null) {
            $this->putMappingsBack($before);

            return $refusal;
        }

        $created = $this->libraryConfigSyncService->addLibraries($entries);
        if ($created->isFailure()) {
            $this->putMappingsBack($before);

            return $created;
        }

        // Whether the app can write into each new root, as the path dialog's save asks.
        $roots = [];
        foreach ($entries as $entry) {
            foreach ($entry['paths'] as $path) {
                $roots[] = $path['path'];
            }
        }
        $this->libraryRootWriteVerifier->verify($roots);

        return $created;
    }

    /**
     * The config.json entry of one posted library, and the path mapping each of its missing
     * folders asks for, added to `$mappings` by connection id.
     *
     * A posted library is `{name, paths: [{key, folder, local, media_type, manager, servers,
     * mapping}]}`, where `mapping` names the connection of a missing folder and `$chosen`
     * holds the folder chosen for it under `key`. The one folder of a library the dialog adds
     * has the key {@see self::DIALOG_PATH_KEY}.
     *
     * @param array<array-key, mixed> $plan
     * @param array<array-key, mixed> $chosen
     * @param list<string> $takenIds grows by the id this entry takes
     * @param array<string, list<array{remote: string, local: string}>> $mappings
     * @return Result<array{id: string, name: string, description: string, default_view: string, paths: list<array{path: string, media_type: string, title_depth: int, inotify_enabled: bool, read_only: bool, media_servers: list<string>, read_nfo: bool, connection_id?: string}>}>
     */
    private function entryFor(array $plan, array $chosen, array &$takenIds, array &$mappings): Result
    {
        $name = trim(Cast::toString($plan['name'] ?? ''));
        $rawPaths = is_array($plan['paths'] ?? null) ? array_values($plan['paths']) : [];
        if ($name === '' || $rawPaths === []) {
            return self::refused('A checked library arrived without its name or its folders. Load the step again and retry.');
        }

        $paths = [];
        foreach ($rawPaths as $rawPath) {
            $rawPath = is_array($rawPath) ? $rawPath : [];
            $folder = trim(Cast::toString($rawPath['folder'] ?? ''));
            $mappingConnection = trim(Cast::toString($rawPath['mapping'] ?? ''));
            $local = trim(Cast::toString($rawPath['local'] ?? ''));
            if ($mappingConnection !== '') {
                $local = trim(Cast::toString($chosen[Cast::toString($rawPath['key'] ?? '')] ?? ''));
                if ($local === '') {
                    return self::refused(sprintf('Choose the folder this computer calls %s for %s, or uncheck %s.', $folder, $name, $name));
                }
                $mappings[$mappingConnection][] = ['remote' => $folder, 'local' => $local];
            }
            if ($local === '') {
                return self::refused('A folder of ' . $name . ' arrived without its path. Load the step again and retry.');
            }
            if (!PathNormalizer::isAbsolute($local)) {
                return self::refused(sprintf('%s is not the full path of a folder. Choose the folder that holds %s.', $local, $name));
            }

            $mediaType = Cast::toString($rawPath['media_type'] ?? '');
            $mediaType = MediaKind::tryFrom($mediaType)->value ?? MediaKind::UNKNOWN_PATH_TYPE;
            $servers = [];
            foreach (is_array($rawPath['servers'] ?? null) ? $rawPath['servers'] : [] as $server) {
                $server = trim(Cast::toString($server));
                if ($server !== '' && !in_array($server, $servers, true)) {
                    $servers[] = $server;
                }
            }
            $path = [
                'path'            => $local,
                'media_type'      => $mediaType,
                // The path dialog's defaults: a music folder holds artist, then album.
                'title_depth'     => $mediaType === MediaKind::Music->value ? 2 : 1,
                'inotify_enabled' => true,
                'read_only'       => false,
                'media_servers'   => $servers,
                // Read NFO Files from the Connections step, which every new path starts with.
                'read_nfo'        => $this->config->settingBool(SetupConnections::READ_NFO),
            ];
            $manager = trim(Cast::toString($rawPath['manager'] ?? ''));
            if ($manager !== '') {
                $path['connection_id'] = $manager;
            }
            $paths[] = $path;
        }

        $id = LibraryIds::fromName($name, $takenIds);
        $takenIds[] = $id;

        // The Add Library dialog adds a library with its first folder, so that folder's media type
        // names the view the Media page switches to for it. A library the apps reported keeps
        // Last Used, and so does every library Settings adds, which has no folder yet.
        $fromDialog = count($rawPaths) === 1 && Cast::toString(is_array($rawPaths[0]) ? $rawPaths[0]['key'] ?? '' : '') === self::DIALOG_PATH_KEY;
        $defaultView = $fromDialog ? LibraryDefaultView::forMediaKind(MediaKind::tryFrom($paths[0]['media_type'])) : LibraryDefaultView::LastUsed;

        return Result::successWithArray(['id' => $id, 'name' => $name, 'description' => '', 'default_view' => $defaultView->value, 'paths' => $paths], '', LogLevel::Debug);
    }

    /**
     * The refusal of the first folder that does not answer or that the user chose and is not a
     * folder, or null. A folder a connection named that has gone since is left to the save,
     * which says why this computer cannot open it.
     *
     * @param list<array{name: string, paths: list<array{path: string}>, ...}> $entries
     * @param array<string, list<array{remote: string, local: string}>> $mappings
     * @return Result<never>|null
     */
    private function folderRefusal(array $entries, array $mappings): ?Result
    {
        $chosen = array_column(array_merge(...array_values($mappings)), 'local');
        $names = [];
        foreach ($entries as $entry) {
            foreach ($entry['paths'] as $path) {
                $names[$path['path']] ??= $entry['name'];
            }
        }
        $paths = array_map(strval(...), array_keys($names));
        $answers = $this->rootGuard->ask(array_map(static fn(string $path): array => [DiskOps::IS_DIR, $path], $paths));
        foreach ($paths as $index => $path) {
            $answer = $answers[$index] ?? null;
            if ($answer === null) {
                return self::refused(sprintf('%s does not answer. Save again once it does, or uncheck %s.', $path, $names[$path]));
            }
            if ($answer !== true && in_array($path, $chosen, true)) {
                return self::refused(sprintf('%s is not a folder on this computer. Choose the folder that holds %s.', $path, $names[$path]));
            }
        }

        return null;
    }

    /**
     * Puts the rules first among the connection's path mappings, so each is the folder a path
     * is translated to. Every other rule stays, one for the same folder too, because a service
     * that shows one tree may be reached here by more than one route.
     *
     * @param list<array{remote: string, local: string}> $existing
     * @param list<array{remote: string, local: string}> $rules
     * @return Result<mixed>
     */
    private function writeMappings(array $existing, string $connectionId, array $rules): Result
    {
        return $this->mappingStore->replaceFor($connectionId, [...$rules, ...$existing]);
    }

    /**
     * Stores each connection's path mappings as they were before a save that was refused.
     *
     * @param array<string, list<array{remote: string, local: string}>> $before
     */
    private function putMappingsBack(array $before): void
    {
        foreach ($before as $connectionId => $rules) {
            $this->mappingStore->replaceFor((string) $connectionId, $rules)->log($this->resultHandler, __METHOD__);
        }
    }

    /** @return Result<never> */
    private static function refused(string $message): Result
    {
        return Result::invalidArgumentFailure($message, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
    }
}
