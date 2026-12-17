<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\Migration\Steps\V344FramesOfLateEditLists;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V344FramesOfLateEditLists.php
 *
 * 701 3 MP4-FRAME-COUNT-OF-ITS-OWN-LENGTH: V344 gives a stored video track whose start came from
 * MediaInfo's source delay the frames of its own length at its frame rate, and the file the same
 * count where it held the video's old one, with the values MediaInfo 24.01 gave the lab's MP4 whose
 * edit list starts at 10:00 and a variable frame rate copy of it (2026-12-17). A track with a delay
 * of its own, a track with no source length, and stored text that is not JSON keep what they hold,
 * and a second run changes nothing.
 */
final class V344FramesOfLateEditListsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string NOW = '2026-12-17 00:00:00';

    private MainDatabase $main;

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('frames-of-late-edit-lists');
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

    public function testTheStepCountsTheFramesOfTheVideosOwnLength(): void
    {
        $extra = static fn(string $delayMs): string => '{"Source_Delay":"' . $delayMs . '","Source_Delay_Source":"Container"}';
        $misc = static fn(string $length): string => '{"Source_Duration":"' . $length . '"}';
        // [file frames, [video delay, frame rate, frames, extra, misc]]
        $files = [
            1 => [17263, [600.0, 23.976, 17263, $extra('600000'), $misc('119.995')]],   // the MP4 at 10:00
            2 => [2400, [600.0, 20.0, 2400, $extra('600000'), $misc('120.000')]],       // variable frame rate, already right
            3 => [17263, [0.0, 23.976, 17263, $extra('600000'), $misc('119.995')]],     // a delay of its own
            4 => [17263, [600.0, 23.976, 17263, $extra('600000'), null]],                // no source length
            5 => [17263, [600.0, 23.976, 17263, '{', '{']],                              // no JSON
            6 => [null, [600.0, 23.976, 17263, $extra('600000'), $misc('119.995')]],     // the file named no frames
        ];
        foreach ($files as $id => [$fileFrames, [$delay, $rate, $frames, $extraJson, $miscJson]]) {
            $this->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ({$id}, '/films/{$id}.mp4', '{$id}.mp4', 'mp4', 1, 1, '" . self::NOW . "')");
            $this->exec("INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size, duration, frame_count, created_at, updated_at) VALUES ({$id}, 1, 1, 120.0, " . self::sql($fileFrames) . ", '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec("INSERT INTO mediainfo_video_tracks (media_file_id, duration, delay, frame_rate, frame_count, extra_json, misc_json) VALUES ({$id}, 119.995, {$delay}, {$rate}, {$frames}, " . self::sql($extraJson) . ', ' . self::sql($miscJson) . ')');
        }
        $step = new V344FramesOfLateEditLists();
        self::assertSame(344, $step->targetVersion());
        self::assertGreaterThanOrEqual(344, SchemaMigrator::SCHEMA_VERSION);
        // [file => [file frames, video frames]]
        $expected = [1 => [2877, 2877], 2 => [2400, 2400], 3 => [17263, 17263], 4 => [17263, 17263], 5 => [17263, 17263], 6 => [null, 2877]];

        self::assertTrue($this->apply($step));
        self::assertSame($expected, $this->frames());

        self::assertTrue($this->apply($step), 'A second run changes nothing more.');
        self::assertSame($expected, $this->frames());
    }

    /**
     * A variable frame rate track holds the frames MediaInfo counted in it, because MediaInfo counts
     * them from the track itself, 2,400 of 2,400 in the lab's copy, and its frame rate is that count
     * over the track's own length rounded to three decimals. Two hours of 172,805 frames read 24.001
     * frames a second, whose product with 7,200 s is 172,807, so the step leaves such a track and its
     * file as they are.
     */
    public function testAVariableFrameRateTrackKeepsTheFramesMediaInfoCounted(): void
    {
        $this->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (7, '/films/7.mp4', '7.mp4', 'mp4', 1, 1, '" . self::NOW . "')");
        $this->exec("INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size, duration, frame_count, created_at, updated_at) VALUES (7, 1, 1, 7800.0, 172805, '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO mediainfo_video_tracks (media_file_id, duration, delay, frame_rate, frame_rate_mode, frame_count, extra_json, misc_json) VALUES (7, 7800.0, 600.0, 24.001, 'VFR', 172805, '{\"Source_Delay\":\"600000\"}', '{\"Source_Duration\":\"7200.000\"}')");

        self::assertTrue($this->apply(new V344FramesOfLateEditLists()));
        self::assertSame([7 => [172805, 172805]], $this->frames());
    }

    private static function sql(int|string|null $value): string
    {
        return match (true) {
            $value === null => 'NULL',
            is_int($value) => (string) $value,
            default => "'" . str_replace("'", "''", $value) . "'",
        };
    }

    /** @return array<int, array{int|null, int|null}> */
    private function frames(): array
    {
        $result = $this->db->query('SELECT g.media_file_id, g.frame_count, v.frame_count FROM mediainfo_general_tracks g JOIN mediainfo_video_tracks v ON v.media_file_id = g.media_file_id ORDER BY g.media_file_id');
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $rows[RowCast::int($row[0])] = [RowCast::nullableInt($row[1]), RowCast::nullableInt($row[2])];
        }

        return $rows;
    }

    private function apply(V344FramesOfLateEditLists $step): bool
    {
        $logger = self::createStub(LoggerInterface::class);

        return $step->apply($this->db, new SchemaDdlOperations($this->main, $logger), $logger)->isSuccess();
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
    }
}
