<?php

declare(strict_types=1);

namespace App\Web\ValueCatalogs;

use App\Core\Models\Result;
use App\Core\ValueCatalog;
use App\MediaProcessing\Audio\MetadataProviders\FfmpegAudioEncoders;

/**
 * The ffmpeg audio encoders a track's codec maps to. Each codec name that maps to an
 * encoder, such as `dts-hd master audio`, is an alias of it. The library stores MediaInfo
 * formats rather than encoders, so the catalog has no library source.
 */
final class AudioCodecCatalogProvider implements ValueCatalogProvider
{
    #[\Override]
    public function catalog(): ValueCatalog
    {
        return ValueCatalog::AudioCodec;
    }

    #[\Override]
    public function supplied(): array
    {
        $entries = [];
        foreach (FfmpegAudioEncoders::NAMES as $encoder => $name) {
            $aliases = array_values(array_diff(FfmpegAudioEncoders::codecsOf($encoder), [strtolower($name), $encoder]));
            $entries[] = new CatalogEntry($encoder, $name, $aliases);
        }

        return $entries;
    }

    #[\Override]
    public function library(): ?Result
    {
        return null;
    }
}
