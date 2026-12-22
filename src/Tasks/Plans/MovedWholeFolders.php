<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

use App\Core\Utils\PathNormalizer;

/**
 * The source folders of a {@see MovePlan} that moved whole, each with the folder it is now.
 *
 * A source folder moved whole when every file of the plan below it moved, and every one of them
 * kept its place below one new folder. A folder of which one file did not move, or whose files went
 * to two folders, moved in part, so Sonarr and Radarr hear of none of it as a title folder. Move
 * Files asks this at the end of its run, and {@see \App\Tasks\System\StoppedMoveTitles} asks it for
 * a run that was stopped before its end.
 */
final readonly class MovedWholeFolders
{
    /**
     * Each source folder of the plan that moved whole, with its change and the folder itself. The
     * entries below each folder are read from `$entries` a page at a time, so a plan of any size is
     * never held whole.
     *
     * @param \Closure(FileOpEntry): (array{oldPath: string, newPath: string}|null) $completed The move of an entry when it is done.
     * @return list<array{change: array{kind: string, oldPath: string, newPath: string}, root: string}>
     */
    public static function of(MovePlan $plan, PlanEntryIndex $entries, \Closure $completed): array
    {
        $folders = [];
        foreach ($plan->pruneRoots as $root) {
            $folder = self::folderChange($root, $plan, $completed, $entries->pagesBelow($root));
            if ($folder !== null) {
                $folders[] = ['change' => $folder, 'root' => $root];
            }
        }

        return $folders;
    }

    /**
     * @param \Closure(FileOpEntry): (array{oldPath: string, newPath: string}|null) $completed
     * @param iterable<list<PlanEntryInterface>> $pages
     * @return array{kind: string, oldPath: string, newPath: string}|null
     */
    private static function folderChange(string $root, MovePlan $plan, \Closure $completed, iterable $pages): ?array
    {
        $normalizedRoot = PathNormalizer::normalize($root);
        $destinationRoot = null;

        foreach ($pages as $entries) {
            foreach ($entries as $entry) {
                if (!$entry instanceof FileOpEntry || $completed($entry) === null) {
                    return null;
                }
                $oldPath = PathNormalizer::normalize($entry->path);
                $relativePath = ltrim(substr($oldPath, strlen($normalizedRoot)), '/');
                $suffix = '/' . $relativePath;
                $newPath = PathNormalizer::normalize($plan->newPathOf($entry));
                if ($relativePath === '' || !str_ends_with($newPath, $suffix)) {
                    return null;
                }

                $candidateRoot = substr($newPath, 0, -strlen($suffix));
                if ($destinationRoot !== null && !PathNormalizer::equalsOnDisk($destinationRoot, $candidateRoot)) {
                    return null;
                }

                $destinationRoot = $candidateRoot;
            }
        }

        return $destinationRoot === null ? null : ['kind' => 'folder', 'oldPath' => $normalizedRoot, 'newPath' => $destinationRoot];
    }
}
