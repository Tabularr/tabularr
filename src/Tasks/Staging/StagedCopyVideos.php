<?php

declare(strict_types=1);

namespace App\Tasks\Staging;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\User\Subtitles\EditSubtitleTracksInStagedFiles;

/**
 * The video in the library that each copy a run takes belongs to, for a run of Edit Subtitle Tracks
 * in Staged Files, whose files are copies of videos that wait in Staged Files.
 *
 * Such a copy waits in a hidden folder under a name that starts with a dot and holds eight hex
 * characters, which a person never chose and does not know, so a page names the copy by the video it
 * was made from, with Staged Files beside it. The run's plan names each copy with the media file of its
 * video, and a media file's row is never deleted, so the video is found for a run of any age, after its
 * copy was accepted, rejected, or replaced too.
 */
class StagedCopyVideos
{
    public function __construct(
        private readonly TaskRegistry        $tasks,
        private readonly MediaFileRepository $files,
        private readonly ResultHandler       $resultHandler,
        private readonly LoggerInterface     $logger,
    ) {}

    /**
     * The video of each copy the runs take, by run and by the copy's path in its on-disk key, for the
     * runs among `$jobs` that take copies. A run of any other task reads nothing, and a video whose
     * path cannot be read leaves its copy out, so a page shows that copy by its own path.
     *
     * @param iterable<TaskJob> $jobs
     * @return array<int, array<string, string>>
     */
    public function ofJobs(iterable $jobs): array
    {
        $taskKey = $this->tasks->keyFor(EditSubtitleTracksInStagedFiles::class);
        $videoIds = [];
        foreach ($jobs as $job) {
            if ($job->taskKey !== $taskKey || !$job->hasPlan) {
                continue;
            }
            foreach (Cast::toList($job->plan()['entries'] ?? null) as $entry) {
                $path = is_array($entry) ? Cast::toString($entry['path'] ?? '') : '';
                $videoId = is_array($entry) ? Cast::toInt($entry['video_id'] ?? 0) : 0;
                if ($path !== '' && $videoId > 0) {
                    $videoIds[$job->id][PathNormalizer::onDiskKey($path)] = $videoId;
                }
            }
        }
        if ($videoIds === []) {
            return [];
        }

        $read = $this->files->findFilePathsByIds(array_values(array_unique(array_merge(...array_values(array_map('array_values', $videoIds))))))->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            $this->logger->warning('The videos of copies that wait in Staged Files could not be read, so a page names those copies by their own paths: ' . $read->getMessage(), LogCategory::forClass(self::class));
            return [];
        }
        $paths = $read->getValue();

        $videos = [];
        foreach ($videoIds as $jobId => $copies) {
            foreach ($copies as $copyKey => $videoId) {
                if (isset($paths[$videoId])) {
                    $videos[$jobId][$copyKey] = $paths[$videoId];
                }
            }
        }

        return $videos;
    }

    /**
     * The video of each copy one run takes, by the copy's path in its on-disk key.
     *
     * @return array<string, string>
     */
    public function ofJob(TaskJob $job): array
    {
        return $this->ofJobs([$job])[$job->id] ?? [];
    }
}
