<?php

declare(strict_types=1);

namespace App\MediaInfo\History;

use App\Core\Utils\Json;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoMusic;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoRecordBuilder;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Models\MediaInfoVideo;

/**
 * Turns the curated `mediainfo_*` rows of one version into `snapshot_json` and back into a
 * {@see MediaInfoRecord}.
 *
 * The JSON keeps each row's non-null columns under its section name, so a snapshot of a
 * typical mkv stays under a kilobyte. Decoding feeds the rows to the models' own `fromRow()`,
 * and every column a snapshot does not keep reads as null.
 */
final class MediaInfoSnapshotCodec
{
    /**
     * Encodes the sections {@see MediaInfoSnapshotRepository::capture()} read. Returns null
     * when PHP cannot encode a value, so the writer refuses the row.
     *
     * @param array<string, mixed> $general
     * @param list<array<string, mixed>> $video
     * @param list<array<string, mixed>> $audio
     * @param list<array<string, mixed>> $text
     * @param array<string, mixed>|null $music
     */
    public static function encode(array $general, array $video, array $audio, array $text, ?array $music): ?string
    {
        $snapshot = ['general' => self::withoutNulls($general)];
        foreach (['video' => $video, 'audio' => $audio, 'text' => $text] as $section => $rows) {
            if ($rows !== []) {
                $snapshot[$section] = array_map(self::withoutNulls(...), $rows);
            }
        }
        if ($music !== null && self::withoutNulls($music) !== []) {
            $snapshot['music'] = self::withoutNulls($music);
        }

        return Json::encodeValue($snapshot);
    }

    /**
     * The record a snapshot describes, with `$mediaFileId` on every model. Returns null and
     * sets `$problem` when the JSON is not a snapshot.
     */
    public static function decode(string $json, int $mediaFileId, ?string &$problem): ?MediaInfoRecord
    {
        $problem = null;
        $decoded = Json::decodeValue($json, $jsonError);
        if ($jsonError !== null || !is_array($decoded) || !is_array($decoded['general'] ?? null)) {
            $problem = $jsonError ?? 'Expected an object with a general section.';
            return null;
        }

        // A snapshot keeps no `extra_json` or `misc_json`, which are the only columns a
        // model's fromRow() reports a problem about, so each result is a plain success.
        $builder = new MediaInfoRecordBuilder();
        $builder->setGeneral(MediaInfoGeneral::fromRow(self::row($decoded['general'], $mediaFileId))->getValue());
        foreach (self::rows($decoded['video'] ?? null) as $values) {
            $builder->addVideoTrack(MediaInfoVideo::fromRow(self::row($values, $mediaFileId))->getValue());
        }
        foreach (self::rows($decoded['audio'] ?? null) as $values) {
            $builder->addAudioTrack(MediaInfoAudio::fromRow(self::row($values, $mediaFileId))->getValue());
        }
        foreach (self::rows($decoded['text'] ?? null) as $values) {
            $builder->addTextTrack(MediaInfoText::fromRow(self::row($values, $mediaFileId))->getValue());
        }
        if (is_array($decoded['music'] ?? null)) {
            $builder->setMusic(MediaInfoMusic::fromRow(self::row($decoded['music'], $mediaFileId)));
        }

        return $builder->build();
    }

    /**
     * A stored row as `fromRow()` reads it: the snapshot's columns plus the version's id.
     *
     * @param array<mixed> $values
     * @return array<string, mixed>
     */
    private static function row(array $values, int $mediaFileId): array
    {
        $row = ['media_file_id' => $mediaFileId];
        foreach ($values as $column => $value) {
            if (is_string($column)) {
                $row[$column] = $value;
            }
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private static function withoutNulls(array $values): array
    {
        return array_filter($values, static fn(mixed $value): bool => $value !== null);
    }

    /** @return list<array<mixed>> */
    private static function rows(mixed $section): array
    {
        if (!is_array($section)) {
            return [];
        }

        return array_values(array_filter($section, is_array(...)));
    }
}
