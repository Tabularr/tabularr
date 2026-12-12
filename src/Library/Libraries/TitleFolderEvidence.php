<?php

declare(strict_types=1);

namespace App\Library\Libraries;

use App\Config\Model\LibraryPath;
use App\Config\Model\TitleFolderException;
use App\Config\Registry\LibraryRegistry;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Scanner\FolderIdParser;

/**
 * Derives where each folder directly under a library path keeps its titles, from the facts
 * {@see TitleFolderEvidenceRepository} holds and the current configuration.
 *
 * A root folder of an enabled Sonarr or Radarr directly under a path keeps its titles directly
 * under it, and a Lidarr one keeps them one folder down. A folder without an id tag holding a
 * subfolder with one keeps them directly under it. A signal one folder deeper, and two signals
 * that disagree about one folder, place nothing, because an exception names only the outer
 * folder. See docs/LIBRARY_SCAN_CONTRACT.md "The title folder warning records two facts".
 *
 * A root folder that is a library path itself speaks for the path's own Title Folders instead,
 * which {@see pathFindings()} compares.
 */
class TitleFolderEvidence
{
    public function __construct(
        private readonly TitleFolderEvidenceRepository $repository,
        private readonly LibraryRegistry               $libraryRegistry,
        private readonly ConnectionRegistry            $connectionRegistry,
        private readonly ResultHandler                 $resultHandler,
    ) {}

    /**
     * Each folder the current layout reads at another depth than its signal places it, in the
     * order of the configured paths and then the folders, with the depth the layout reads, or null
     * when the facts did not read, because no folder is then known to be read right.
     *
     * @return list<TitleFolderFinding>|null
     */
    public function findings(): ?array
    {
        $paths = $this->libraryPaths();
        $signals = $this->signals($paths);
        if ($signals === null) {
            return null;
        }
        $findings = [];
        foreach ($paths as $pathKey => $libraryPath) {
            $byFolder = $signals[$pathKey] ?? [];
            usort($byFolder, static fn(TitleFolderFinding $a, TitleFolderFinding $b): int => strnatcasecmp($a->folder, $b->folder));
            $layout = $libraryPath->titleFolderLayout();
            foreach ($byFolder as $finding) {
                $readDepth = $layout->titleComponentCount([$finding->folder, '']) - 1;
                if ($readDepth !== $finding->titleDepth) {
                    $findings[] = new TitleFolderFinding(
                        $finding->libraryPath,
                        $finding->folder,
                        $finding->titleDepth,
                        $finding->signal,
                        $finding->source,
                        $finding->itemLabel,
                        $readDepth,
                    );
                }
            }
        }

        return $findings;
    }

    /**
     * Each configured path that is itself a root folder of an enabled connection keeping its
     * titles at another depth than the path's Title Folders, in the order of the paths. Two
     * connections that disagree about one path place nothing. Null when the root folder reads did
     * not read, because no path is then known to be read right.
     *
     * @return list<LibraryPathDepthFinding>|null
     */
    public function pathFindings(): ?array
    {
        $paths = $this->libraryPaths();
        $reads = $this->enabledRootReads();
        if ($reads === null) {
            return null;
        }
        /** @var array<string, LibraryPathDepthFinding|false> $byPath */
        $byPath = [];
        foreach ($reads as $read) {
            foreach ($read->rootFolders as $rootFolder) {
                $pathKey = PathNormalizer::onDiskKey(PathNormalizer::normalize($rootFolder));
                $libraryPath = $paths[$pathKey] ?? null;
                if ($libraryPath === null) {
                    continue;
                }
                $known = $byPath[$pathKey] ?? null;
                if ($known === null) {
                    $byPath[$pathKey] = new LibraryPathDepthFinding(
                        $libraryPath->path,
                        $libraryPath->mediaType,
                        $read->titleDepth,
                        $libraryPath->titleDepth,
                        $read->connectionName,
                        $read->itemLabel,
                    );
                } elseif ($known !== false && $known->titleDepth !== $read->titleDepth) {
                    $byPath[$pathKey] = false;
                }
            }
        }

        $findings = [];
        foreach (array_keys($paths) as $pathKey) {
            $finding = $byPath[$pathKey] ?? false;
            if ($finding !== false && $finding->titleDepth !== $finding->readDepth) {
                $findings[] = $finding;
            }
        }

        return $findings;
    }

    /**
     * Every folder a signal places under one configured path, whatever the layout reads,
     * keyed by the folder's on-disk key.
     *
     * @return array<string, TitleFolderFinding>
     */
    public function forPath(string $libraryPath): array
    {
        $pathKey = PathNormalizer::onDiskKey(PathNormalizer::normalize($libraryPath));

        return ($this->signals($this->libraryPaths()) ?? [])[$pathKey] ?? [];
    }

