<?php

declare(strict_types=1);

namespace App\Web\Services\Subtitles;

use App\Core\Files\FileExtension;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\Inventory\SubtitleOrigin;
use App\MediaProcessing\Subtitles\Inventory\SubtitleSource;
use App\MediaProcessing\Subtitles\Inventory\VideoSubtitles;
use App\MediaProcessing\Subtitles\Received\ReceivedSubtitleFile;

/** Builds the preview source of a staged subtitle against its matched video. */
final class ReceivedSubtitlePreviewFactory
{
    public function create(VideoSubtitles $video, ReceivedSubtitleFile $file, string $path): LocatedSubtitleSource
    {
        $extension = strtolower(FileExtension::of($file->name));
        $source = new SubtitleSource(
            SubtitleOrigin::External,
            $video->videoId,
            $path,
            $file->name,
            $file->name,
            null,
            null,
            '',
            '',
            '',
            false,
            false,
            false,
            false,
            SubtitleFormat::fromExtension($extension),
            strtoupper($extension),
            null,
            null,
            null,
            null,
        );

        return new LocatedSubtitleSource($video, $source);
    }
}
