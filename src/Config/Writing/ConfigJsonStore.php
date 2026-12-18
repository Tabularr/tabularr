<?php

declare(strict_types=1);

namespace App\Config\Writing;

use App\Config\ConfigSchema;
use App\Config\Loading\ConfigDocumentLoader;
use App\Config\Loading\ConfigNormalizer;
use App\Config\Model\Library;
use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;

/**
 * The single owner of the config.json read-modify-write cycle.
 *
 * A caller supplies an `$edit` closure that transforms the decoded document, and the store
 * does everything else once, in one place.
 *
 * It loads and decodes the file through {@see ConfigDocumentLoader}. It applies the schema
 * housekeeping every write needs, setting `schema_version` and dropping the legacy
 * `servarrs` key, the legacy `global_config` directory and connection keys, the legacy
 * `path_mappings.windows_mounts` key, and the libraries and connections the database holds
 * now. A config.json from a version that kept them keeps them and its own schema version
 * until the start that follows the update moves them into the database. It validates the
 * result through the shared {@see ConfigNormalizer} before committing, so a serialization
 * defect can never leave a half-written config.json. It writes to disk and bumps
 * {@see CacheNamespace::CONFIG_GLOBAL} so every worker re-reads the file.
 *
 * Being the one choke point for config.json writes is what makes the bump reliable. No
 * caller can write the file without invalidating every other worker's overlay.
 */
final class ConfigJsonStore
{
    /** The config document schema version written on every mutation. */
    public const int SCHEMA_VERSION = ConfigSchema::VERSION;

    public function __construct(
        private readonly ConfigDocumentLoader $documentLoader,
        private readonly ConfigNormalizer     $normalizer,
        private readonly VersionedCache       $versionedCache,
        private readonly ResultHandler        $resultHandler,
    ) {}

    /** Checks that a save can read and parse its existing config document.
     * @return Result<array<string, mixed>>
     */
    public function read(string $configPath): Result
    {
        return $this->documentLoader->load($configPath);
    }

    /**
     * Read config.json, apply `$edit`, validate, and persist, validating before the
     * overwrite. It returns the normalized models of any libraries and connections the written
     * document still names, which only a config.json from a version that kept them does.
     *
     * @param callable(array<string, mixed>): array<string, mixed> $edit transforms the decoded document
     * @return Result<array{connections: array<string, Connection>, libraries: list<Library>}>
     */
    public function mutate(string $configPath, callable $edit): Result
    {
        // The lock is held across the whole read-modify-write. Two writers that merely take
        // turns on the write still lose an update, because each decided what to write from
        // a document read before the other's write landed, so the later one puts back a
        // version missing the earlier one's change. Renaming a connection in one tab while
        // saving its path mappings in another is that case, and nothing reports it.
        $lock = $this->acquireLock($configPath);

        try {
            return $this->mutateUnderLock($configPath, $edit);
        } finally {
            if ($lock !== null) {
                @flock($lock, LOCK_UN);
                @fclose($lock);
            }
        }
    }

