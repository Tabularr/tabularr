<?php

declare(strict_types=1);

namespace App\Tasks\Staging;

use App\Core\Files\FileTypeService;
use App\Core\Files\TempDirectoryNames;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Extraction\SubtitleTrackText;
use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;
use App\MediaProcessing\Subtitles\Inventory\WaitingVideoTrack;
use App\MediaProcessing\Subtitles\Inventory\WaitingVideoTracks;
use App\Tasks\Batch\Results\SubtitleOutput;

/**
 * The subtitle tracks runs wrote into copies of videos that wait in Staged Files, which Edit
 * Subtitles lists so a person corrects one in its Edit step before accepting the copy.
 *
 * A track is listed when the row's report names it as a subtitle output, as the Files menu and
 * Staged Files show it, in a text format a track can be read in, and while the copy is still at
 * the temp path the row names. Every other track of the copy is the library video's own track as
 * it was, which the editor lists already. Its title, language, and flags are those the copy's probe
 * read when the row was staged.
 */
final readonly class StagedVideoTracks implements WaitingVideoTracks
{
    public function __construct(
        private StagedOutputRepository $repository,
        private LanguageUtils $languages,
        private ResultHandler $resultHandler,
    ) {}

    #[\Override]
    public function forVideos(array $videoIds): array
    {
        $rows = $this->repository->findWaitingWithSubtitleOutputs($videoIds)->log($this->resultHandler, __METHOD__);
        $tracks = [];
        foreach ($rows->isSuccess() ? $rows->getValue() : [] as $row) {
            if ($row instanceof StagedOutput) {
                foreach ($this->tracksOf($row) as $track) {
                    $tracks[$row->mediaFileId][] = $track;
                }
            }
        }

        return $tracks;
    }

    #[\Override]
    public function at(string $path): array
    {
        // A copy waits in a .tmp folder, so only such a path is asked about.
        if (basename(dirname($path)) !== '.tmp') {
            return [];
        }
        $rows = $this->repository->listWaiting()->log($this->resultHandler, __METHOD__);
        foreach ($rows->isSuccess() ? $rows->getValue() : [] as $row) {
            $copy = $row instanceof StagedOutput ? self::copyOf($row) : null;
            if ($copy !== null && PathNormalizer::equalsOnDisk($copy->tempPath, $path)) {
                return $this->tracksOf($row);
            }
        }

        return [];
    }

    /**
     * The file of the row that is the copy of the video, as Staged Files plays it: the first video
     * the row holds at a temp path.
     */
    public static function copyOf(StagedOutput $row): ?StagedFile
    {
        foreach ($row->files as $file) {
            if ($file->role->holdsTemp() && FileTypeService::isPrimaryMediaExtension(TempDirectoryNames::extensionOf($file->tempPath))) {
                return $file;
            }
        }

        return null;
    }

    /** @return list<WaitingVideoTrack> */
    private function tracksOf(StagedOutput $row): array
    {
        $copy = self::copyOf($row);
        if ($copy === null) {
            return [];
        }
        clearstatcache(true, WindowsLongPath::forPhp($copy->tempPath));
        $stat = @stat(WindowsLongPath::forPhp($copy->tempPath));
        if ($stat === false) {
            return [];
        }
        $fingerprint = new SourceFingerprint($stat['size'], $stat['mtime']);
        $tracks = [];
        foreach ($row->report->subtitleOutputs ?? [] as $output) {
            if (!$output instanceof SubtitleOutput || !SubtitleTrackText::reads($output->format)) {
                continue;
            }
            $probed = $copy->probe->subtitles[$output->track] ?? null;
            $language = trim((string) $probed?->language);
            $tracks[] = new WaitingVideoTrack(
                stagedId: $row->id,
                videoId: $row->mediaFileId,
                videoPath: $row->sourcePath,
                copyPath: $copy->tempPath,
                track: $output->track,
                title: $probed->title ?? $output->name,
                language: $language,
                languageCode: $language === '' ? '' : strtolower($this->languages->normalizeToIso2($language) ?? ''),
                format: $output->format,
                forced: $probed->forced ?? false,
                default: $probed->default ?? false,
                fingerprint: $fingerprint,
            );
        }

        return $tracks;
    }
}
