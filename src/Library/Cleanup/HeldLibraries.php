<?php

declare(strict_types=1);

namespace App\Library\Cleanup;

use App\Config\Config;
use App\Config\Loading\ConfigNormalizer;
use App\Config\Model\Library;
use App\Config\Writing\ConfigJsonStore;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\SettingsPath;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Libraries\LibraryRepository;

/**
 * What the removal the guard holds is now, read from config.json itself and the tables.
 *
 * {@see HeldConfigRemoval} is the record a start wrote. It stays when config.json is corrected
 * by hand, so the state here is what decides. The file is read rather than the registry, which
 * answers with what a worker read before a hand edit.
 */
class HeldLibraries
{
    /** Why a library write is refused, which `app/held-libraries` and the views recognize. */
    public const string REASON = 'The Bulk Delete Guard holds a removal of libraries, so no library can change';

    /** The whole refusal, with the page that settles it. */
    public const string REFUSAL = self::REASON . '. Settle it in ' . SettingsPath::Status->value . '.';

    public function __construct(
        private readonly HeldConfigRemoval        $record,
        private readonly Config                   $config,
        private readonly ConfigJsonStore          $configJsonStore,
        private readonly ConfigNormalizer         $configNormalizer,
        private readonly LibraryRepository        $libraryRepository,
        private readonly MediaFileScopeRepository $mediaFileScopeRepository,
    ) {}

    /**
     * Whether a write of the libraries has to wait. With no record it costs two settings reads.
     *
     * @return Result<bool> a failure when the record, config.json, or the tables do not read
     */
    public function isHeld(): Result
    {
        $record = $this->record->record();
        if ($record->isFailure()) {
            return $record;
        }
        if ($record->getValue() === null) {
            return Result::successWithBool(false, 'No removal is held.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $configured = $this->configured();
        if ($configured->isFailure()) {
            return $configured;
        }
        $paths = $this->libraryRepository->capturePathsForRemovedLibraries($configured->getValue());

        return $paths->isFailure()
            ? $paths
            : Result::successWithBool($paths->getValue() !== [], 'The held removal was read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether a record of a held removal remains although config.json no longer removes a
     * library, so the record holds nothing. With no record it costs two settings reads.
     *
     * @return Result<bool> a failure when the record, config.json, or the tables do not read
     */
    public function isStale(): Result
    {
        $record = $this->record->record();
        if ($record->isFailure()) {
            return $record;
        }
        if ($record->getValue() === null) {
            return Result::successWithBool(false, 'No removal is held.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $configured = $this->configured();
        if ($configured->isFailure()) {
            return $configured;
        }
        $paths = $this->libraryRepository->capturePathsForRemovedLibraries($configured->getValue());

        return $paths->isFailure()
            ? $paths
            : Result::successWithBool($paths->getValue() === [], 'The held removal was read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The held removal, or null when no start recorded one or config.json no longer removes anything.
     *
     * @return Result<HeldRemoval|null>
     */
    public function current(): Result
    {
        $record = $this->record->record();
        if ($record->isFailure()) {
            return $record;
        }
        if ($record->getValue() === null) {
            return self::none();
        }
        // Read before the file, so a later edit leaves a signature the next sync does not match.
        $signature = $this->signature();
        if ($signature === null) {
            return Result::fileNotFoundFailure('config.json could not be read.')->withCategory(LogCategory::forClass(self::class));
        }
        $configured = $this->configured();
        if ($configured->isFailure()) {
            return $configured;
        }
        $paths = $this->libraryRepository->capturePathsForRemovedLibraries($configured->getValue());
        if ($paths->isFailure()) {
            return $paths;
        }
        if ($paths->getValue() === []) {
            return self::none();
        }
        $stored = $this->libraryRepository->snapshotConfig();
        if ($stored->isFailure()) {
            return $stored;
        }
        $files = $this->filesLeaving($paths->getValue(), $configured->getValue());
        if ($files->isFailure()) {
            return $files;
        }

        return Result::successWithNullableObject(
            new HeldRemoval($stored->getValue(), $configured->getValue(), $files->getValue(), $signature),
            HeldRemoval::class,
            'The held removal was read.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The live files the removal takes. A file under a path config.json names stays, under
     * whichever library names it, as the removal itself leaves it.
     *
     * @param list<string> $removed
     * @param list<Library> $configured
     * @return Result<int>
     */
    private function filesLeaving(array $removed, array $configured): Result
    {
        $kept = [];
        foreach ($configured as $library) {
            foreach ($library->paths as $path) {
                $kept[] = $path->path;
            }
        }

        $leaving = [];
        $staying = [];
        foreach ($removed as $path) {
            if (array_any($kept, static fn(string $live): bool => PathNormalizer::isAncestorOrEqualOnDisk($live, $path))) {
                continue;
            }
            $leaving[] = $path;
            foreach ($kept as $live) {
                if (PathNormalizer::isAncestorOrEqualOnDisk($path, $live)) {
                    $staying[] = $live;
                }
            }
        }

        $leavingCount = $this->mediaFileScopeRepository->countLiveFilesUnderPaths($leaving);
        if ($leavingCount->isFailure()) {
            return $leavingCount;
        }
        $stayingCount = $this->mediaFileScopeRepository->countLiveFilesUnderPaths($staying);

        return $stayingCount->isFailure()
            ? $stayingCount
            : Result::successWithInt(max(0, $leavingCount->getValue() - $stayingCount->getValue()), 'Counted the files a held removal takes.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<list<Library>> */
    private function configured(): Result
    {
        $document = $this->configJsonStore->read($this->config->getConfigJsonPath());
        if ($document->isFailure()) {
            return $document;
        }
        $connections = $this->configNormalizer->normalizeConnections((array) ($document->getValue()['connections'] ?? []));
        if ($connections->isFailure()) {
            return $connections;
        }

        return $this->configNormalizer->normalizeLibraries(
            (array) ($document->getValue()['libraries'] ?? []),
            $connections->getValue(),
            mountMap: $this->config->getMountMap(),
            missingConnections: null,
            keptBlankPaths: null,
        );
    }

    /** @return array{mtime: int, hash: string}|null */
    private function signature(): ?array
    {
        $path = $this->config->getConfigJsonPath();
        clearstatcache(true, $path);
        $hash = is_file($path) ? @sha1_file($path) : false;
        $mtime = is_file($path) ? @filemtime($path) : false;

        return is_string($hash) && $mtime !== false ? ['mtime' => $mtime, 'hash' => $hash] : null;
    }

    /** @return Result<HeldRemoval|null> */
    private static function none(): Result
    {
        return Result::successWithNullableObject(null, HeldRemoval::class, 'No removal is held.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
