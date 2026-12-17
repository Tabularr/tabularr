<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V341LengthsOnThePlayersClock;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V341LengthsOnThePlayersClock.php
 *
 * 694 3 THE-LENGTH-OF-AN-MKV-WHOSE-CLOCK-STARTS-LATE: V341 takes the start off the stored length
 * and subtitle lengths of a file whose length counts from 0 of a clock that starts far from 0, as
 * a MediaInfo read does since, with the lengths MediaInfo gave the lab's films (2026-12-16). The
 * same film made by mkvmerge, a film whose clock starts at 0.4 seconds, and a film whose tracks
 * give no start keep their lengths, and a second run changes nothing.
 */
final class V341LengthsOnThePlayersClockTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string NOW = '2026-12-16 00:00:00';

    private MainDatabase $main;

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('lengths-on-the-players-clock');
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

    public function testTheStepTakesTheStartOffOnlyTheLengthsThatCountFromZero(): void
    {
        // [file, length, [video length, video delay], [audio length, audio delay], text lengths]
        $files = [
            1 => [720.0, [119.995, 600.0], [120.021, 599.979], [704.0]],    // ffmpeg's MKV at 10:00
            2 => [120.021, [119.995, 600.021], [120.021, 600.0], [101.0]],  // mkvmerge's MKV at 10:00
            3 => [120.421, [119.995, 0.421], [120.021, 0.4], [104.421]],    // a clock at 0.4 s
            4 => [720.0, [719.995, null], [720.0, null], []],                // an MP4 MediaInfo gives no start
            5 => [7200.0, [6599.0, 600.0], [6600.0, 600.0], [0.3, 7190.0]], // a short subtitle track
        ];
        foreach ($files as $id => [$length, [$videoLength, $videoDelay], [$audioLength, $audioDelay], $texts]) {
            $this->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ({$id}, '/films/{$id}.mkv', '{$id}.mkv', 'mkv', 1, 1, '" . self::NOW . "')");
            $this->exec("INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size, duration, file_size, overall_bit_rate, created_at, updated_at) VALUES ({$id}, 1, 1, {$length}, 1580088, " . (int) round(1580088 * 8 / $length) . ", '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec("INSERT INTO mediainfo_video_tracks (media_file_id, duration, delay) VALUES ({$id}, {$videoLength}, " . ($videoDelay ?? 'NULL') . ')');
            $this->exec("INSERT INTO mediainfo_audio_tracks (media_file_id, duration, delay) VALUES ({$id}, {$audioLength}, " . ($audioDelay ?? 'NULL') . ')');
            foreach ($texts as $text) {
                $this->exec("INSERT INTO mediainfo_text_tracks (media_file_id, duration) VALUES ({$id}, {$text})");
            }
        }
        $step = new V341LengthsOnThePlayersClock();
        self::assertSame(341, $step->targetVersion());
        $expected = [
            1 => [120.021, [104.021]],
            2 => [120.021, [101.0]],
            3 => [120.421, [104.421]],
            4 => [720.0, []],
            5 => [6600.0, [0.3, 6590.0]],
        ];

        self::assertTrue($this->apply($step));
        self::assertEqualsWithDelta($expected, $this->lengths(), 0.0005);

        $bitRates = [];
        $read = $this->db->query('SELECT media_file_id, overall_bit_rate, duration FROM mediainfo_general_tracks');
        self::assertNotFalse($read);
        while (($row = $read->fetchArray(SQLITE3_NUM)) !== false) {
            $bitRates[RowCast::int($row[0])] = [RowCast::nullableInt($row[1]), (int) round(1580088 * 8 / RowCast::float($row[2]))];
        }
        self::assertCount(5, $bitRates);
        foreach ($bitRates as $id => [$stored, $ofTheLength]) {
            self::assertSame($ofTheLength, $stored, 'The bit rate of file ' . $id . ' is its size over the length it keeps.');
        }

        self::assertTrue($this->apply($step), 'A second run changes nothing more.');
        self::assertEqualsWithDelta($expected, $this->lengths(), 0.0005);
    }

    /** @return array<int, array{float|null, list<float|null>}> */
    private function lengths(): array
    {
        $texts = [];
        $text = $this->db->query('SELECT media_file_id, duration FROM mediainfo_text_tracks ORDER BY media_file_id, rowid');
        self::assertNotFalse($text);
        while (($row = $text->fetchArray(SQLITE3_NUM)) !== false) {
            $texts[RowCast::int($row[0])][] = RowCast::nullableFloat($row[1]);
        }
        $lengths = [];
        $general = $this->db->query('SELECT media_file_id, duration FROM mediainfo_general_tracks ORDER BY media_file_id');
        self::assertNotFalse($general);
        while (($row = $general->fetchArray(SQLITE3_NUM)) !== false) {
            $lengths[RowCast::int($row[0])] = [RowCast::nullableFloat($row[1]), $texts[RowCast::int($row[0])] ?? []];
        }

        return $lengths;
    }

    private function apply(V341LengthsOnThePlayersClock $step): bool
    {
        $logger = self::createStub(LoggerInterface::class);

        return $step->apply($this->db, new SchemaDdlOperations($this->main, $logger), $logger)->isSuccess();
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
    }
}
