<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\MainDatabase;
use App\Core\Database\MediaInfoTrackFigures;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\MediaTable\Fields\CalculatedFieldCatalog;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\Web\Models\MediaQueryState;
use App\Web\Query\MediaTableQueryBuilder;
use PHPUnit\Framework\TestCase;

/**
 * A calculated count is empty where the averages are, on a film's season and on a file that was
 * not analyzed, and 0 only where there is something to count.
 *
 * | file | holds |
 * |------|--------------------------------------------------------|
 * | 1 | an episode, analyzed, with a video and an audio track |
 * | 2 | an episode, analyzed, with no track at all |
 * | 3 | an episode that was not analyzed |
 * | 4 | an episode no reader could read |
 * | 5 | a film, analyzed, with a video track |
 */
final class CalculatedCountPresenceTest extends TestCase
{
    private const array SEASON_COUNTS = [
        'calc_volume.file_count'                    => 4,
        'calc_volume.entry_count'                   => 5,
        'calc_volume.missing_entry_count'           => 1,
        'calc_volume.total_file_size'               => 40,
        'calc_volume.distinct_audio_language_count' => 1,
        'calc_volume.distinct_resolution_count'     => 1,
    ];

    /** The per-file counts, with what file 1 holds. */
    private const array TRACK_COUNTS = [
        'calc_general.track_count_total'      => 2,
        'calc_general.language_count_all'     => 1,
        'calc_video.track_count'              => 1,
        'calc_video.hdr_track_count'          => 1,
        'calc_audio.language_count'           => 1,
        'calc_audio.undefined_language_count' => 0,
        'calc_audio.format_count'             => 1,
        'calc_audio.default_count'            => 1,
        'calc_audio.forced_count'             => 0,
        'calc_audio.commentary_count'         => 0,
        'calc_text.language_count'            => 0,
        'calc_text.undefined_language_count'  => 0,
        'calc_text.format_count'              => 0,
        'calc_text.forced_count'              => 0,
        'calc_text.default_count'             => 0,
        'calc_text.sdh_count'                 => 0,
    ];

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        (new CurrentSchema($main, new SchemaDdlOperations($main, self::createStub(LoggerInterface::class))))->create();
        $this->exec("ATTACH DATABASE ':memory:' AS runtime");
        (new RuntimeSchema())->ensure($this->db);
        $this->exec('PRAGMA foreign_keys = OFF');
        $now = "'2026-01-01 00:00:00'";
        $this->exec("INSERT INTO media_titles (id, kind, title, title_path, created_at, updated_at) VALUES (1, 'series', 'S', '/m/S', {$now}, {$now}), (2, 'movie', 'F', '/m/F', {$now}, {$now})");
        $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (1, 1, 1, {$now}, {$now})");
        foreach ([1, 2, 3, 4, 5] as $id) {
            $title = $id === 5 ? 2 : 1;
            $this->exec("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES ({$id}, {$title}, {$now}, {$now})");
            $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ({$id}, {$id}, '/m/{$id}.mkv', '{$id}.mkv', 'mkv', 10, 0, {$now})");
        }
        // Five episodes, of which the fifth has no file.
        foreach ([1, 2, 3, 4, 6] as $number) {
            $this->exec("INSERT INTO media_entries (id, media_title_id, media_volume_id, number, created_at, updated_at) VALUES ({$number}, 1, 1, {$number}, {$now}, {$now})");
        }
        foreach ([1, 2, 3, 4] as $id) {
            $this->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES ({$id}, {$id}, 1, 1, {$now})");
        }
        $counts = ['1, 1, 0, 0, 0, 0', '0, 0, 0, 0, 0, 0', 4 => '1, 0, 0, 0, 0, 0'];
        foreach ($counts as $index => $values) {
            $id = $index + 1;
            $this->exec("INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size, format, video_count, audio_count, text_count, image_count, menu_count, other_count, created_at, updated_at) VALUES ({$id}, 0, 10, 'Matroska', {$values}, {$now}, {$now})");
        }
        $this->exec("INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size, misc_json, created_at, updated_at) VALUES (4, 0, 10, '{\"_ffprobe\":\"unreadable\"}', {$now}, {$now})");
        $this->exec("INSERT INTO mediainfo_video_tracks (media_file_id, stream_order, stream_kind_order, height, hdr_format) VALUES (1, 0, 0, 1080, 'HDR10'), (5, 0, 0, 720, NULL)");
        $this->exec("INSERT INTO mediainfo_audio_tracks (media_file_id, stream_order, stream_kind_order, format, language, language_normalized, \"default\") VALUES (1, 1, 0, 'AAC', 'en', 'EN', 1)");
        $this->exec(MediaInfoTrackFigures::writeSql('1 = 1'));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testACountIsEmptyWhereThereIsNothingToCountIn(): void
    {
        foreach (self::SEASON_COUNTS as $key => $count) {
            self::assertSame([1 => $count, 2 => $count, 3 => $count, 4 => $count, 5 => null], $this->values($key), $key);
        }
        foreach (self::TRACK_COUNTS as $key => $count) {
            $film = in_array($key, ['calc_general.track_count_total', 'calc_video.track_count'], true) ? 1 : 0;
            self::assertSame([1 => $count, 2 => 0, 3 => null, 4 => null, 5 => $film], $this->values($key), $key);
        }
    }

