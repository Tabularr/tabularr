<?php

declare(strict_types=1);

namespace App\Library\Services;

use App\Core\Utils\NameMark;
use App\Config\Loading\ConfigNormalizer;
use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Config\Registry\LibraryRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\KeptConnections;
use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\MessageAudience;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\BulkDeletionAssessment;
use App\Library\Cleanup\BulkDeletionGuard;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Libraries\LibraryRepository;

/**
 * Imports a document of libraries and connections, in the shape config.json gave them, into the
 * tables, which are their one store.
 *
 * It is the one place that reads such a document, at three times:
 *
 * - The update from a version that kept them in config.json too, which imports config.json's
 *   blocks a last time, see {@see replace()}.
 * - A new database, which imports the copy, see {@see replace()}.
 * - The restore of a backup made by such a version, whose config.json snapshot holds settings its
 *   tables do not, see {@see merge()}.
 *
 * A connection is only ever added or updated here, never removed, because a connection leaves only
 * by Delete Connection. One whose connection ID the document gives another service stays, turned
 * off and with its data, and the Events page says so.
 */
final class LibrariesAndConnectionsImport
{
    public function __construct(
        private readonly ConfigNormalizer $normalizer,
        private readonly ConnectionRepository $connectionRepository,
        private readonly ConnectionRegistry $connectionRegistry,
        private readonly LibraryRegistry $libraryRegistry,
        private readonly LibraryRepository $libraryRepository,
        private readonly LibrariesAndConnectionsSave $saves,
        private readonly MediaFileScopeRepository $mediaFileScope,
        private readonly BulkDeletionGuard $bulkDeletionGuard,
        private readonly VersionedCache $cache,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Makes the tables hold the document's libraries and connections, as a save of them does.
     *
     * When the document would soft-delete more files than the bulk deletion guard allows, the
     * libraries keep the structure the tables hold, and each path takes only the settings the
     * document gives the same path, see {@see settingsOnly()}. The answer then carries the
     * assessment, so the caller can say so.
     *
     * @param array<array-key, mixed> $document
     * @return Result<BulkDeletionAssessment|null> the removal the guard stopped, or null when the
     *         libraries were imported whole
     */
    public function replace(array $document): Result
    {
        $connections = $this->importConnections($document);
        if ($connections->isFailure()) {
            return $connections;
        }
        $libraries = $this->libraries($document, $connections->getValue());
        if ($libraries->isFailure()) {
            return $libraries;
        }

        $assessment = $this->assess($libraries->getValue());
        if ($assessment->isFailure()) {
            return $assessment;
        }
        $removal = $assessment->getValue();
        if ($removal !== null && $removal->trips()) {
            $kept = $this->saves->importLibraries($this->settingsOnly($libraries->getValue()));

            return $kept->isFailure()
                ? $kept
                : Result::successWithNullableObject($removal, BulkDeletionAssessment::class, 'The libraries kept their structure, because the document would remove ' . $removal->describe() . '.', LogLevel::Warning)
                    ->withCategory(LogCategory::forClass(self::class));
        }

        $imported = $this->saves->importLibraries(array_map(self::entryOf(...), $libraries->getValue()));

        return $imported->isFailure()
            ? $imported
            : Result::successWithNullableObject(null, BulkDeletionAssessment::class, 'The libraries and the connections were imported.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Adds the document's libraries and connections to the tables, and updates those the tables
     * hold already, without removing any library the tables hold and the document does not name.
     *
     * A restore runs it on the tables of the backup the document came with, which agree with it
     * unless config.json was edited by hand before the backup, so it never removes a file.
     *
     * @param array<array-key, mixed> $document
     * @return Result<int> how many libraries the document named
     */
    public function merge(array $document): Result
    {
        $connections = $this->importConnections($document);
        if ($connections->isFailure()) {
            return $connections;
        }
        $libraries = $this->libraries($document, $connections->getValue());
        if ($libraries->isFailure()) {
            return $libraries;
        }

        $named = [];
        $entries = [];
        foreach ($libraries->getValue() as $library) {
            $named[$library->id] = true;
            $entries[] = self::entryOf($library);
        }
        foreach ($this->libraryRegistry->getLibrariesAndWorkFolders() as $stored) {
            if (!isset($named[$stored->id])) {
                $entries[] = self::entryOf($stored);
            }
        }
        $imported = $this->saves->importLibraries($entries);

        return $imported->isFailure()
            ? $imported
            : Result::successWithInt(count(array_filter($libraries->getValue(), static fn(Library $library): bool => !$library->isWorkFolder())), 'The libraries were merged.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Writes the document's connections, adding and updating, and has every worker read them again.
     *
     * @param array<array-key, mixed> $document
     * @return Result<array<string, Connection>> every connection the tables hold now
     */
    private function importConnections(array $document): Result
    {
        $normalized = $this->normalizer->normalizeConnections(is_array($document['connections'] ?? null) ? $document['connections'] : []);
        if ($normalized->isFailure()) {
            return $normalized;
        }
        if ($normalized->getValue() !== []) {
            $stored = $this->connectionRegistry->getConnections();
            $byId = [];
            foreach ($stored as $connection) {
                $byId[$connection->id] = $connection;
            }
            // The document's connections come first, in its order, and every connection the tables
            // hold that it does not name follows, so none of them moves out of use.
            $ordered = [...array_values($normalized->getValue()), ...array_values(array_diff_key($byId, $normalized->getValue()))];
            $saved = $this->connectionRepository->syncFromConfig($ordered);
            if ($saved->isFailure()) {
                return $saved;
            }
            $kept = $saved->getValue()['kept'];
            if ($kept !== []) {
                $this->logger->warning(KeptConnections::turnedOff($kept), LogCategory::forClass(self::class));
            }
            foreach ([CacheNamespace::CONFIG_CONNECTIONS, CacheNamespace::CONFIG_LIBRARIES, CacheNamespace::LIBRARY_PATHS] as $namespace) {
                $this->cache->bump($namespace)->log($this->resultHandler, __METHOD__);
            }
        }

        $now = [];
        foreach ($this->connectionRegistry->getConnections() as $connection) {
            $now[$connection->id] = $connection;
        }

        return Result::successWithArray($now, 'The connections were imported.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The document's libraries and work folders as models. A path may name a connection the tables
     * do not hold, and a path that names no folder is kept as the library's refused path.
     *
     * @param array<array-key, mixed> $document
     * @param array<string, Connection> $connections
     * @return Result<list<Library>>
     */
    private function libraries(array $document, array $connections): Result
    {
        return $this->normalizer->normalizeLibraries(
            is_array($document['libraries'] ?? null) ? $document['libraries'] : [],
            $connections,
            missingConnections: null,
            keptBlankPaths: null,
        );
    }

    /**
     * The stored libraries and work folders, each path with the settings the document gives the
     * same path. A path the document does not name starts with Monitoring off and Access at Read
     * Only, because nothing says what a person chose for it. A library takes the settings the
     * document gives the library of its id, or else the library that holds one of its paths.
     *
     * @param list<Library> $libraries the document's
     * @return list<array<string, mixed>>
     */
    private function settingsOnly(array $libraries): array
    {
        $pathSettings = [];
        $librarySettings = [];
        $libraryOfPath = [];
        foreach ($libraries as $library) {
            $librarySettings[$library->id] = array_intersect_key($library->toConfigArray(), array_flip(Library::CONFIG_ONLY_KEYS));
            foreach ($library->paths as $path) {
                $pathSettings[PathNormalizer::onDiskKey($path->path)] = array_intersect_key($path->toConfigArray(), array_flip(LibraryPath::CONFIG_ONLY_KEYS));
                $libraryOfPath[PathNormalizer::onDiskKey($path->path)] ??= $library->id;
            }
        }

        $entries = [];
        foreach ($this->libraryRegistry->getLibrariesAndWorkFolders() as $stored) {
            $entry = self::entryOf($stored);
            $namedBy = isset($librarySettings[$stored->id]) ? $stored->id : null;
            $paths = [];
            foreach (is_array($entry['paths'] ?? null) ? $entry['paths'] : [] as $path) {
                $key = PathNormalizer::onDiskKey(Cast::toString(is_array($path) ? $path['path'] ?? '' : ''));
                $paths[] = [...(is_array($path) ? $path : []), ...$pathSettings[$key] ?? ['inotify_enabled' => false, 'read_only' => true]];
                $namedBy ??= $libraryOfPath[$key] ?? null;
            }
            $entries[] = [...$entry, ...($namedBy === null ? [] : $librarySettings[$namedBy]), 'paths' => $paths];
        }

        return $entries;
    }

    /**
     * A library as an entry a save takes, its refused paths included.
     *
     * @return array<string, mixed>
     */
    private static function entryOf(Library $library): array
    {
        $entry = $library->toConfigArray();

        return [...$entry, 'paths' => [...$entry['paths'], ...$library->refusedPaths]];
    }

    /**
     * How much of the live library the document would remove, null when it removes nothing or
     * the guard is off, and a failure when the size cannot be measured, which never reads as
     * small enough.
     *
     * @param list<Library> $libraries
     * @return Result<BulkDeletionAssessment|null>
     */
    private function assess(array $libraries): Result
    {
        if (!$this->bulkDeletionGuard->isEnabled()) {
            return Result::successWithNullableObject(null, BulkDeletionAssessment::class, NameMark::fromStars('The *Bulk Delete Guard* is off.'), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $paths = $this->libraryRepository->capturePathsForRemovedLibraries($libraries)->log($this->resultHandler, __METHOD__);
        if ($paths->isFailure()) {
            return Result::databaseFailure('The paths the libraries would remove could not be read: ' . ReaderMessage::of($paths))
                ->withFailureReason(MessageAudience::Reader)->withCause($paths)->withCategory(LogCategory::forClass(self::class));
        }
        if ($paths->getValue() === []) {
            return Result::successWithNullableObject(null, BulkDeletionAssessment::class, 'The libraries remove no library path.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $affected = $this->mediaFileScope->countLiveFilesUnderPaths($paths->getValue())->log($this->resultHandler, __METHOD__);
        $total = $this->mediaFileScope->countLiveFiles()->log($this->resultHandler, __METHOD__);
        if ($affected->isFailure() || $total->isFailure()) {
            $failed = $affected->isFailure() ? $affected : $total;

            return Result::databaseFailure('The size of the removal could not be counted: ' . ReaderMessage::of($failed))
                ->withFailureReason(MessageAudience::Reader)->withCause($failed)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithNullableObject(
            $this->bulkDeletionGuard->assess($affected->getValue(), $total->getValue()),
            BulkDeletionAssessment::class,
            'The removal was assessed.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }
}
