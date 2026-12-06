<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Config\Model\MediaKind;
use App\Config\Registry\LibraryRegistry;
use App\Config\SettingsRegistry;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Files\LiveFileSnapshotRepository;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Libraries\LibraryFirstScans;
use App\Library\Libraries\UnscannedFileCounter;
use App\Library\ValueObjects\ScanPhase;
use App\Library\ValueObjects\ScanPlan;
use App\Library\ValueObjects\ScanWorkload;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaManager\MediaManagerReadPace;
use App\MediaManager\MediaManagerScanSyncs;
use App\MediaServer\MediaServerService;
use App\MediaServer\Sync\MediaServerFillEstimate;

/**
 * Counts what one slice's walk found to do: the files the database already holds, the new files
 * by cost class and the new titles they name, music or not. See {@see ScanWorkload}.
 *
 * The title paths come from the scan's own {@see ScanTitlePathCache}, which the walk's
 * comparison fills for the same folders a moment later, so counting them costs no extra lookup.
 * Once per scan it also prices the reads an earlier scan left owed: the libraries it left for the
 * media servers and the titles a media manager has not answered for. Before a sliced walk it
 * asks the media servers what the scope's unscanned folders hold.
 */
final readonly class ScanWorkloadCounter
{
    public function __construct(
        private ScanTitlePathCache      $titlePaths,
        private LibraryRegistry         $libraries,
        private MediaServerFillEstimate $fillEstimate,
        private MediaManagerScanSyncs   $mediaManagers,
        private LibraryFirstScans          $firstScans,
        private UnscannedFileCounter       $unscannedFiles,
        private LiveFileSnapshotRepository $liveFiles,
        private ResultHandler              $resultHandler,
        private MediaIdentityRepository    $titles,
        private MediaInfoRepository        $mediaInfo,
    ) {}

    /**
     * The titles the database holds in the scope's library folders, by media kind, keyed by
     * {@see MediaKind} value, which size a forced pass. `$directories` is the normalized scope,
     * [] for every library.
     *
     * @param list<string> $directories
     * @return array<string, int>
     */
    public function titlesInScope(array $directories): array
    {
        $folders = $directories;
        if ($folders === []) {
            foreach ($this->libraries->getLibraries() as $library) {
                foreach ($library->paths as $path) {
                    $folders[] = PathNormalizer::normalize($path->path);
                }
            }
        }
        $counts = [];
        foreach (self::outermost($folders) as $folder) {
            $counted = $this->titles->countTitlesByKindUnder($folder)->log($this->resultHandler, __METHOD__);
            if ($counted->isFailure()) {
                continue;
            }
            foreach ($counted->getValue() as $titleKind => $titles) {
                $kind = MediaKind::fromTitleKind($titleKind);
                if ($kind !== null) {
                    $counts[$kind->value] = ($counts[$kind->value] ?? 0) + $titles;
                }
            }
        }

        return $counts;
    }

    /**
     * The folders no other folder of the list holds, so a title under two of them counts once.
     *
     * @param list<string> $folders
     * @return list<string>
     */
    private static function outermost(array $folders): array
    {
        $outermost = [];
        foreach (array_unique(array_filter($folders, static fn(string $folder): bool => $folder !== '')) as $folder) {
            foreach ($folders as $other) {
                if ($other !== '' && $other !== $folder && PathNormalizer::isDescendantOrSelf($folder, $other)) {
                    continue 2;
                }
            }
            $outermost[] = $folder;
        }

        return $outermost;
    }

    /**
     * The new media files the media servers count in the scope's unscanned library folders,
     * less the video and audio files the database already holds there, as [files, music
     * files]. The NFO files and images beside them are not items, so they do not come off. A
     * folder counts when the scope holds all of it. `$directories` is the normalized scope, []
     * for every library.
     *
     * @param list<string> $directories
     * @return array{int, int}
     */
    public function unscannedFiles(array $directories): array
    {
        $unstamped = $this->firstScans->unstampedPaths()->log($this->resultHandler, __METHOD__);
        if ($unstamped->isFailure()) {
            return [0, 0];
        }
        $folders = [];
        foreach ($unstamped->getValue() as $row) {
            $path = PathNormalizer::normalize($row['path']);
            if ($path !== '' && self::scopeHolds($directories, $path)) {
                $folders[$path] = true;
            }
        }
        if ($folders === []) {
            return [0, 0];
        }
        $count = $this->unscannedFiles->count(array_keys($folders));
        $held = 0;
        foreach ($count->countedFolders as $folder) {
            $held += $this->liveFiles->countLiveMediaFilesUnderDirectory($folder);
        }
        $files = max(0, $count->files - $held);

        return [$files, $count->files > 0 ? (int) round($files * $count->musicFiles / $count->files) : 0];
    }

    /**
     * The live files under `$directories` that have no media info, as [audio files, other
     * files], which a scan's media info step reads beside what its walk finds new. They are the
     * files an earlier scan indexed and left unread, because it stopped or because Read
     * MediaInfo in Library Scans was off. Null scopes every library. A failed count gives none,
     * and the step is then sized by its files once it begins.
     *
     * @param list<string>|null $directories
     * @return array{int, int}
     */
    public function unreadMediaInfoFiles(?array $directories): array
    {
        $counted = $this->mediaInfo->countFilesWithoutMediaInfoUnder($directories ?? [])->log($this->resultHandler, __METHOD__);
        if ($counted->isFailure()) {
            return [0, 0];
        }
        $count = $counted->getValue();

        return [$count['audio'], max(0, $count['files'] - $count['audio'])];
    }

    /** @param list<string> $directories */
    private static function scopeHolds(array $directories, string $folder): bool
    {
        if ($directories === []) {
            return true;
        }
        foreach ($directories as $directory) {
            if (PathNormalizer::isDescendantOrSelf($folder, $directory)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Seconds each media server of the plan will spend reading the libraries an earlier scan
     * left unsettled, and each media manager reading the titles it owes a read, keyed by phase
     * value. It reads the fill record and the owed reads, so a scan asks once, before its first
     * write. `$walkRoots` are the folders the scan walks, null for every library, because a
     * library whose first scan that walk does not finish is read by a later scan.
     *
     * The reads are priced inside the fence the scan opens, as {@see ScanEnrichmentRunner} opens
     * it, so the price is what the scan reads: a scan that was given no paths is a scan of every
     * library even when it could not open one library path, and a scan over selected paths reads
     * each library its folders hold whole as a scan of every library does.
     *
     * @param list<string>|null $walkRoots
     * @param bool $givenNoPaths whether the scan was given no paths, see
     *        {@see \App\Library\ValueObjects\ScanScope::$givenNoPaths}
     * @return array<string, float>
     */
    public function fillSeconds(ScanPlan $plan, ?array $walkRoots = null, bool $givenNoPaths = false): array
    {
        $fence = $walkRoots === null || $givenNoPaths
            ? ScanFence::everyLibrary()
            : ScanFence::selected($walkRoots, ScanFence::librariesOf($this->libraries));

        return [
            ...$this->mediaServerFillSeconds($plan, $walkRoots, $fence),
            ...$this->owedReadSeconds($plan, $fence),
            ...$this->unlistedFillSeconds($plan, $walkRoots, $fence),
        ];
    }

    /**
     * Seconds the unlisted-file check will spend on the files each media server of the plan is
     * owed for the libraries an earlier scan left unsettled, keyed by the check's phase value, at
     * {@see SettingsRegistry::SCAN_UNLISTED_OWED_FILE_COST_MICROSECONDS} a file. The check asks
     * each server about every file it is owed beside the scan's changed files, so a catch-up scan
     * of a library no server settled asks about all of its files, and a repeat scan of settled
     * libraries asks about none of them.
     *
     * @param list<string>|null $walkRoots
     * @return array<string, float>
     */
    private function unlistedFillSeconds(ScanPlan $plan, ?array $walkRoots, ScanFence $fence): array
    {
        if (!$plan->includes(ScanPhase::unlisted())) {
            return [];
        }
        $owed = array_sum($this->fillEstimate->owedFilesByService($this->plannedMediaServers($plan), $fence, $walkRoots));

        return $owed > 0 ? [ScanPhase::unlisted()->value => $owed * SettingsRegistry::SCAN_UNLISTED_OWED_FILE_COST_MICROSECONDS / 1_000_000] : [];
    }

    /**
     * The media servers whose phase the plan holds.
     *
     * @return list<MediaServerService>
     */
    private function plannedMediaServers(ScanPlan $plan): array
    {
        $services = [];
        foreach (ScanPhase::mediaServers() as $phase) {
            $service = $plan->includes($phase) ? MediaServerService::tryFrom($phase->mediaServerType() ?? '') : null;
            if ($service !== null) {
                $services[] = $service;
            }
        }

        return $services;
    }

    /**
     * Seconds each media manager of the plan will spend in wave 2 on the titles it owes a read,
     * at its type's {@see \App\Connections\Registry\ConnectionScanWeights::$owedReadMicroseconds},
     * and once its type's `owedArtistListMicroseconds` when a title it owes has no stored artist,
     * because the pass then reads the service's whole artist list, 1.45 s on the lab's Lidarr.
     * A connection whose earlier pass measured its own pace is priced at that pace instead, see
     * {@see \App\MediaManager\MediaManagerReadPaces}, because a constant cannot fit a Lidarr of a
     * few dozen artists and one of thousands at once.
     *
     * @return array<string, float>
     */
    private function owedReadSeconds(ScanPlan $plan, ScanFence $fence): array
    {
        $byPhase = [];
        foreach (ScanPhase::mediaManagers() as $phase) {
            $type = $phase->mediaManagerType();
            $sync = $type === null || !$plan->includes($phase) ? null : $this->mediaManagers->forType($type);
            $owed = $sync === null || $type === null ? 0 : $sync->countOwedTitles($type, $fence);
            // A connection that measured its own pace on an earlier pass is priced at it.
            $paced = $owed > 0 && $type !== null ? $sync?->owedReadSeconds($type, $fence) : null;
            if ($paced !== null) {
                $byPhase[$phase->value] = $paced;
            } elseif ($owed > 0) {
                $weights = $phase->scanWeights();
                $listMicroseconds = $weights->owedArtistListMicroseconds > 0 && $sync?->owesAnArtistList((string) $type, $fence) === true
                    ? $weights->owedArtistListMicroseconds
                    : 0;
                $byPhase[$phase->value] = ($owed * $weights->owedReadMicroseconds + $listMicroseconds) / 1_000_000;
            }
        }

        return $byPhase;
    }

    /**
     * The pace each media manager of the plan measured on its last pass, keyed by phase value,
     * which prices the new albums a scan's walk finds at that connection's own speed. A media
     * manager with no pace yet is left out and keeps its constant.
     *
     * @return array<string, MediaManagerReadPace>
     */
    public function readPaces(ScanPlan $plan): array
    {
        $paces = [];
        foreach (ScanPhase::mediaManagers() as $phase) {
            $type = $phase->mediaManagerType();
            $pace = $type === null || !$plan->includes($phase) ? null : $this->mediaManagers->forType($type)?->readPace($type);
            if ($pace !== null) {
                $paces[$phase->value] = $pace;
            }
        }

        return $paces;
    }

    /**
     * @param list<string>|null $walkRoots
     * @return array<string, float>
     */
    private function mediaServerFillSeconds(ScanPlan $plan, ?array $walkRoots, ScanFence $fence): array
    {
        $services = [];
        foreach (ScanPhase::mediaServers() as $phase) {
            $service = $plan->includes($phase) ? MediaServerService::tryFrom($phase->mediaServerType() ?? '') : null;
            if ($service !== null) {
                $services[$phase->value] = $service;
            }
        }
        $seconds = $this->fillEstimate->secondsByService(array_values($services), $fence, $walkRoots);
        $byPhase = [];
        foreach ($services as $phase => $service) {
            if (isset($seconds[$service->value])) {
                $byPhase[$phase] = $seconds[$service->value];
            }
        }

        return $byPhase;
    }

    /** @param array<string> $files The slice's walked files. */
    public function count(array $files, LiveFileSnapshot $known, int $unwalkedFiles): ScanWorkload
    {
        $knownAudio = 0;
        $knownOther = 0;
        $byClass = [ScanCostModel::AUDIO => 0, ScanCostModel::VIDEO => 0, ScanCostModel::OTHER => 0];
        /** @var array<string, true> $titles */
        $titles = [];
        foreach ($files as $file) {
            $class = ScanCostModel::fileClass($file);
            if ($known->mediaFileIdForPath($file) !== null) {
                if ($class === ScanCostModel::AUDIO) {
                    $knownAudio++;
                } else {
                    $knownOther++;
                }
                continue;
            }
            $byClass[$class]++;
            $title = $this->titlePaths->resolve($file);
            if ($title !== '') {
                $titles[$title] = true;
            }
        }

        $music = 0;
        $series = 0;
        /** @var array<string, true> $artists */
        $artists = [];
        foreach (array_keys($titles) as $title) {
            $kind = $this->libraries->getMediaKindForPath((string) $title);
            $music += $kind === MediaKind::Music ? 1 : 0;
            if ($kind === MediaKind::Music) {
                $artists[dirname((string) $title)] = true;
            }
            $series += $kind === MediaKind::Series ? 1 : 0;
        }

        return new ScanWorkload(
            $knownAudio,
            $knownOther,
            $byClass[ScanCostModel::AUDIO],
            $byClass[ScanCostModel::VIDEO],
            $byClass[ScanCostModel::OTHER],
            $music,
            count($titles) - $music,
            $unwalkedFiles,
            $series,
            count($artists),
        );
    }
}