    /**
     * The signals of every configured path, keyed by the path's on-disk key and then by the
     * folder's, or null when the root folder reads or the tagged folders did not read.
     *
     * @param array<string, LibraryPath> $paths
     * @return array<string, array<string, TitleFolderFinding>>|null
     */
    private function signals(array $paths): ?array
    {
        $reads = $this->enabledRootReads();
        $tagged = $this->repository->liveTaggedSubfolders()->log($this->resultHandler, __METHOD__);
        if ($reads === null || $tagged->isFailure()) {
            return null;
        }
        /** @var array<string, array<string, TitleFolderFinding|false>> $signals */
        $signals = [];
        $add = static function (TitleFolderFinding $finding, string $pathKey) use (&$signals): void {
            $folderKey = PathNormalizer::onDiskKey($finding->folder);
            $known = $signals[$pathKey][$folderKey] ?? null;
            if ($known === null) {
                $signals[$pathKey][$folderKey] = $finding;
            } elseif ($known !== false && $known->titleDepth !== $finding->titleDepth) {
                $signals[$pathKey][$folderKey] = false;
            }
        };

        foreach ($reads as $read) {
            foreach ($read->rootFolders as $rootFolder) {
                $placed = self::folderUnderAPath($rootFolder, $paths, 1);
                if ($placed !== null) {
                    [$pathKey, $components] = $placed;
                    $add(new TitleFolderFinding($paths[$pathKey]->path, $components[0], $read->titleDepth, TitleFolderSignal::RootFolder, $read->connectionName, $read->itemLabel), $pathKey);
                }
            }
        }

        foreach ($tagged->getValue() as $subfolder) {
            $placed = self::folderUnderAPath($subfolder, $paths, 2);
            if ($placed === null) {
                continue;
            }
            [$pathKey, $components] = $placed;
            if (!FolderIdParser::carriesId($components[0]) && FolderIdParser::carriesId($components[1])) {
                $add(new TitleFolderFinding($paths[$pathKey]->path, $components[0], 1, TitleFolderSignal::FolderIds, $components[1]), $pathKey);
            }
        }

        $kept = [];
        foreach ($signals as $pathKey => $byFolder) {
            $byFolder = array_filter($byFolder, static fn(TitleFolderFinding|false $finding): bool => $finding !== false);
            if ($byFolder !== []) {
                $kept[$pathKey] = $byFolder;
            }
        }

        return $kept;
    }

    /**
     * The last root folder read of each enabled connection whose depth an exception can name.
     * A read of a connection since disabled or deleted is ignored rather than removed, so
     * enabling it again brings its root folders back without a read. Null when the reads did not read.
     *
     * @return list<TitleFolderRootRead>|null
     */
    private function enabledRootReads(): ?array
    {
        $enabled = [];
        foreach ($this->connectionRegistry->getEnabledConnections() as $connection) {
            $enabled[$connection->id] = true;
        }
        $reads = $this->repository->rootReads()->log($this->resultHandler, __METHOD__);
        if ($reads->isFailure()) {
            return null;
        }

        return array_values(array_filter(
            $reads->getValue(),
            static fn(TitleFolderRootRead $read): bool => $read->titleDepth >= 1
                && $read->titleDepth <= TitleFolderException::MAX_TITLE_DEPTH
                && isset($enabled[$read->connectionKey]),
        ));
    }

    /**
     * The configured path owning `$folder` and the folder's components below it, when it sits
     * exactly `$components` folders below that path.
     *
     * @param array<string, LibraryPath> $paths
     * @return array{0: string, 1: non-empty-list<string>}|null
     */
    private static function folderUnderAPath(string $folder, array $paths, int $components): ?array
    {
        $folder = PathNormalizer::normalize($folder);
        $owner = null;
        foreach ($paths as $pathKey => $libraryPath) {
            $root = PathNormalizer::normalize($libraryPath->path);
            if ($root !== '' && !PathNormalizer::equalsOnDisk($root, $folder)
                && PathNormalizer::isAncestorOrEqualOnDisk($root, $folder)
                && ($owner === null || strlen($root) > strlen($owner[1]))) {
                $owner = [$pathKey, $root];
            }
        }
        if ($owner === null) {
            return null;
        }

        // The match folds letter case, which can change a byte length, so the cut is checked
        // on the unfolded strings as TitlePathResolver checks it.
        $rootLength = strlen(rtrim($owner[1], '/'));
        if (($folder[$rootLength] ?? '') !== '/' || !PathNormalizer::equalsOnDisk(substr($folder, 0, $rootLength), $owner[1])) {
            return null;
        }
        $below = explode('/', substr($folder, $rootLength + 1));
        if (count($below) !== $components || in_array('', $below, true)) {
            return null;
        }

        return [$owner[0], $below];
    }

    /**
     * Every configured library path, keyed by its on-disk key.
     *
     * @return array<string, LibraryPath>
     */
    private function libraryPaths(): array
    {
        $paths = [];
        foreach ($this->libraryRegistry->getLibraries() as $library) {
            foreach ($library->paths as $libraryPath) {
                $paths[PathNormalizer::onDiskKey(PathNormalizer::normalize($libraryPath->path))] = $libraryPath;
            }
        }

        return $paths;
    }
}
