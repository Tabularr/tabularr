<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\Migration\Steps\V346VideoBitrateFigures;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaInfo\VideoBitrate;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V346VideoBitrateFigures.php
 *
 * 735 6 BITRATE-COLUMN-SHOWS-THE-FINDERS-FIGURE: the step stores for every video track the figure
 * and the source {@see VideoBitrate} gives the same rows, over the shapes MediaInfo 24.01 gave the
 * files of item 5 on lab guest 1433 and the shapes the rule tells apart, so a library migrated by the
 * step and one read since hold the same figures. A second run changes nothing.
 */
final class V346VideoBitrateFiguresTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string NOW = '2026-12-17 00:00:00';

    private MainDatabase $main;

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('video-bitrate-figures');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);
        $logger = self::createStub(LoggerInterface::class);
        $this->main = new MainDatabase(new SystemMonotonicClock(), $config, $logger);
        $this->db = $this->main->getDb();
        (new CurrentSchema($this->main, new SchemaDdlOperations($this->main, $logger)))->create();
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testTheStepStoresTheFigureTheRuleGivesEachTrack(): void
    {
        $mkvmerge = "mkvmerge v82.0 (''I''''m The President'') 64-bit";
        // [general, [videos], [audios]], each a column list.
        $files = [
            1 => [['format' => "'Matroska'", 'encoded_application' => "'{$mkvmerge}'", 'overall_bit_rate' => 3_507_899], [['bit_rate' => 3_071_294, 'stream_size' => 23_057_744, 'width' => 1920, 'height' => 1080]], [['format' => "'AC-3'", 'bit_rate_mode' => "'CBR'", 'bit_rate' => 448_000, 'stream_size' => 3_363_584]]],
            2 => [['format' => "'Matroska'", 'encoded_application' => "'Lavf60.16.100'", 'overall_bit_rate' => 2_117_488], [['bit_rate' => 3_071_294, 'stream_size' => 23_057_744, 'width' => 1920, 'height' => 1080]], [['format' => "'AAC'", 'bit_rate' => 448_000, 'stream_size' => 3_363_584]]],
            3 => [['format' => "'Matroska'", 'encoded_application' => "'Lavf60.16.100'", 'overall_bit_rate' => 2_627_991], [['bit_rate' => 3_071_294, 'stream_size' => 23_057_744, 'width' => 1920, 'height' => 1080]], [['format' => "'AC-3'", 'bit_rate_mode' => "' cbr '", 'bit_rate' => 640_000, 'stream_size' => 3_363_584]]],
            4 => [['format' => "'Matroska'", 'encoded_application' => "'Lavf60.16.100'", 'overall_bit_rate' => 2_117_409], [['bit_rate_nominal' => 2_000_000, 'width' => 1920, 'height' => 1080]], [['format' => "'AAC'"]]],
            5 => [['format' => "'MPEG-4'", 'overall_bit_rate' => 16_240_000], [['bit_rate' => 4_000_000, 'width' => 1920, 'height' => 1080]], [['format' => "'AAC'", 'bit_rate' => 128_000]]],
            6 => [['format' => "'Matroska'", 'encoded_application' => "'HandBrake 1.7.2'"], [['stream_size' => 25_000_000, 'duration' => 100.0, 'width' => 1280, 'height' => 720]], []],
            7 => [['overall_bit_rate' => 9_000_000], [['bit_rate' => 7_000_000, 'width' => 1920, 'height' => 1080, 'stream_order' => 0], ['width' => 1920, 'height' => 1080, 'stream_order' => 1]], [['bit_rate' => 640_000]]],
            8 => [['overall_bit_rate' => 4_200_000], [['format' => "'JPEG'", 'frame_count' => 1, 'width' => 600, 'height' => 900, 'stream_order' => 0], ['format' => "'AVC'", 'bit_rate' => 4_000_000, 'width' => 1920, 'height' => 1080, 'stream_order' => 1]], [['bit_rate' => 128_000]]],
            9 => [null, [['bit_rate' => 5_000_000, 'width' => 1920, 'height' => 1080], ['width' => 1920, 'height' => 1080]], []],
            10 => [['format' => "' matroska '", 'overall_bit_rate' => 3_000_000], [['bit_rate' => 9_000_000, 'width' => 1920, 'height' => 1080]], [['bit_rate' => 128_000, 'stream_size' => 1]]],
            11 => [['format' => "'Matroska'", 'encoded_application' => "' MKVMERGE v1 '", 'overall_bit_rate' => 3_000_000], [['bit_rate' => 2_950_000, 'stream_size' => 1, 'width' => 1920, 'height' => 1080]], [['bit_rate' => 128_000]]],
            12 => [['format' => "'Matroska'", 'encoded_application' => "'Lavf59.16.100'", 'overall_bit_rate' => 100_000], [['bit_rate' => 3_000_000, 'stream_size' => 1, 'width' => 1920, 'height' => 1080]], [['format' => "'AC-3'", 'bit_rate_mode' => "'CBR'", 'bit_rate' => 640_000]]],
        ];
        foreach ($files as $id => [$general, $videos, $audios]) {
            $this->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ({$id}, '/films/{$id}.mkv', '{$id}.mkv', 'mkv', 1, 1, '" . self::NOW . "')");
            if ($general !== null) {
                $this->insert('mediainfo_general_tracks', ['media_file_id' => $id, 'source_mtime' => 1, 'source_size' => 1, 'created_at' => "'" . self::NOW . "'", 'updated_at' => "'" . self::NOW . "'", ...$general]);
            }
            foreach ($videos as $video) {
                $this->insert('mediainfo_video_tracks', ['media_file_id' => $id, ...$video]);
            }
            foreach ($audios as $audio) {
                $this->insert('mediainfo_audio_tracks', ['media_file_id' => $id, ...$audio]);
            }
        }
        $step = new V346VideoBitrateFigures();
        self::assertSame(346, $step->targetVersion());
        self::assertGreaterThanOrEqual(346, SchemaMigrator::SCHEMA_VERSION);

        self::assertTrue($this->apply($step));
        $stored = $this->stored();
        self::assertSame($this->expected(), $stored);
        self::assertSame([3_071_294, null], $stored[1][0], 'mkvmerge wrote its own tags, so the track keeps its figure');
        self::assertSame([2_117_488, 'file_copied'], $stored[2][0], 'the copied AAC figure is unknown, so the audio counts as video');
        self::assertSame([1_987_991, 'file_copied'], $stored[3][0], 'the AC-3 headers give its own constant bitrate');
        self::assertSame([16_112_000, 'file_far'], $stored[5][0]);

        self::assertTrue($this->apply($step), 'A second run fills the same values.');
        self::assertSame($stored, $this->stored());
    }

    /**
     * The figure and the source {@see VideoBitrate} gives each stored video track, read through the
     * models as a stored MediaInfo read is.
     *
     * @return array<int, list<array{int|null, string|null}>>
     */
    private function expected(): array
    {
        $expected = [];
        foreach (array_keys($this->stored()) as $fileId) {
            $general = $this->rows('mediainfo_general_tracks', $fileId);
            $record = new MediaInfoRecord(
                general: $general === [] ? null : MediaInfoGeneral::fromRow($general[0])->getValue(),
                videoTracks: array_map(static fn(array $row): MediaInfoVideo => MediaInfoVideo::fromRow($row)->getValue(), $this->rows('mediainfo_video_tracks', $fileId)),
                audioTracks: array_map(static fn(array $row): MediaInfoAudio => MediaInfoAudio::fromRow($row)->getValue(), $this->rows('mediainfo_audio_tracks', $fileId)),
            );
            foreach ($record->videoTracks as $video) {
                $figure = VideoBitrate::of($video, $record);
                $expected[$fileId][] = [$figure->stored(), $figure->source?->value];
            }
        }

        return $expected;
    }

    /** @return array<int, list<array{int|null, string|null}>> */
    private function stored(): array
    {
        $result = $this->db->query('SELECT media_file_id, bit_rate_figure, bit_rate_figure_source FROM mediainfo_video_tracks ORDER BY media_file_id, id');
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $rows[RowCast::int($row[0])][] = [RowCast::nullableInt($row[1]), RowCast::nullableString($row[2])];
        }

        return $rows;
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $table, int $fileId): array
    {
        $result = $this->db->query("SELECT * FROM {$table} WHERE media_file_id = {$fileId} ORDER BY id");
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = $row;
        }

        return $rows;
    }

    /** @param array<string, int|float|string> $columns each value as SQL */
    private function insert(string $table, array $columns): void
    {
        $this->exec(sprintf('INSERT INTO %s (%s) VALUES (%s)', $table, implode(', ', array_keys($columns)), implode(', ', array_map(static fn(int|float|string $value): string => (string) $value, $columns))));
    }

    private function apply(V346VideoBitrateFigures $step): bool
    {
        $logger = self::createStub(LoggerInterface::class);

        return $step->apply($this->db, new SchemaDdlOperations($this->main, $logger), $logger)->isSuccess();
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
    }
}
