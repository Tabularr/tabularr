<?php

declare(strict_types=1);

namespace App\Tasks\User\Manage;

use App\Core\Platform\HostPlatform;
use App\Core\Utils\PathNormalizer;
use App\Library\Rename\SidecarFiles;
use App\Tasks\Plans\PlanInterface;

/**
 * The other files of a plan that move as one group with a given file, so Move Files and Import
 * Files ask every file of the group about the read-only attribute before any of it moves.
 *
 * A group is a video and the subtitles and other sidecars beside it that the plan names as
 * entries of their own, paired as {@see SidecarFiles::sidecarNames()} pairs them. Each entry is
 * moved on its own, so without this a refused subtitle would stay in the old folder while its
 * video moved. Only Windows refuses a move for the attribute, as
 * {@see \App\Core\Files\FileTransfer::readOnlyGroupRefusal()} says, so on any other system a
 * file has no partners to ask about and no folder is read.
 *
 * It keeps the groups of one plan, worked out once for each folder, because a plan of a whole
 * season asks about every one of its files.
 */
final class MoveGroupPartners
{
    /** The plan {@see $byFolder} and {@see $groups} were built for. */
    private ?PlanInterface $heldPlan = null;

    /** @var array<string, list<string>> the plan's paths in each folder, by the folder's on-disk key */
    private array $byFolder = [];

    /** @var array<string, array<string, list<string>>> for each folder worked out, each path's group by its on-disk key */
    private array $groups = [];

    /**
     * The moves of the files that go with `$path`, each to `$destinationDir` under its own
     * name, without `$path` itself. A plan moves a group into one folder, so the folder this
     * file goes to is the drive each partner goes to.
     *
     * @return list<array{string, string}>
     */
    public function movesAlong(string $path, string $destinationDir, PlanInterface $plan): array
    {
        if (!HostPlatform::current()->isWindows()) {
            return [];
        }
        $moves = [];
        foreach ($this->partnersOf($path, $plan) as $partner) {
            $moves[] = [$partner, PathNormalizer::join($destinationDir, basename($partner))];
        }

        return $moves;
    }

    /**
     * The plan's other files in the group of `$path`, or an empty list for a file that is in
     * no group.
     *
     * @return list<string>
     */
    public function partnersOf(string $path, PlanInterface $plan): array
    {
        if ($this->heldPlan !== $plan) {
            $this->heldPlan = $plan;
            $this->byFolder = [];
            $this->groups = [];
            foreach ($plan->targetPaths() as $target) {
                $this->byFolder[PathNormalizer::onDiskKey(dirname($target))][] = $target;
            }
        }
        $folder = PathNormalizer::onDiskKey(dirname($path));
        $this->groups[$folder] ??= $this->groupsIn($this->byFolder[$folder] ?? []);
        $self = PathNormalizer::onDiskKey($path);

        return array_values(array_filter(
            $this->groups[$folder][$self] ?? [],
            static fn(string $member): bool => PathNormalizer::onDiskKey($member) !== $self,
        ));
    }

    /**
     * Each path's group among the paths of one folder: a video with its sidecars, keyed by the
     * on-disk key of each of its files.
     *
     * @param list<string> $paths
     * @return array<string, list<string>>
     */
    private function groupsIn(array $paths): array
    {
        $byName = [];
        foreach ($paths as $path) {
            $byName[basename($path)] = $path;
        }
        $names = array_map('strval', array_keys($byName));
        $groups = [];
        foreach ($names as $name) {
            $sidecars = SidecarFiles::sidecarNames($name, $names);
            if ($sidecars === []) {
                continue;
            }
            $members = array_map(static fn(string $member): string => $byName[$member], [$name, ...$sidecars]);
            foreach ($members as $member) {
                $groups[PathNormalizer::onDiskKey($member)] = $members;
            }
        }

        return $groups;
    }
}