    /** Every calculated count of tracks or of a season is held to the rule, a new one included. */
    public function testEveryCountOfTracksAndOfASeasonIsCovered(): void
    {
        $fields = [];
        foreach (['calc_volume', 'calc_general', 'calc_video', 'calc_audio', 'calc_text'] as $source) {
            foreach (array_keys(CalculatedFieldCatalog::fieldsForSource($source)) as $field) {
                if (str_contains($field, 'count')) {
                    $fields[] = $source . '.' . $field;
                }
            }
        }
        $covered = array_keys(self::SEASON_COUNTS + self::TRACK_COUNTS);
        sort($fields);
        sort($covered);

        self::assertSame($fields, array_values(array_filter($covered, static fn(string $key): bool => str_contains($key, 'count'))));
    }

    /** A comparison with 0 finds the files whose tracks are known to be none, and no other. */
    public function testARuleOnZeroFindsOnlyTheFilesWithSomethingToCountIn(): void
    {
        $rule = static fn(string $source, string $field, string $operator): array => ['source' => $source, 'field' => $field, 'operator' => $operator, 'values' => ['0']];

        self::assertSame([2], $this->ids($rule('calc_video', 'track_count', 'eq')));
        self::assertSame([2, 5], $this->ids($rule('calc_audio', 'default_count', 'lte')));
        self::assertSame([1, 2, 3, 4], $this->ids($rule('calc_volume', 'missing_entry_count', 'gt')));
        self::assertSame([], $this->ids($rule('calc_volume', 'missing_entry_count', 'eq')));
    }

    /** @return array<int, int|null> */
    private function values(string $key): array
    {
        $query = (new MediaTableQueryBuilder())->buildDataQuery(MediaQueryState::forFilterRules([]), [$key]);
        $rowKey = Cast::toString(MediaColumnReferenceCatalog::columns()[$key]['row_key'] ?? '');
        $values = [];
        foreach ($this->rows($query->sql, $query->bindings) as $row) {
            $values[Cast::toInt($row['id'] ?? 0)] = Cast::toIntOrNull($row[$rowKey] ?? null);
        }
        ksort($values);

        return $values;
    }

    /**
     * @param array<string, mixed> $rule
     * @return list<int>
     */
    private function ids(array $rule): array
    {
        $query = (new MediaTableQueryBuilder())->buildAllIdsQuery(MediaQueryState::forFilterRules([$rule]));
        $ids = array_map(static fn(array $row): int => Cast::toInt($row['id'] ?? 0), $this->rows($query->sql, $query->bindings));
        sort($ids);

        return $ids;
    }

    /**
     * @param array<string, array{0: float|int|string|null, 1: int}> $bindings
     * @return list<array<string, mixed>>
     */
    private function rows(string $sql, array $bindings): array
    {
        $result = (new SqliteStatementRunner($this->db, self::createStub(LoggerInterface::class)))->fetchAll($sql, $bindings, 'calculated counts', 'Test');
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg() . "\n" . $sql);
    }
}
