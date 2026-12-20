<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

use App\Core\Files\FileTypeService;
use App\Core\Files\FolderListing;
use App\Core\Files\LongNamePolicy;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Rename\SidecarFiles;

/** Fits destination names together so selected sidecars follow their video's fitted stem. */
final readonly class FileOperationNamePlanner
{
    public function __construct(private LongNamePolicy $policy, private ResultHandler $resultHandler) {}

    /**
     * The name `$path` is written under, fitted with the sidecars and videos the same operation
     * puts in its folder. `$destinations` comes from {@see destinations()}, which a run builds once
     * for its plan, so each file reads only the names of its own folder.
     *
     * @return Result<string>
     */
    public function fit(string $path, PlanDestinations $destinations, ?string $source = null): Result
    {
        $folder = dirname($path);
        $names = $destinations->namesIn($folder);
        $name = basename($path);
        if (SidecarFiles::isVideo($name)) {
            $suffixes = array_map(
                static fn(string $sidecar): string => substr($sidecar, strlen(SidecarFiles::stem($name))),
                SidecarFiles::sidecarNames($name, $names),
            );
            return $this->policy->fit($path, $suffixes);
        }
        foreach (self::videosPairedWith($name, $names) as $video) {
            $fitted = $this->fit(PathNormalizer::join($folder, $video), $destinations)->log($this->resultHandler, __METHOD__);
            if ($fitted->isFailure()) {
                return $fitted;
            }
            $paired = PathNormalizer::join($folder, SidecarFiles::targetName($name, $video, basename($fitted->getValue())));
            // The video reserves this suffix, so the paired check never needs to cut it.
            return $this->policy->fit($paired, pairedSidecar: true);
        }
        if (self::isSubtitle($name)) {
            return $this->policy->fit($path, pairedSidecar: true);
        }

        // Pairing matters only for a name the policy would cut, so the source folder is listed
        // only then.
        $fitted = $this->policy->fit($path);
        if ($fitted->isFailure() || $fitted->getValue() === $path) {
            return $fitted;
        }
        $source ??= $path;
        $neighbors = @FolderListing::scan(WindowsLongPath::forPhp(dirname($source))) ?: [];

        return self::videosPairedWith(basename($source), $neighbors) === []
            ? $fitted
            : $this->policy->fit($path, pairedSidecar: true);
    }

    /**
     * The videos among `$names` that `$name` is a sidecar of.
     *
     * @param list<string> $names
     * @return list<string>
     */
    private static function videosPairedWith(string $name, array $names): array
    {
        $videos = [];
        foreach ($names as $video) {
            if (SidecarFiles::isVideo($video) && str_starts_with($name, SidecarFiles::stem($video))
                && in_array($name, SidecarFiles::sidecarNames($video, $names), true)) {
                $videos[] = $video;
            }
        }

        return $videos;
    }

    /** Whether the name's extension is a subtitle extension in {@see FileTypeService}. */
    private static function isSubtitle(string $name): bool
    {
        $dot = strrpos($name, '.');

        return $dot !== false && $dot > 0
            && FileTypeService::getCategory(substr($name, $dot + 1)) === FileTypeService::CATEGORY_SUBTITLE;
    }

    /**
     * The requested destinations of the plan, grouped by folder. It reads every entry of the plan,
     * so a run builds it once for its plan, never once for each file.
     */
    public static function destinations(MovePlan|CopyPlan|ImportPlan|UploadPlan $plan): PlanDestinations
    {
        $paths = [];
        foreach ($plan->entries() as $entry) {
            $paths[] = $entry instanceof UploadEntry
                ? $entry->path
                : ($entry->newPath ?? PathNormalizer::join($plan->destinationDir, basename($entry->path)));
        }

        return PlanDestinations::of($paths);
    }
}
