<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Services;

use App\Core\Utils\NameMark;

/** Identifies default dispositions that the MP4 muxer cannot preserve. */
final class Mp4TrackDefaults
{
    public const string WARNING = 'MP4 requires a default track of each retained type; convert to MKV to clear every default of a type.';

    /** @param list<array{kind:string,default:?bool}> $streams */
    public static function refusalReason(string $container, array $streams): ?string
    {
        $kind = self::refusedKind($container, $streams);

        return $kind === null ? null : sprintf(NameMark::fromStars('An MP4 cannot hold this edit, because it needs a *Default* %s track. Turn on *Convert Unsupported Videos to MKV* to edit it.'), $kind);
    }

    /**
     * The first kind of track, as audio, video or subtitle, that an MP4 edit would leave
     * with no Default track, or null when every kind keeps one or the file is not MP4.
     *
     * @param list<array{kind:string,default:?bool}> $streams
     */
    public static function refusedKind(string $container, array $streams): ?string
    {
        if (!in_array(strtolower($container), ['mp4', 'm4v'], true)) {
            return null;
        }
        $byKind = [];
        foreach ($streams as $stream) {
            $byKind[$stream['kind']][] = $stream['default'];
        }
        foreach ($byKind as $kind => $defaults) {
            if (!in_array(true, $defaults, true) && !in_array(null, $defaults, true)) {
                return $kind === 'text' ? 'subtitle' : (string) $kind;
            }
        }
        return null;
    }
}
