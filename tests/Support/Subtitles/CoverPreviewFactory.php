<?php

declare(strict_types=1);

namespace Tests\Support\Subtitles;

use App\Config\Config;
use App\Core\Utils\DisplayUtils;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Cover\CoverAssWriter;
use App\MediaProcessing\Subtitles\Cover\CoverPreview;
use App\MediaProcessing\Subtitles\Cover\CoverText;
use App\MediaProcessing\Subtitles\Cover\CoverTiming;
use Tests\Support\FileTransferFactory;

/** A {@see CoverPreview} over the real Fix preview, parser and cover engine. */
final class CoverPreviewFactory
{
    public static function create(Config $config, DisplayUtils $displayUtils): CoverPreview
    {
        return new CoverPreview(
            (new FixPreviewFactory($config, $displayUtils))->preview,
            CueListLoaderFactory::real(),
            new CoverTiming(),
            new CoverText(),
            new CoverAssWriter(),
            new ResultHandler(FileTransferFactory::silentLogger()),
        );
    }
}
