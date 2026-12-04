<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeRename;

use App\Config\SettingsRegistry;
use App\Core\Files\FolderListing;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\MonotonicClock;
use App\Nfo\Scan\NfoRole;

/**
 * Counts the NFO files beside the episodes of series, which hold numbers of their own. It lists the
 * folders, because the library holds an NFO file only where a library path reads them.
 */
class EpisodeRenameNfoFiles
{
    public function __construct(
        private readonly EpisodeRenameRepository $repository,
        private readonly MonotonicClock $clock,
    ) {}

    /** Whether a file is the NFO file of this video. */
    public static function isOf(string $path, string $video): bool
    {
        return $path === NfoRole::pathNamedAfter($video);
    }

    /**
     * @param list<int> $titleIds
     * @return Result<array{count: int, whole: bool}> How many, and whether every folder was looked at in time.
     */
    public function count(array $titleIds): Result
    {
        $ends = $this->clock->now() + SettingsRegistry::EPISODE_RENAME_NFO_COUNT_SECONDS;
        $count = 0;
        foreach ($titleIds as $titleId) {
            $files = $this->repository->files($titleId);
            if ($files->isFailure()) {
                return $files;
            }
            $byFolder = [];
            foreach ($files->getValue() as $file) {
                $byFolder[dirname($file->path)][basename(NfoRole::pathNamedAfter($file->path))] = true;
            }
            foreach ($byFolder as $folder => $names) {
                $there = array_fill_keys(@FolderListing::scan(WindowsLongPath::forPhp((string) $folder)) ?: [], true);
                $count += count(array_intersect_key($names, $there));
                if ($this->clock->now() >= $ends) {
                    return Result::successWithArray(['count' => $count, 'whole' => false], 'NFO files counted in part.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
                }
            }
        }

        return Result::successWithArray(['count' => $count, 'whole' => true], 'NFO files counted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
