<?php

declare(strict_types=1);

namespace App\Tasks\Staging;

use App\Core\Utils\ResultHandler;
use App\MediaInfo\Services\MediaInfoService;

/**
 * Reads a staged output's container, duration and tracks when it is staged.
 *
 * The read is in memory and writes no `mediainfo_*` rows, because the output has no
 * `media_files` row until it is accepted. A probe that fails leaves the entry without one,
 * and the output is staged anyway: the Changes panel then lists what the report names.
 */
class StagedOutputProber
{
    public function __construct(
        private readonly MediaInfoService $mediaInfo,
        private readonly ResultHandler    $resultHandler,
    ) {}

    public function probe(string $path): ?StagedOutputProbe
    {
        $read = $this->mediaInfo->getMediaInfoForPathInMemory($path)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return null;
        }

        return StagedOutputProbe::fromRecord($read->getValue());
    }
}
