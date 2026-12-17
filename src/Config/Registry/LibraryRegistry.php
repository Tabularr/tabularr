<?php

declare(strict_types=1);

namespace App\Config\Registry;

use App\Config\Config;
use App\Config\LibraryPathMatcher;
use App\Config\Loading\ConfigDocumentLoader;
use App\Config\Loading\ConfigNormalizer;
use App\Config\Model\Library;
use App\Config\Model\LibraryKind;
use App\Config\Model\LibraryPath;
use App\Config\Model\MediaKind;
use App\Config\Model\TitleFolderException;
use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\MountMapResolver;
use App\Core\Utils\PathNormalizer;

/**
 * The single read API for media libraries and their paths defined in config.json.
 *
 * This owns everything that used to be a library method on {@see Config}
 * (`getLibraries`, `findLibraryPathForPath`, `getMediaKindForPath`,
 * `resolveConnectionForPath`, `getInotifyEnabledPaths`). Like {@see ConnectionRegistry} it
 * loads through {@see VersionedCache} (namespace {@see CacheNamespace::CONFIG_LIBRARIES}) so a
 * `saveLibraries()` in one worker refreshes every worker rather than leaving them on a
 * boot-time snapshot.
 *
 * A config.json entry is a library or a work folder, per {@see LibraryKind}. Every method
 * that answers whether a path is in a library reads libraries alone unless its name says it
 * reads work folders. A consumer that was not taught about work folders then treats one as
 * outside every library, which skips its files rather than misfiling them.
 *
 * The media type, title depth and episode notation lookups read the entry that owns the
 * path, work folders included. They say how a file's identity is measured, and a work folder
 * file is measured from the work folder. A path outside both reads the defaults.
 *
 * Resolved as a shared (singleton) instance by the DI container.
 */
class LibraryRegistry
{
    public function __construct(
        private readonly Config               $config,
        private readonly ConfigDocumentLoader $documentLoader,
        private readonly ConfigNormalizer     $normalizer,
        private readonly VersionedCache       $cache,
        private readonly ConnectionRegistry   $connectionRegistry,
        private readonly LoggerInterface      $logger,
        private readonly MountMapResolver     $mountMapResolver,
    ) {}

    /** @return list<Library> */
    public function getLibraries(): array
    {
        return $this->ofKind(LibraryKind::Library);
    }

    /** Reports music library availability from the versioned PHP configuration cache. */
    public function hasMusicLibraries(): bool
    {
        return $this->cache->get(CacheNamespace::CONFIG_LIBRARIES, 'has_music', fn(): bool => $this->hasPathOf(MediaKind::Music));
    }

    /** Reports whether a library path holds series, from the versioned PHP configuration cache. */
    public function hasSeriesLibraries(): bool
    {
        return $this->cache->get(CacheNamespace::CONFIG_LIBRARIES, 'has_series', fn(): bool => $this->hasPathOf(MediaKind::Series));
    }

