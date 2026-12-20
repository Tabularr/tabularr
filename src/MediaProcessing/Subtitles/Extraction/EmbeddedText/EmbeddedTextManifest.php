<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Extraction\EmbeddedText;

use App\Core\Models\Result;
use App\Core\Utils\Json;

/**
 * Every subtitle track one completed extraction found in a video, and what it kept for each.
 *
 * A manifest exists on disk only for a finished extraction, so a reader trusts only the
 * files it names.
 */
final readonly class EmbeddedTextManifest
{
    /**
     * The version of what an extraction keeps. A manifest of another version is not read, so its
     * video is extracted again when asked for. Version 3 keeps every time on the clock the player
     * shows the video on, which version 2 did not for an MKV whose clock starts far from 0, and
     * version 4 keeps the text a task reads to write an edited track back.
     */
    public const int VERSION = 4;

    /** @param list<EmbeddedTextTrack> $tracks */
    private function __construct(
        public EmbeddedTextKey $key,
        public array           $tracks,
        public int             $extractedAt,
    ) {}

    /** @param list<EmbeddedTextTrack> $tracks The tracks in stream order. */
    public static function fromExtraction(EmbeddedTextKey $key, array $tracks, int $extractedAt): self
    {
        return new self($key, $tracks, $extractedAt);
    }

    /**
     * The track a caller names by its UID, or by its stream order when the caller or the track at
     * that position has no UID.
     *
     * A UID that matches nothing finds no track with another UID, even at the same stream order,
     * because it is a different track. The extraction reads a UID from an MKV alone, so a track of
     * a WebM, which MediaInfo gives one, is found by its stream order.
     */
    public function findTrack(?string $uniqueId, ?int $streamOrder): ?EmbeddedTextTrack
    {
        $named = $uniqueId !== null && $uniqueId !== '';
        if ($named) {
            foreach ($this->tracks as $track) {
                if ($track->uniqueId === $uniqueId) {
                    return $track;
                }
            }
        }
        $track = $streamOrder === null
            ? null
            : array_find($this->tracks, static fn(EmbeddedTextTrack $track): bool => $track->streamOrder === $streamOrder);

        return $named && $track !== null && (string) $track->uniqueId !== '' ? null : $track;
    }

    /** @return Result<string> */
    public function toJson(): Result
    {
        $encoded = Json::encodeStored([
            'version'      => self::VERSION,
            'entry'        => $this->key->directoryName(),
            'extracted_at' => $this->extractedAt,
            'tracks'       => array_map(static fn(EmbeddedTextTrack $track): array => $track->toArray(), $this->tracks),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        if ($encoded === null) {
            return Result::invalidJsonFailure('Could not encode the embedded text manifest for storage.');
        }
        return Result::successWithString($encoded);
    }

    /**
     * Reads a manifest {@see toJson()} wrote for `$key`, or returns null for anything else.
     *
     * A manifest naming another entry is refused, so a directory copied under a new name
     * never serves another video's tracks.
     */
    public static function fromJson(string $json, EmbeddedTextKey $key, ?string &$problem): ?self
    {
        $problem = null;
        $data = Json::decodeStored($json, $jsonError);
        if ($jsonError !== null || !is_array($data)) {
            $problem = $jsonError ?? 'Expected an array or object.';
        }
        if (!is_array($data)
            || ($data['version'] ?? null) !== self::VERSION
            || ($data['entry'] ?? null) !== $key->directoryName()
            || !is_int($data['extracted_at'] ?? null)
            || !is_array($data['tracks'] ?? null)
        ) {
            return null;
        }

        $tracks = [];
        foreach ($data['tracks'] as $row) {
            $track = is_array($row) ? EmbeddedTextTrack::fromArray($row) : null;
            if ($track === null) {
                return null;
            }
            $tracks[] = $track;
        }

        return new self($key, $tracks, $data['extracted_at']);
    }
}
