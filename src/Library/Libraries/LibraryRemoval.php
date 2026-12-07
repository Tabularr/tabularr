<?php

declare(strict_types=1);

namespace App\Library\Libraries;

use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Config\Registry\LibraryRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Access\LibraryRootWriteVerifier;
use App\Library\Services\LibraryConfigSyncService;

/**
 * Removes a library or one of its paths from the configuration, as Delete Library and Delete
 * Path on Settings → Libraries do, and as Purge Scanned Data does after a purge a person asked
 * to remove the library or the path with.
 *
 * Each removal reads every library with its paths, takes one out, and saves the whole list, so
 * it runs while the caller holds {@see LibraryEditLock}. The methods that end in `UnderLock`
 * expect the caller to hold it already, as a request on Settings → Libraries does for its whole
 * edit, and the others take it, as a job does.
 */
class LibraryRemoval
{
    public function __construct(
        private readonly LibraryRepository $libraryRepository,
        private readonly LibraryRegistry $libraryRegistry,
        private readonly LibraryConfigSyncService $libraryConfigSyncService,
        private readonly LibraryRootWriteVerifier $libraryRootWriteVerifier,
        private readonly LibraryEditLock $libraryEditLock,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * Removes the library whose config key is `$configKey`, taking the edit lock.
     *
     * @return Result<null>
     */
    public function removeLibrary(string $configKey): Result
    {
        return $this->libraryEditLock->hold(fn(): Result => $this->removeLibraryUnderLock($configKey));
    }

    /**
     * Removes the path `$path` of the library whose config key is `$libraryKey`, taking the edit
     * lock.
     *
     * @return Result<null>
     */
    public function removePath(string $libraryKey, string $path): Result
    {
        return $this->libraryEditLock->hold(fn(): Result => $this->removePathUnderLock($libraryKey, $path));
    }

    /**
     * Removes the library whose config key is `$configKey`, while the caller holds the edit lock.
     * A key no library has removes nothing.
     *
     * @return Result<null>
     */
    public function removeLibraryUnderLock(string $configKey): Result
    {
        $held = $this->libraryConfigSyncService->heldRefusal();
        if ($held !== null) {
            return $held;
        }
        $libraries = array_values(array_filter(
            $this->librariesToSave(),
            static fn(array $library): bool => self::configKeyOf($library) !== $configKey,
        ));

        return $this->saved($libraries, 'The library ' . LogText::name($configKey) . ' was removed.');
    }

    /**
     * Removes the path `$path` of the library whose config key is `$libraryKey`, while the
     * caller holds the edit lock, and forgets the path's write verdict.
     *
     * @return Result<null>
     */
    public function removePathUnderLock(string $libraryKey, string $path): Result
    {
        $held = $this->libraryConfigSyncService->heldRefusal();
        if ($held !== null) {
            return $held;
        }
        $libraries = $this->librariesToSave();
        $index = self::indexOf($libraries, $libraryKey);
        if ($index === null) {
            return Result::invalidArgumentFailure('Unknown library.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $normalized = PathNormalizer::normalize($path);
        $paths = is_array($libraries[$index]['paths'] ?? null) ? $libraries[$index]['paths'] : [];
        $kept = array_values(array_filter(
            $paths,
            static fn(mixed $row): bool => !is_array($row) || PathNormalizer::normalize(Cast::toString($row['path'] ?? '')) !== $normalized,
        ));
        if (count($kept) === count($paths)) {
            return Result::invalidArgumentFailure('Path not found.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $libraries[$index]['paths'] = $kept;

        $saved = $this->saved($libraries, 'The path ' . LogText::path($path) . ' was removed.');
        if ($saved->isSuccess()) {
            // The write verdict goes with the path. Nothing reads a row for storage that is no
            // longer configured, so this is housekeeping, and it keeps the table the size of the
            // configuration rather than the size of its history.
            $this->libraryRootWriteVerifier->forget($path);
        }

        return $saved;
    }

    /**
     * The path of the library whose config key is `$libraryKey` that equals `$path` once both
     * are normalized, spelled as the library stores it, or an empty string when it has none.
     * A purge matches the files on the stored spelling.
     */
    public function storedPath(string $libraryKey, string $path): string
    {
        $libraries = $this->librariesToSave();
        $index = self::indexOf($libraries, $libraryKey);
        $normalized = PathNormalizer::normalize($path);
        foreach ($index === null ? [] : (is_array($libraries[$index]['paths'] ?? null) ? $libraries[$index]['paths'] : []) as $row) {
            if (is_array($row) && PathNormalizer::normalize(Cast::toString($row['path'] ?? '')) === $normalized) {
                return trim(Cast::toString($row['path']));
            }
        }

        return '';
    }

    /**
     * The libraries with their paths as the tables hold them, each with the keys only
     * config.json holds, which a save writes back.
     *
     * @return list<array<string, mixed>>
     */
    public function librariesToSave(): array
    {
        $listed = $this->libraryRepository->listLibrariesWithPaths()->log($this->resultHandler, __METHOD__);

        return $listed->isSuccess() ? array_values($this->withConfigOnlyKeys($listed->getValue())) : [];
    }

    /**
     * Adds to each library and path the keys only config.json holds, so a save of the list the
     * tables give keeps them.
     *
     * @param array<int, array<string, mixed>> $libraries
     * @return array<int, array<string, mixed>>
     */
    public function withConfigOnlyKeys(array $libraries): array
    {
        $flags = [];
        $libraryFlags = [];
        foreach ($this->libraryRegistry->getLibraries() as $library) {
            $libraryFlags[strtolower($library->id)] = array_intersect_key($library->toConfigArray(), array_flip(Library::CONFIG_ONLY_KEYS));
            foreach ($library->paths as $path) {
                $key = strtolower($library->id) . "\0" . PathNormalizer::onDiskKey($path->path);
                $flags[$key] = array_intersect_key($path->toConfigArray(), array_flip(LibraryPath::CONFIG_ONLY_KEYS));
            }
        }

        if ($libraryFlags === []) {
            return $libraries;
        }

        foreach ($libraries as &$library) {
            $libraryKey = self::configKeyOf($library);
            $library = array_merge($library, $libraryFlags[strtolower($libraryKey)] ?? []);
            $paths = $library['paths'] ?? [];
            if (!is_array($paths)) {
                continue;
            }
            foreach ($paths as &$path) {
                if (!is_array($path)) {
                    continue;
                }
                $pathKey = strtolower($libraryKey) . "\0" . PathNormalizer::onDiskKey(Cast::toString($path['path'] ?? ''));
                if (array_key_exists($pathKey, $flags)) {
                    $path = array_merge($path, $flags[$pathKey]);
                }
            }
            unset($path);
            $library['paths'] = $paths;
        }
        unset($library);

        return $libraries;
    }

    /**
     * @param list<array<string, mixed>> $libraries
     * @return Result<null>
     */
    private function saved(array $libraries, string $message): Result
    {
        $saved = $this->libraryConfigSyncService->saveLibraries($libraries)->asAnswer()->log($this->resultHandler, __METHOD__);
        if ($saved->isFailure()) {
            return $saved;
        }

        return Result::success($message, LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
    }

    /** @param array<string, mixed> $library */
    private static function configKeyOf(array $library): string
    {
        return Cast::toString($library['config_key'] ?? Cast::toString($library['id'] ?? ''));
    }

    /** @param list<array<string, mixed>> $libraries */
    private static function indexOf(array $libraries, string $configKey): ?int
    {
        foreach ($libraries as $index => $library) {
            if (self::configKeyOf($library) === $configKey) {
                return $index;
            }
        }

        return null;
    }
}
