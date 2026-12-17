<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\Migration\Steps\V342StartsOfLateEditLists;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V342StartsOfLateEditLists.php
 *
 * 700 1 THE-LENGTH-OF-AN-MP4-WHOSE-EDIT-LIST-STARTS-LATE: V342 gives each stored track that has no
 * delay the start and the length MediaInfo stored as its source's, then takes the start off the
 * file's length and its subtitle tracks' lengths by V341's rule, with the values MediaInfo 24.01
 * gave the lab's MP4 whose edit list starts at 10:00 (2026-12-16). A track with a delay of its own,
 * a source delay that is no number, and stored text that is not JSON keep what they hold, and a
 * second run changes nothing.
 */
final class V342StartsOfLateEditListsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string NOW = '2026-12-17 00:00:00';

    private MainDatabase $main;

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('starts-of-late-edit-lists');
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

    public function testTheStepTakesTheSourceTimesOfTracksThatGiveNoDelay(): void
    {
        $source = static fn(string $delayMs, string $length): array => [
            '{"Source_Delay":"' . $delayMs . '","Source_Delay_Source":"Container","CodecConfigurationBox":"avcC"}',
            '{"Source_Duration":"' . $length . '","Source_StreamSize":"74395"}',
        ];
        // [file, length, [video length, video delay, extra, misc], [audio length, audio delay, extra, misc], text lengths]
        $files = [
            1 => [720.0, [719.995, null, ...$source('600000', '119.995')], [720.0, null, ...$source('599978', '120.021')], [704.0]], // the MP4 at 10:00
            2 => [720.0, [719.995, 0.0, ...$source('600000', '119.995')], [720.0, 0.0, ...$source('599978', '120.021')], []],      // tracks that give a delay
            3 => [1200.083, [1200.0, null, ...$source('83', '1200.0')], [1200.083, null, ...$source('0', '1200.083')], []],       // an MP4 from 0
            4 => [720.0, [719.995, null, '{"Source_Delay":"none"}', null], [720.0, null, '{', '{'], []],                        // no number, no JSON
            5 => [120.021, [119.995, null, null, null], [120.021, null, null, null], []],                                          // no source times
        ];
        foreach ($files as $id => [$length, $video, $audio, $texts]) {
            $this->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ({$id}, '/films/{$id}.mp4', '{$id}.mp4', 'mp4', 1, 1, '" . self::NOW . "')");
            $this->exec("INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size, duration, file_size, overall_bit_rate, created_at, updated_at) VALUES ({$id}, 1, 1, {$length}, 1581251, " . (int) round(1581251 * 8 / $length) . ", '" . self::NOW . "', '" . self::NOW . "')");
            foreach (['mediainfo_video_tracks' => $video, 'mediainfo_audio_tracks' => $audio] as $table => [$trackLength, $delay, $extra, $misc]) {
                $this->exec("INSERT INTO {$table} (media_file_id, duration, delay, extra_json, misc_json) VALUES ({$id}, {$trackLength}, " . self::sql($delay) . ', ' . self::sql($extra) . ', ' . self::sql($misc) . ')');
            }
            foreach ($texts as $text) {
                $this->exec("INSERT INTO mediainfo_text_tracks (media_file_id, duration) VALUES ({$id}, {$text})");
            }
        }
        $step = new V342StartsOfLateEditLists();
        self::assertSame(342, $step->targetVersion());
        self::assertGreaterThanOrEqual(342, SchemaMigrator::SCHEMA_VERSION);
        // [file => [length, text lengths, [video delay, video length, video delay source], [audio delay, audio length]]]
        $expected = [
            1 => [120.022, [104.022], [600.0, 119.995, 'Container'], [599.978, 120.021]],
            2 => [720.0, [], [0.0, 719.995, null], [0.0, 720.0]],
            3 => [1200.083, [], [0.083, 1200.0, 'Container'], [0.0, 1200.083]],
            4 => [720.0, [], [null, 719.995, null], [null, 720.0]],
            5 => [120.021, [], [null, 119.995, null], [null, 120.021]],
        ];

        self::assertTrue($this->apply($step));
        self::assertEqualsWithDelta($expected, $this->times(), 0.0005);

        $bitRates = [];
        $read = $this->db->query('SELECT media_file_id, overall_bit_rate, duration FROM mediainfo_general_tracks');
        self::assertNotFalse($read);
        while (($row = $read->fetchArray(SQLITE3_NUM)) !== false) {
            $bitRates[RowCast::int($row[0])] = [RowCast::nullableInt($row[1]), (int) round(1581251 * 8 / RowCast::float($row[2]))];
        }
        self::assertCount(5, $bitRates);
        foreach ($bitRates as $id => [$stored, $ofTheLength]) {
            self::assertSame($ofTheLength, $stored, 'The bit rate of file ' . $id . ' is its size over the length it keeps.');
        }

        self::assertTrue($this->apply($step), 'A second run changes nothing more.');
        self::assertEqualsWithDelta($expected, $this->times(), 0.0005);
    }

    private static function sql(float|string|null $value): string
    {
        return match (true) {
            $value === null => 'NULL',
            is_float($value) => sprintf('%.6F', $value),
            default => "'" . str_replace("'", "''", $value) . "'",
        };
    }

    /** @return array<int, array{float|null, list<float|null>, array{float|null, float|null, string|null}, array{float|null, float|null}}> */
    private function times(): array
    {
        $rows = [];
        $read = fn(string $sql): array => $this->rows($sql);
        $texts = [];
        foreach ($read('SELECT media_file_id, duration FROM mediainfo_text_tracks ORDER BY media_file_id, rowid') as $row) {
            $texts[RowCast::int($row[0])][] = RowCast::nullableFloat($row[1]);
        }
        $video = [];
        foreach ($read('SELECT media_file_id, delay, duration, delay_source FROM mediainfo_video_tracks') as $row) {
            $video[RowCast::int($row[0])] = [RowCast::nullableFloat($row[1]), RowCast::nullableFloat($row[2]), RowCast::nullableString($row[3])];
        }
        $audio = [];
        foreach ($read('SELECT media_file_id, delay, duration FROM mediainfo_audio_tracks') as $row) {
            $audio[RowCast::int($row[0])] = [RowCast::nullableFloat($row[1]), RowCast::nullableFloat($row[2])];
        }
        foreach ($read('SELECT media_file_id, duration FROM mediainfo_general_tracks ORDER BY media_file_id') as $row) {
            $id = RowCast::int($row[0]);
            $rows[$id] = [RowCast::nullableFloat($row[1]), $texts[$id] ?? [], $video[$id] ?? [null, null, null], $audio[$id] ?? [null, null]];
        }

        return $rows;
    }

    /** @return list<list<mixed>> */
    private function rows(string $sql): array
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $rows[] = $row;
        }

        return $rows;
    }

    private function apply(V342StartsOfLateEditLists $step): bool
    {
        $logger = self::createStub(LoggerInterface::class);

        return $step->apply($this->db, new SchemaDdlOperations($this->main, $logger), $logger)->isSuccess();
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
    }
}
