<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo\History;

use App\Core\Utils\RowCast;
use App\MediaInfo\History\MediaInfoSnapshotCodec;
use App\MediaInfo\History\MediaInfoSnapshotFields;
use App\MediaInfo\Models\MediaInfoRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * Every column a snapshot keeps is a real column of its table, and every one survives the
 * round trip into its model, so no kept field is dropped by a misspelled key.
 */
final class MediaInfoSnapshotFieldsTest extends LibraryMutationDatabaseTest
{
    /** @return iterable<string, array{string, string, list<string>}> */
    public static function sections(): iterable
    {
        yield 'general' => ['general', 'mediainfo_general_tracks', MediaInfoSnapshotFields::GENERAL];
        yield 'video' => ['video', 'mediainfo_video_tracks', MediaInfoSnapshotFields::VIDEO];
        yield 'audio' => ['audio', 'mediainfo_audio_tracks', MediaInfoSnapshotFields::AUDIO];
        yield 'text' => ['text', 'mediainfo_text_tracks', MediaInfoSnapshotFields::TEXT];
        yield 'music' => ['music', 'mediainfo_music_tags', MediaInfoSnapshotFields::MUSIC];
    }

    /** @param list<string> $columns */
    #[DataProvider('sections')]
    public function testEveryKeptColumnExistsInItsTable(string $section, string $table, array $columns): void
    {
        $existing = array_map(
            static fn(array $row): string => RowCast::string($row['name'] ?? null),
            $this->rows("SELECT name FROM pragma_table_info('$table')"),
        );

        self::assertSame([], array_values(array_diff($columns, $existing)), $section . ' keeps a column its table does not have.');
        self::assertSame($columns, array_values(array_unique($columns)), $section . ' lists a column twice.');
    }

    /**
     * A replaced video's subtitle tracks are paired with the new video's from its snapshot, so a
     * person's check of a track follows it through a remux, and the pairing reads the UID, the
     * line count, and the duration.
     */
    public function testTheTextTracksKeepWhatTheTrackPairingReads(): void
    {
        self::assertSame([], array_values(array_diff(['unique_id', 'element_count', 'duration', 'stream_order', 'codec_id'], MediaInfoSnapshotFields::TEXT)));
    }

    /** @param list<string> $columns */
    #[DataProvider('sections')]
    public function testEveryKeptColumnReachesItsModel(string $section, string $table, array $columns): void
    {
        $values = [];
        foreach ($columns as $index => $column) {
            $values[$column] = $this->sampleValue($column, $index);
        }
        $general = $section === 'general' ? $values : ['format' => 'Matroska'];
        $json = MediaInfoSnapshotCodec::encode(
            $general,
            $section === 'video' ? [$values] : [],
            $section === 'audio' ? [$values] : [],
            $section === 'text' ? [$values] : [],
            $section === 'music' ? $values : null,
        );
        self::assertNotNull($json);

        $record = MediaInfoSnapshotCodec::decode($json, 7, $problem);
        self::assertNull($problem);
        self::assertInstanceOf(MediaInfoRecord::class, $record);
        $model = match ($section) {
            'general' => $record->general,
            'video' => $record->videoTracks[0] ?? null,
            'audio' => $record->audioTracks[0] ?? null,
            'text' => $record->textTracks[0] ?? null,
            'music' => $record->music,
            default => null,
        };
        self::assertNotNull($model);
        self::assertSame(7, $model->mediaFileId);

        foreach ($columns as $column) {
            $property = lcfirst(str_replace('_', '', ucwords($column, '_')));
            self::assertTrue(property_exists($model, $property), $section . '.' . $column . ' has no model property ' . $property . '.');
            self::assertNotNull($model->{$property}, $section . '.' . $column . ' did not reach ' . $property . '.');
        }
    }

    public function testUnreadableJsonIsAProblemAndNoRecord(): void
    {
        self::assertNull(MediaInfoSnapshotCodec::decode('not json', 1, $problem));
        self::assertNotNull($problem);
        self::assertNull(MediaInfoSnapshotCodec::decode('{"video":[]}', 1, $problem));
        self::assertNotNull($problem);
    }

    /** A value of the column's stored type: flags are booleans, counts and sizes integers. */
    private function sampleValue(string $column, int $index): int|float|string
    {
        return match (true) {
            in_array($column, ['default', 'forced'], true) => 1,
            in_array($column, ['duration', 'frame_rate', 'delay'], true) => 1.5 + $index,
            preg_match('/(_count|_size|_rate|_order|_id|width|height|bit_depth|channels|_position|_total|_year)$/', $column) === 1
                && !in_array($column, ['codec_id', 'sampling_rate_mode'], true) => 10 + $index,
            default => 'value-' . $index,
        };
    }
}
