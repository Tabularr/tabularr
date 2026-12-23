<?php

declare(strict_types=1);

namespace App\MediaProcessing\Joining;

use App\Core\Utils\Cast;

/**
 * One track of a part as `mkvmerge -J` reports it. A value the container does not state is null.
 * `$languageTag` holds the region and the script of a track that states them.
 */
final readonly class PartTrack
{
    private function __construct(
        public ?int    $id,
        public string  $type,
        public string  $codec,
        public ?string $codecId,
        public ?string $dimensions,
        public ?string $displayDimensions,
        public ?int    $frameNanoseconds,
        public ?int    $channels,
        public ?int    $sampleRate,
        public ?int    $bitsPerSample,
        public string  $language,
        public string  $languageTag,
        public string  $name,
        public bool    $default,
        public bool    $forced,
    ) {}

    /**
     * The tracks of a file's identification, in the order mkvmerge lists them.
     *
     * @param array<array-key, mixed> $identified
     * @return list<self>
     */
    public static function listFrom(array $identified): array
    {
        $tracks = [];
        $listed = $identified['tracks'] ?? null;
        foreach (is_array($listed) ? $listed : [] as $track) {
            if (!is_array($track)) {
                continue;
            }
            $properties = is_array($track['properties'] ?? null) ? $track['properties'] : [];
            $language = Cast::toString($properties['language'] ?? null);
            $ietf = Cast::toString($properties['language_ietf'] ?? null);
            $tracks[] = new self(
                id              : Cast::toIntOrNull($track['id'] ?? null),
                type            : Cast::toString($track['type'] ?? null),
                codec           : Cast::toString($track['codec'] ?? null),
                codecId         : Cast::toStringOrNull($properties['codec_id'] ?? null),
                dimensions      : Cast::toStringOrNull($properties['pixel_dimensions'] ?? null),
                displayDimensions: Cast::toStringOrNull($properties['display_dimensions'] ?? null),
                frameNanoseconds: Cast::toIntOrNull($properties['default_duration'] ?? null),
                channels        : Cast::toIntOrNull($properties['audio_channels'] ?? null),
                sampleRate      : Cast::toIntOrNull($properties['audio_sampling_frequency'] ?? null),
                bitsPerSample   : Cast::toIntOrNull($properties['audio_bits_per_sample'] ?? null),
                language        : $language,
                languageTag     : in_array($ietf, ['', 'und'], true) ? $language : $ietf,
                name            : Cast::toString($properties['track_name'] ?? null),
                default         : Cast::toBool($properties['default_track'] ?? false),
                forced          : Cast::toBool($properties['forced_track'] ?? false),
            );
        }

        return $tracks;
    }
}
