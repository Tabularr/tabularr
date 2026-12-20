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
     * @param array<string, array{oldPath: string, newPath: string}> $completed The plan's moves that are done, by the on-disk key of the old path.
     * @param \Closure(string): list<FileOpEntry> $entriesBelow The plan's entries below a source folder.
     * @return list<array{change: array{kind: string, oldPath: string, newPath: string}, coveredKeys: list<string>}>
     */
    public static function of(MovePlan $plan, array $completed, \Closure $entriesBelow): array
    {
        $folders = [];
        foreach ($plan->pruneRoots as $root) {
            $folder = self::folderChange($root, $plan, $completed, $entriesBelow($root));
            if ($folder !== null) {
                $folders[] = $folder;
            }
        }

        return $folders;
    }

    /**
     * @param array<string, array{oldPath: string, newPath: string}> $completed
     * @param list<FileOpEntry> $entries
     * @return array{change: array{kind: string, oldPath: string, newPath: string}, coveredKeys: list<string>}|null
     */
    private static function folderChange(string $root, MovePlan $plan, array $completed, array $entries): ?array
    {
        $normalizedRoot = PathNormalizer::normalize($root);
        $destinationRoot = null;
        $coveredKeys = [];

        foreach ($entries as $entry) {
            $oldPath = PathNormalizer::normalize($entry->path);
            $key = PathNormalizer::onDiskKey($oldPath);
            if (!isset($completed[$key])) {
                return null;
            }

            $relativePath = ltrim(substr($oldPath, strlen($normalizedRoot)), '/');
            $suffix = '/' . $relativePath;
            $newPath = PathNormalizer::normalize($entry->newPath ?? PathNormalizer::join($plan->destinationDir, basename($entry->path)));
            if ($relativePath === '' || !str_ends_with($newPath, $suffix)) {
                return null;
            }

            $candidateRoot = substr($newPath, 0, -strlen($suffix));
            if ($destinationRoot !== null && !PathNormalizer::equalsOnDisk($destinationRoot, $candidateRoot)) {
                return null;
            }

            $destinationRoot = $candidateRoot;
            $coveredKeys[] = $key;
        }

        if ($destinationRoot === null) {
            return null;
        }

        return [
            'change'      => ['kind' => 'folder', 'oldPath' => $normalizedRoot, 'newPath' => $destinationRoot],
            'coveredKeys' => $coveredKeys,
        ];
    }
}