    /**
     * @param callable(array<string, mixed>): array<string, mixed> $edit
     * @return Result<array{connections: array<string, Connection>, libraries: list<Library>}>
     */
    private function mutateUnderLock(string $configPath, callable $edit): Result
    {
        $documentResult = $this->documentLoader->load($configPath);
        if ($documentResult->isFailure()) {
            return $documentResult;
        }

        $document = $this->withHousekeeping(self::keepingHandEditedKeys($documentResult->getValue(), $edit($documentResult->getValue())));

        // Validate the serialized document before overwriting the live file.
        $validResult = $this->validate($document);
        if ($validResult->isFailure()) {
            return $validResult;
        }
        $models = $validResult->getValue();

        $encoded = Json::encodeValue($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($encoded === null) {
            return Result::invalidJsonFailure('Failed encoding updated config JSON.')->withCategory(LogCategory::forClass(self::class));
        }
        // This is always a line feed and never PHP_EOL. On Windows PHP_EOL is a carriage
        // return and a line feed, so a save from a Windows-hosted run would rewrite the
        // trailing newline and churn the file against a Linux deployment. Line endings are
        // LF everywhere by project rule.
        $writeResult = $this->writeAtomically($configPath, $encoded . "\n");
        if ($writeResult->isFailure()) {
            return $writeResult;
        }

        // Invalidate the file overlay so every FrankenPHP worker re-reads config.json on its
        // next request, through ConfigSettingsHydrator into Config::refreshFromDocument,
        // rather than serving boot-time values. It is best-effort: it is logged and never
        // fails the write that already succeeded. A caller that also bumps its own
        // namespace double-bumps harmlessly, because
        // versions are monotonic and cheap.
        $this->versionedCache->bump(CacheNamespace::CONFIG_GLOBAL)->log($this->resultHandler, __METHOD__);

        return Result::successWithArray($models, 'Config file written.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * $edited with each of {@see SettingsRegistry::HAND_EDITED_KEYS} as $current holds it, so no
     * write through this store changes one. A caller that rewrites the whole document, as a
     * rollback does, keeps the value a person set since.
     *
     * @param array<string, mixed> $current
     * @param array<string, mixed> $edited
     * @return array<string, mixed>
     */
    private static function keepingHandEditedKeys(array $current, array $edited): array
    {
        $before = is_array($current['global_config'] ?? null) ? $current['global_config'] : [];
        $after = is_array($edited['global_config'] ?? null) ? $edited['global_config'] : [];
        foreach (SettingsRegistry::HAND_EDITED_KEYS as $key) {
            if (array_key_exists($key, $before)) {
                $after[$key] = $before[$key];
            } else {
                unset($after[$key]);
            }
        }
        if ($after !== [] || array_key_exists('global_config', $edited)) {
            $edited['global_config'] = $after;
        }

        return $edited;
    }

    /**
     * The typed models of a config document, or the reason {@see mutate()} would refuse to
     * write it. It writes nothing, so a caller can check an edit before it runs.
     *
     * @param array<string, mixed> $document
     * @return Result<array{connections: array<string, Connection>, libraries: list<Library>}>
     */
    public function validate(array $document): Result
    {
        $connectionsResult = $this->normalizer->normalizeConnections((array) ($document['connections'] ?? []));
        if ($connectionsResult->isFailure()) {
            return $connectionsResult;
        }
        $librariesResult = $this->normalizer->normalizeLibraries(
            (array) ($document['libraries'] ?? []),
            $connectionsResult->getValue(),
            missingConnections: null,
            keptBlankPaths: null,
        );
        if ($librariesResult->isFailure()) {
            return $librariesResult;
        }

        return Result::successWithArray([
            'connections' => $connectionsResult->getValue(),
            'libraries'   => $librariesResult->getValue(),
        ], 'Config document is valid.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The schema housekeeping every write applies, in one place.
     *
     * @param array<string, mixed> $document
     * @return array<string, mixed>
     */
    private function withHousekeeping(array $document): array
    {
        if (!ConfigSchema::holdsLibrariesAndConnections($document)) {
            $document['schema_version'] = self::SCHEMA_VERSION;
            unset($document['libraries'], $document['connections']);
        }
        unset($document['servarrs']);
        /** @var array<string, mixed> $globalConfig */
        $globalConfig = (array) ($document['global_config'] ?? []);
        $document['global_config'] = $this->stripLegacyGlobalConfigKeys($globalConfig);

        return $this->stripLegacyPathMappingKeys($document);
    }

    /**
     * Take the config.json write lock, or report why not.
     *
     * It uses a separate `.lock` file rather than config.json itself. The write below
     * replaces the file by rename, so a lock held on the old file would be a lock on
     * something no longer at that path. It is best-effort. A data root this process cannot
     * create a lock file in is one where the write is about to fail for the same reason, and
     * refusing to save because the lock could not be taken would turn a race into an outage.
     *
     * @return resource|null
     */
    private function acquireLock(string $configPath)
    {
        $handle = @fopen($configPath . '.lock', 'c');
        if ($handle === false) {
            Result::fileSystemFailure('Could not open the config.json lock file; writing unserialized.')
                ->withCategory(LogCategory::forClass(self::class))->log($this->resultHandler, __METHOD__);

            return null;
        }
        if (!@flock($handle, LOCK_EX)) {
            @fclose($handle);
            Result::fileSystemFailure('Could not lock config.json; writing unserialized.')
                ->withCategory(LogCategory::forClass(self::class))->log($this->resultHandler, __METHOD__);

            return null;
        }

        return $handle;
    }

    /**
     * Put the new document in place in one step.
     *
     * `file_put_contents()` onto the live path truncates first, so a crash or a full disk
     * mid-write leaves a config.json that is neither the old one nor the new one, and this
     * file is the only store of the machine's wiring and the settings it holds. Writing
     * beside it and renaming means a reader sees one document or the other and never half
     * of one. It is the same temp-then-rename shape as
     * {@see \App\Core\Lifecycle\PowerIntentFile}.
     *
     * @return Result<bool>
     */
    private function writeAtomically(string $configPath, string $contents): Result
    {
        $temporaryPath = $configPath . '.' . getmypid() . '.tmp';
        if (@file_put_contents($temporaryPath, $contents, LOCK_EX) !== strlen($contents)) {
            if (is_file($temporaryPath) && !@unlink($temporaryPath)) {
                Result::fileSystemFailure('Failed removing the replacement config file: ' . LogText::path($temporaryPath), LogLevel::Warning)
                    ->withCategory(LogCategory::forClass(self::class))->log($this->resultHandler, __METHOD__);
            }

            return Result::fileSystemFailure('Failed writing the replacement config.json.')->withCategory(LogCategory::forClass(self::class));
        }

        // The live file's own mode is carried over rather than inherited from the umask. A
        // deployment that tightened or widened it said so, and a save must not be the thing
        // that changes it back without a word.
        $mode = @fileperms($configPath);
        if ($mode !== false) {
            @chmod($temporaryPath, $mode & 0777);
        }

        // Where the platform allows it this is one directory-entry swap, so a reader sees
        // the old document or the new one and never a partial file.
        if (@rename($temporaryPath, $configPath)) {
            return Result::successWithBool(true, 'Config file replaced.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        // Not every directory permits it, and the fallback is a plain overwrite rather than
        // a failure. Replacing a name needs delete rights on the entry, which some Windows
        // directories withhold even from the process that created the file. C:\Windows\Temp
        // is one, and it is what `sys_get_temp_dir()` returns there. A plain overwrite needs
        // only write rights and still succeeds. Refusing to save at all in that case would
        // trade a rare torn write for a certain outage, so the write goes in place and only
        // the atomicity is lost.
        // Windows refuses to delete a read-only replacement file.
        @chmod($temporaryPath, 0600);
        if (!@unlink($temporaryPath)) {
            Result::fileSystemFailure('Failed removing the replacement config file: ' . LogText::path($temporaryPath), LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class))->log($this->resultHandler, __METHOD__);
        }
        if (@file_put_contents($configPath, $contents) !== strlen($contents)) {
            return Result::fileSystemFailure('Failed writing config.json, which may now be incomplete.')->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithBool(
            true,
            'Config file written in place; this folder does not permit an atomic replace.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Remove the legacy `global_config` keys the connections and libraries replaced. They
     * are stripped on every write, so an old config.json is cleaned up the first time it is
     * saved.
     *
     * @param array<string, mixed> $globalConfig
     * @return array<string, mixed>
     */
    private function stripLegacyGlobalConfigKeys(array $globalConfig): array
    {
        unset(
            $globalConfig['videos_dir'],
            $globalConfig['series_dir'],
            $globalConfig['music_dir'],
            $globalConfig['tdarr_base_url'],
            $globalConfig['sonarr_base_url'],
            $globalConfig['radarr_base_url'],
            $globalConfig['sonarr_api_key'],
            $globalConfig['radarr_api_key'],
        );

        return $globalConfig;
    }

    /**
     * Remove the legacy `path_mappings.windows_mounts` key, renamed to `client_mounts`
     * when the mount map became direction-neutral.
     *
     * Nothing reads the old key, because this codebase keeps no backwards-compatibility
     * read paths, which is why it has to be stripped rather than left alone. An unread key
     * that stays in the file forever is dead weight a future reader could mistake for live
     * config. It is the same reasoning, and the same strip-on-write mechanism, as
     * {@see stripLegacyGlobalConfigKeys()}.
     *
     * A config.json still carrying only `windows_mounts` does not lose its mapping without
     * a word. An absent `client_mounts` normalizes to ConfigNormalizer's built-in default
     * rather than to an empty map.
     *
     * @param array<string, mixed> $document
     * @return array<string, mixed>
     */
    private function stripLegacyPathMappingKeys(array $document): array
    {
        if (!isset($document['path_mappings']) || !is_array($document['path_mappings'])) {
            return $document;
        }

        $pathMappings = $document['path_mappings'];
        unset($pathMappings['windows_mounts']);
        if (array_key_exists('client_mounts', $pathMappings)
            && !array_key_exists('client_filesystem', $pathMappings)) {
            $pathMappings['client_filesystem'] = SettingsRegistry::CONFIG_DEFAULT_CLIENT_FILESYSTEM;
        }
        $document['path_mappings'] = $pathMappings;

        return $document;
    }
}
