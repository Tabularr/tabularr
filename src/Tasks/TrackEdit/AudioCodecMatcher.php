<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit;

use App\MediaInfo\AudioCodecFamily;
use App\MediaProcessing\Audio\MetadataProviders\FfmpegAudioEncoders;
use App\Tasks\TrackEdit\Compiler\TrackCompileContext;

/** Matches catalog codec families and exact names from the stored track. */
final class AudioCodecMatcher
{
    /** @param list<string> $values */
    public static function matches(TrackSnapshot $track, array $values): bool
    {
        $names = TrackCompileContext::formatNames($track);
        $trackFamily = AudioCodecFamily::resolve($track->format, $track->formatCommercial, $track->codecId, $track->formatProfile);
        foreach ($values as $value) {
            $value = strtolower(trim($value));
            $family = self::family($value);
            if ($family !== null ? $family === $trackFamily : in_array($value, array_map('strtolower', $names), true)) {
                return true;
            }
        }

        return false;
    }

    /** Only catalog ids and display names denote a codec family. */
    private static function family(string $value): ?string
    {
        foreach (FfmpegAudioEncoders::NAMES as $encoder => $name) {
            if ($encoder === $value || strtolower($name) === $value) {
                return $encoder;
            }
        }

        return null;
    }

}
