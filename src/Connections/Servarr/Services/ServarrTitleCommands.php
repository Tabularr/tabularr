<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Services;

use App\Connections\Servarr\Clients\ServarrNamingConfigClient;
use App\Connections\Servarr\Clients\SonarrManualImportClient;
use App\Connections\Servarr\Models\ServarrTitleRef;
use App\Connections\Servarr\Updates\ServarrCommandProcessor;
use App\Connections\Servarr\Updates\ServarrFileRenameProcessor;
use App\Connections\Servarr\Updates\ServarrProcessor;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\MediaManager\MediaManagerFileRenamer;
use App\MediaManager\MediaManagerTitleRescan;
use App\MediaManager\Models\MediaManagerRenameAdjustments;
use App\MediaManager\Models\MediaManagerTitle;

/**
 * Rescans and renames one Sonarr series or Radarr movie, and moves files of a Sonarr series to other
 * episodes the way Sonarr's Manage Episodes does.
 *
 * Lidarr rescans folders rather than titles, and Tabularr renames no files through it, so it is not served.
 * The title is the {@see ServarrTitleRef} that {@see resolveTitle()} returned.
 */
final readonly class ServarrTitleCommands implements MediaManagerTitleRescan, MediaManagerFileRenamer
{
    public function __construct(
        private ServarrProcessor           $servarrProcessor,
        private ServarrCommandProcessor    $commandProcessor,
        private ServarrFileRenameProcessor $fileRenameProcessor,
        private SonarrManualImportClient   $manualImport,
        private ResultHandler              $resultHandler,
        private ServarrNamingConfigClient  $namingConfig,
    ) {}

    public function types(): array
    {
        return ['sonarr', 'radarr'];
    }

    public function resolveTitle(string $titlePath): Result
    {
        return $this->servarrProcessor->resolveTitle($titlePath);
    }

    /** Sonarr and Radarr rescan the one title of the ID, so they add none whatever `$mayAddTitles` says. */
    public function rescanAndWait(MediaManagerTitle $title, bool $mayAddTitles): Result
    {
        if (!$title instanceof ServarrTitleRef) {
            return self::notResolvedHere($title);
        }

        return $this->commandProcessor->rescanAndWait($title->context, $title->itemId);
    }

    public function planRenames(
        MediaManagerTitle             $title,
        array                         $taskRunFiles,
        MediaManagerRenameAdjustments $adjustments,
        bool                          $verifyCurrent,
    ): Result {
        if (!$title instanceof ServarrTitleRef) {
            return self::notResolvedHere($title);
        }

        return $this->fileRenameProcessor->plan($title, $taskRunFiles, $adjustments, $verifyCurrent);
    }

    public function renameAndWait(MediaManagerTitle $title, array $fileIds): Result
    {
        if (!$title instanceof ServarrTitleRef) {
            return self::notResolvedHere($title);
        }

        return $this->commandProcessor->renameFilesAndWait($title->context, $title->itemId, $fileIds);
    }

    public function moveToEpisodes(MediaManagerTitle $title, array $moves): Result
    {
        if (!$title instanceof ServarrTitleRef) {
            return self::notResolvedHere($title);
        }
        if ($title->context->getType() !== 'sonarr') {
            return Result::invalidArgumentFailure(LogText::name($title->context->getConnectionName()) . ' has no episodes to move files to.', LogLevel::Notice);
        }
        $taken = [];
        foreach ($moves as $episodeIds) {
            foreach ($episodeIds as $episodeId) {
                if (isset($taken[$episodeId])) {
                    return Result::invalidArgumentFailure('Two files were sent to one episode, so no file was moved.', LogLevel::Warning);
                }
                $taken[$episodeId] = true;
            }
        }
        $listed = $this->manualImport->files($title->context, $title->itemId)->log($this->resultHandler, __METHOD__);
        if ($listed->isFailure()) {
            return $listed;
        }
        // A file Sonarr keeps on an episode another file moves to would be replaced by that file, so
        // every file on such an episode must move away in the same step, as in a swap.
        $moving = [];
        foreach ($moves as $path => $episodeIds) {
            $file = self::listed($listed->getValue(), (string) $path);
            $moving[Cast::toInt($file['episodeFileId'] ?? 0)] = true;
        }
        foreach ($listed->getValue() as $file) {
            $fileId = Cast::toInt($file['episodeFileId'] ?? 0);
            $on = array_map(static fn(mixed $episode): int => is_array($episode) ? Cast::toInt($episode['id'] ?? 0) : 0, is_array($file['episodes'] ?? null) ? $file['episodes'] : []);
            if ($fileId > 0 && !isset($moving[$fileId]) && array_intersect($on, array_keys($taken)) !== []) {
                return Result::invalidArgumentFailure(LogText::name($title->context->getConnectionName()) . ' keeps ' . LogText::path(Cast::toString($file['relativePath'] ?? '')) . ' on an episode another file would move to, so no file was moved.', LogLevel::Warning);
            }
        }
        $files = [];
        foreach ($moves as $path => $episodeIds) {
            $file = self::listed($listed->getValue(), (string) $path);
            if ($file === null) {
                return Result::invalidArgumentFailure(LogText::name($title->context->getConnectionName()) . ' does not list ' . LogText::path((string) $path) . ', so no file was moved.', LogLevel::Warning);
            }
            $files[] = [
                'path'          => $file['path'] ?? '',
                'folderName'    => $file['folderName'] ?? null,
                'seriesId'      => $title->itemId,
                'episodeIds'    => array_values($episodeIds),
                'releaseGroup'  => $file['releaseGroup'] ?? null,
                'quality'       => $file['quality'] ?? null,
                'languages'     => $file['languages'] ?? [],
                'indexerFlags'  => $file['indexerFlags'] ?? 0,
                'releaseType'   => $file['releaseType'] ?? 'singleEpisode',
                'downloadId'    => null,
                'episodeFileId' => $file['episodeFileId'] ?? 0,
            ];
        }

        return $files === [] ? Result::success() : $this->commandProcessor->manualImportAndWait($title->context, $title->itemId, $files);
    }

    public function mayStillRename(MediaManagerTitle $title): Result
    {
        return $title instanceof ServarrTitleRef
            ? $this->commandProcessor->hasUnfinishedRename($title->context, $title->itemId)
            : self::notResolvedHere($title);
    }

    public function renamesFiles(MediaManagerTitle $title): ?bool
    {
        if (!$title instanceof ServarrTitleRef) {
            return null;
        }
        $naming = $this->namingConfig->fetch($title->context)->log($this->resultHandler, __METHOD__);

        return $naming->isSuccess() ? $naming->getValue()->renames : null;
    }

    /**
     * The file Manual Import lists at this path, by its path inside the series' folder, which is
     * the same on Sonarr's side and Tabularr's whatever their mounts, or null. A file Sonarr does
     * not manage has no episode file and is never moved.
     *
     * @param list<array<string, mixed>> $listed
     * @return array<string, mixed>|null
     */
    private static function listed(array $listed, string $path): ?array
    {
        $wanted = str_replace('\\', '/', $path);
        foreach ($listed as $file) {
            $relative = str_replace('\\', '/', Cast::toString($file['relativePath'] ?? ''));
            if ($relative !== '' && Cast::toInt($file['episodeFileId'] ?? 0) > 0 && str_ends_with($wanted, '/' . $relative)) {
                return $file;
            }
        }

        return null;
    }

    /** @return Result<never> */
    private static function notResolvedHere(MediaManagerTitle $title): Result
    {
        return Result::invalidArgumentFailure('A ' . $title->type() . ' title was not resolved by Sonarr or Radarr.', LogLevel::Error);
    }
}