    private function hasPathOf(MediaKind $kind): bool
    {
        foreach ($this->getLibraries() as $library) {
            foreach ($library->paths as $path) {
                if ($path->kind() === $kind) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return list<Library> */
    public function getWorkFolders(): array
    {
        return $this->ofKind(LibraryKind::WorkFolder);
    }

    /**
     * Every entry in config.json, libraries and work folders, in their stored order.
     *
     * The config sync and the file identity consumers read this. A consumer that drops the work
     * folders from it writes a config.json or a `libraries` table without them.
     *
     * @return list<Library>
     */
    public function getLibrariesAndWorkFolders(): array
    {
        return $this->all();
    }

    /** Whether a library path of config.json names no folder, so a row may belong to a library no path holds. */
    public function refusesAPath(): bool
    {
        return array_any($this->getLibrariesAndWorkFolders(), static fn(Library $library): bool => $library->refusedPaths !== []);
    }

    /**
     * Resolve a filesystem path to the library path that owns it (longest prefix).
     */
    public function findLibraryPathForPath(string $path): ?LibraryPath
    {
        return LibraryPathMatcher::match($this->getLibraries(), $this->mountMapResolver->resolveForMatch($path));
    }

    /**
     * Resolve a filesystem path to the library path or work folder path that owns it.
     *
     * The file identity consumers ask this, because a work folder file has a title path, a
     * media type and a trash layout measured from the work folder. Nesting between the two
     * kinds is refused at save, so at most one kind can own a path.
     */
    public function findLibraryOrWorkFolderPathForPath(string $path): ?LibraryPath
    {
        return LibraryPathMatcher::match($this->getLibrariesAndWorkFolders(), $this->mountMapResolver->resolveForMatch($path));
    }

    /**
     * The library or work folder that owns $path, with the path of it that does, or null when no
     * entry covers the path.
     *
     * @return array{Library, LibraryPath}|null
     */
    public function findLibraryForPath(string $path): ?array
    {
        $libraries = $this->getLibrariesAndWorkFolders();
        $match = LibraryPathMatcher::match($libraries, $this->mountMapResolver->resolveForMatch($path));
        if ($match === null) {
            return null;
        }
        foreach ($libraries as $library) {
            if (in_array($match, $library->paths, true)) {
                return [$library, $match];
            }
        }

        return null;
    }

    /**
     * The kind of media the library path or work folder covering $path holds, or null when
     * its media type is `unknown` or no entry covers the path.
     */
    public function getMediaKindForPath(string $path): ?MediaKind
    {
        return $this->findLibraryOrWorkFolderPathForPath($path)?->kind();
    }

    /**
     * How many folder levels below its library root the title folder holding $path sits, or 1
     * when the path matches no library or work folder.
     *
     * The owning path's {@see \App\Config\Model\TitleFolderLayout} answers it, so a title
     * folder exception counts. A path spelled so that the owning prefix cannot be cut from
     * it, such as a client drive letter, reads the path's own setting.
     */
    public function getTitleDepthForPath(string $path): int
    {
        $match = $this->findLibraryOrWorkFolderPathForPath($path);
        if ($match === null) {
            return 1;
        }

        $normalized = PathNormalizer::normalize($path);
        $length = strlen($match->path);
        $components = ($normalized[$length] ?? '') === '/' && PathNormalizer::equalsOnDisk(substr($normalized, 0, $length), $match->path)
            ? explode('/', substr($normalized, $length + 1))
            : [];

        return $match->titleFolderLayout()->titleComponentCount($components);
    }

    /**
     * The episode notations the library path owning $path reads.
     *
     * A path no library owns reads strict, which is what a file outside every library gets
     * asked about only by a test or a repair, and strict is the answer that invents nothing.
     */
    public function getEpisodeNotationsForPath(string $path): string
    {
        $match = $this->findLibraryOrWorkFolderPathForPath($path);

        return $match === null ? SettingsRegistry::LIBRARY_EPISODE_NOTATIONS_DEFAULT : $match->episodeNotations;
    }

    /**
     * The episode order chosen for the library path holding a path, or an empty string when the
     * path chooses none or no library owns it.
     */
    public function getEpisodeOrderForPath(string $path): string
    {
        $match = $this->findLibraryPathForPath($path);

        return $match === null ? SettingsRegistry::LIBRARY_EPISODE_ORDER_DEFAULT : $match->episodeOrder;
    }

    public function resolveConnectionForPath(string $path): ?Connection
    {
        $connectionId = $this->findLibraryPathForPath($path)?->connectionId;
        if ($connectionId === null || $connectionId === '') {
            return null;
        }

        $connection = $this->connectionRegistry->getConnection($connectionId);
        if ($connection === null || !$connection->enabled) {
            return null;
        }

        return $connection;
    }

    /**
     * Return all library path entries that have inotify_enabled = true. The
     * filesystem watcher ({@see \App\Library\Watch\WatchDuty}) reads these
     * to decide what to watch. `title_depth` and `title_folder_exceptions` let it map an
     * event path back to the changed title folder for a targeted scan.
     *
     * @return array<int, array{library_id: string, library_name: string, path: string, title_depth: int, title_folder_exceptions: list<TitleFolderException>}>
     */
    public function getInotifyEnabledPaths(): array
    {
        $result = [];
        foreach ($this->getLibraries() as $library) {
            foreach ($library->paths as $libraryPath) {
                if (!$libraryPath->inotifyEnabled) {
                    continue;
                }
                $result[] = [
                    'library_id'   => $library->id,
                    'library_name' => $library->name,
                    'path'         => $libraryPath->path,
                    'title_depth'  => $libraryPath->titleDepth,
                    'title_folder_exceptions' => $libraryPath->titleFolderExceptions,
                ];
            }
        }

        return $result;
    }

    /** @return list<Library> */
    private function ofKind(LibraryKind $kind): array
    {
        return array_values(array_filter(
            $this->all(),
            static fn(Library $library): bool => $library->kind === $kind,
        ));
    }

    /** @return list<Library> */
    private function all(): array
    {
        return $this->cache->get(
            CacheNamespace::CONFIG_LIBRARIES,
            'all',
            fn(): array => $this->load(),
        );
    }

    /** @return list<Library> */
    private function load(): array
    {
        $documentResult = $this->documentLoader->load($this->config->getConfigJsonPath());
        if ($documentResult->isFailure()) {
            $this->logger->error('Failed to load config document: ' . $documentResult->getMessage(), LogCategory::forClass(self::class));
            return [];
        }

        // Connection models are needed to validate each path's connection reference.
        $connections = [];
        foreach ($this->connectionRegistry->getConnections() as $connection) {
            $connections[$connection->id] = $connection;
        }

        $librariesResult = $this->normalizer->normalizeLibraries(
            (array) ($documentResult->getValue()['libraries'] ?? []),
            $connections,
            mountMap: $this->config->getMountMap(),
            missingConnections: null,
            keptBlankPaths: null,
        );
        if ($librariesResult->isFailure()) {
            $this->logger->error('Failed to normalize libraries: ' . $librariesResult->getMessage(), LogCategory::forClass(self::class));
            return [];
        }
        // The start has warned and Status names it, so a later read of the file logs at notice.
        foreach ($librariesResult->getValue() as $library) {
            if ($library->refusedPaths !== []) {
                $this->logger->notice(Library::blankPathRefusal($library->id), LogCategory::forClass(self::class));
            }
        }

        return $librariesResult->getValue();
    }
}
