<?php

declare(strict_types=1);

namespace Tests\Support\MediaInfo;

use App\Core\Utils\Json;
use App\Core\Utils\LanguageUtils;
use App\MediaInfo\History\MediaInfoSnapshotCodec;
use App\MediaInfo\History\MediaInfoSnapshotFields;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Parsing\MediaInfoJsonParser;
use App\MediaInfo\Parsing\MusicTagNormalizer;
use PHPUnit\Framework\Assert;
use Tests\Support\Logging\SpyLogger;

/**
 * Real `mediainfo --Output=JSON` probes of one file before and after a change, from
 * `tests/Fixtures/MediaInfoCompare/`, and the snapshot a replaced version keeps of them.
 *
 * The files are copies of lab library media changed with the tools a task runs. `episode` is
 * an anime episode with English and Japanese AAC and three English subtitles. `removal` kept
 * its ASS track alone (`mkvmerge -s 4`), `reorder` swapped both audio tracks and the first two
 * subtitles, and `split-part1` and `split-part2` are its halves. `clip` is its first minute
 * and `transcode` that minute through ffmpeg: AVC, E-AC-3 English, and no forced subtitle.
 * `track` is a FLAC song and `retag` the same song with its artist, album artist and genre
 * rewritten.
 */
trait ReadsCompareProbes
{
    private static function probe(string $name): MediaInfoRecord
    {
        $json = Json::decodeValue((string) file_get_contents(dirname(__DIR__, 2) . '/Fixtures/MediaInfoCompare/' . $name . '.json'), $error);
        Assert::assertNull($error, 'Unreadable probe fixture ' . $name);
        Assert::assertIsArray($json, 'Unreadable probe fixture ' . $name);
        /** @var array<string, mixed> $json */
        $parser = new MediaInfoJsonParser(new SpyLogger(), new LanguageUtils(), new MusicTagNormalizer());

        return $parser->parse($json, 7, 1_760_000_000, 0);
    }

    /**
     * The record as a snapshot keeps it: the probe's curated columns encoded and decoded by
     * the codec a snapshot is stored with, every other field null.
     */
    private static function snapshotOf(MediaInfoRecord $record): MediaInfoRecord
    {
        $json = MediaInfoSnapshotCodec::encode(
            self::snapshotRow($record->general, MediaInfoSnapshotFields::GENERAL),
            array_values(array_map(static fn(object $track): array => self::snapshotRow($track, MediaInfoSnapshotFields::VIDEO), $record->videoTracks)),
            array_values(array_map(static fn(object $track): array => self::snapshotRow($track, MediaInfoSnapshotFields::AUDIO), $record->audioTracks)),
            array_values(array_map(static fn(object $track): array => self::snapshotRow($track, MediaInfoSnapshotFields::TEXT), $record->textTracks)),
            $record->music === null ? null : self::snapshotRow($record->music, MediaInfoSnapshotFields::MUSIC),
        );
        Assert::assertIsString($json, 'The snapshot codec refused the probe.');
        $snapshot = MediaInfoSnapshotCodec::decode($json, 7, $problem);
        Assert::assertInstanceOf(MediaInfoRecord::class, $snapshot, (string) $problem);

        return $snapshot;
    }

    /**
     * A model's values under the stored column names a snapshot keeps.
     *
     * @param list<string> $columns
     * @return array<string, mixed>
     */
    private static function snapshotRow(?object $model, array $columns): array
    {
        $row = [];
        foreach ($model === null ? [] : get_object_vars($model) as $property => $value) {
            $column = strtolower((string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '_', $property));
            if (in_array($column, $columns, true)) {
                $row[$column] = is_bool($value) ? (int) $value : $value;
            }
        }

        return $row;
    }
}
