<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Services;

use App\Connections\Servarr\Models\ServarrTitleRef;
use App\Connections\Servarr\Updates\ServarrCommandProcessor;
use App\Connections\Servarr\Updates\ServarrFileRenameProcessor;
use App\Connections\Servarr\Updates\ServarrProcessor;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\MediaManager\MediaManagerFileRenamer;
use App\MediaManager\MediaManagerTitleRescan;
use App\MediaManager\Models\MediaManagerRenameAdjustments;
use App\MediaManager\Models\MediaManagerTitle;

/**
 * Rescans and renames one Sonarr series or Radarr movie.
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
    ) {}

    public function types(): array
    {
        return ['sonarr', 'radarr'];
    }

    public function resolveTitle(string $titlePath): Result
    {
        return $this->servarrProcessor->resolveTitle($titlePath);
    }

    public function rescanAndWait(MediaManagerTitle $title): Result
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

    /** @return Result<never> */
    private static function notResolvedHere(MediaManagerTitle $title): Result
    {
        return Result::invalidArgumentFailure('A ' . $title->type() . ' title was not resolved by Sonarr or Radarr.', LogLevel::Error);
    }
}
