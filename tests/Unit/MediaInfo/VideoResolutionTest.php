<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo;

use App\Core\Utils\Cast;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaInfo\VideoResolution;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SQLite3;

/**
 * The resolution label of every size, from the sizes the live library holds most and the shapes a
 * person expects by name, and the SQL form proved equal to the PHP form over a grid of sizes.
 */
final class VideoResolutionTest extends TestCase
{
    /** @return iterable<string, array{?int, ?int, ?float, string}> */
    public static function sizes(): iterable
    {
        // The standard sizes are their own labels.
        yield '7680x4320' => [7680, 4320, 23.976, '8K'];
        yield '5120x2880' => [5120, 2880, 23.976, '5K'];
        yield '3840x2160' => [3840, 2160, 23.976, '4K'];
        yield '4096x2160 cinema 4K' => [4096, 2160, 24.0, '4K'];
        yield '2560x1440' => [2560, 1440, 23.976, '1440p'];
        yield '1920x1080' => [1920, 1080, 23.976, '1080p'];
        yield '1600x900' => [1600, 900, 23.976, '900p'];
        yield '1280x720' => [1280, 720, 23.976, '720p'];
        yield '1024x576' => [1024, 576, 25.0, '576p'];
        yield '960x540' => [960, 540, 29.97, '540p'];
        yield '854x480' => [854, 480, 29.97, '480p'];
        yield '640x360' => [640, 360, 29.97, '360p'];
        yield '426x240' => [426, 240, 29.97, '240p'];
        yield '256x144' => [256, 144, 29.97, '144p'];

        // Crops keep the label of the frame they were cut from, by the side that was not cut.
        yield 'scope crop 1920x804' => [1920, 804, 23.976, '1080p'];
        yield 'scope crop 3840x1600' => [3840, 1600, 23.976, '4K'];
        yield 'scope crop 1280x536' => [1280, 536, 23.976, '720p'];
        yield 'pillarboxed 1440x1080' => [1440, 1080, 23.976, '1080p'];
        yield 'pillarboxed 960x720' => [960, 720, 23.976, '720p'];
        yield 'slight crop 1916x1076' => [1916, 1076, 23.976, '1080p'];
        yield 'slight crop 1912x1072' => [1912, 1072, 25.0, '1080p'];
        yield 'mod-16 1920x1088' => [1920, 1088, 23.976, '1080p'];
        yield 'cropped 4:3 1426x1066' => [1426, 1066, 29.97, '1080p'];
        yield 'portrait 1080x1920' => [1080, 1920, 30.0, '1080p'];

        // The DVD sizes, stored as they came off the disc or scaled to square pixels.
        yield 'NTSC DVD 720x480' => [720, 480, 29.97, '480p'];
        yield 'PAL DVD 720x576' => [720, 576, 25.0, '576p'];
        yield 'PAL DVD 720x576 at an NTSC rate' => [720, 576, 29.97, '576p'];
        yield 'PAL DVD 704x576' => [704, 576, 25.0, '576p'];
        yield 'PAL square 768x576' => [768, 576, 25.0, '576p'];
        yield 'NTSC square 640x480' => [640, 480, 25.0, '480p'];
        yield 'Angel Links 720x540' => [720, 540, 29.97, '480p'];
        yield 'Argento Soma 704x528' => [704, 528, 23.976, '480p'];
        yield '720x540 at 25 fps is PAL' => [720, 540, 25.0, '576p'];
        yield '720x540 at 50 fps is PAL' => [720, 540, 50.0, '576p'];
        yield '720x540 with no frame rate' => [720, 540, null, '480p'];
        yield '720x544 NTSC' => [720, 544, 23.976, '480p'];
        yield '720x544 PAL' => [720, 544, 25.0, '576p'];
        yield '716x536 PAL' => [716, 536, 25.0, '576p'];
        yield '692x552 PAL' => [692, 552, 25.0, '576p'];
        yield '720x592' => [720, 592, 25.0, '576p'];
        yield '682x478' => [682, 478, 29.97, '480p'];
        yield '576x432' => [576, 432, 23.976, '480p'];
        yield '720x416' => [720, 416, 25.0, '480p'];

        // Web sizes between the standard ones go to the nearest.
        yield '800x450' => [800, 450, 29.97, '480p'];
        yield '896x504' => [896, 504, 23.976, '480p'];
        yield '624x352' => [624, 352, 29.97, '360p'];
        yield '1440x810' => [1440, 810, 23.976, '900p'];

        // Beyond and below the tiers.
        yield 'above 8K' => [8192, 4608, 30.0, '8K'];
        yield 'the old 4224x2376 gap' => [4224, 2376, 30.0, '4K'];
        yield '5K by the nearest lines' => [4480, 2520, 30.0, '5K'];
        yield 'a thumbnail' => [160, 90, 30.0, 'SD'];

        // One side alone still has a label.
        yield 'height alone' => [null, 1080, null, '1080p'];
        yield 'width alone' => [1920, null, null, '1080p'];
        yield 'zero width' => [0, 720, null, '720p'];
    }

    #[DataProvider('sizes')]
    public function testEachSizeHasTheLabelAPersonExpects(?int $width, ?int $height, ?float $frameRate, string $label): void
    {
        self::assertSame($label, VideoResolution::label($width, $height, $frameRate));
    }

    public function testAPictureWithNoSizeHasNoLabel(): void
    {
        self::assertNull(VideoResolution::label(null, null, 25.0));
        self::assertNull(VideoResolution::label(0, 0, 25.0));
        self::assertNull(VideoResolution::label(-1, null, null));
    }

    /** Every label the authority gives is one the filters offer, and every label but the catch-all has a name tag. */
    public function testEveryLabelIsListedAndHasANameTag(): void
    {
        $given = [];
        foreach (self::sizes() as [$width, $height, $frameRate]) {
            $given[] = VideoResolution::label($width, $height, $frameRate);
        }
        self::assertSame([], array_values(array_diff(array_unique($given), VideoResolution::LABELS)));
        self::assertSame('2160p', VideoResolution::nameTag('4K'));
        self::assertSame('4320p', VideoResolution::nameTag('8K'));
        self::assertSame('2880p', VideoResolution::nameTag('5K'));
        self::assertSame('1080p', VideoResolution::nameTag('1080p'));
        self::assertSame('540p', VideoResolution::nameTag('540p'));
        self::assertNull(VideoResolution::nameTag('SD'));
        self::assertNull(VideoResolution::nameTag('1081p'));
    }

    /**
     * The SQL form gives every size the label the PHP form gives it: each width from 0 to 8000 by
     * 8 with each height from 0 to 4400 by 8, at a PAL, an NTSC, and no frame rate, and the sizes
     * either side of every boundary.
     */
    public function testTheSqlFormGivesThePhpFormsLabelOverAGridOfSizes(): void
    {
        $db = new SQLite3(':memory:');
        $db->exec('CREATE TABLE t (w INTEGER, h INTEGER, fps REAL)');
        $db->exec('BEGIN');
        $insert = $db->prepare('INSERT INTO t (w, h, fps) VALUES (:w, :h, :fps)');
        self::assertNotFalse($insert);
        $sizes = [];
        foreach ([null, 0, ...range(8, 8000, 8)] as $width) {
            foreach ([null, 0, ...range(8, 4400, 8)] as $height) {
                $sizes[] = [$width, $height];
            }
        }
        foreach (VideoResolution::boundaryLines() as $lines) {
            foreach ([$lines - 1, $lines, $lines + 1] as $near) {
                $sizes[] = [intdiv($near * 16, 9), $near];
                $sizes[] = [720, $near];
                $sizes[] = [$near, null];
                $sizes[] = [null, $near];
            }
        }
        foreach ($sizes as [$width, $height]) {
            foreach ([25.0, 29.97, 50.0, null] as $fps) {
                $insert->bindValue(':w', $width, $width === null ? SQLITE3_NULL : SQLITE3_INTEGER);
                $insert->bindValue(':h', $height, $height === null ? SQLITE3_NULL : SQLITE3_INTEGER);
                $insert->bindValue(':fps', $fps, $fps === null ? SQLITE3_NULL : SQLITE3_FLOAT);
                $insert->execute();
                $insert->reset();
            }
        }
        $db->exec('COMMIT');

        $rows = $db->query('SELECT w, h, fps, ' . VideoResolution::labelSql('w', 'h', 'fps') . ' AS label FROM t');
        self::assertNotFalse($rows);
        $checked = 0;
        $wrong = [];
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $width = $row['w'] === null ? null : Cast::toInt($row['w']);
            $height = $row['h'] === null ? null : Cast::toInt($row['h']);
            $fps = Cast::toFloatOrNull($row['fps']);
            $php = VideoResolution::label($width, $height, $fps);
            if ($php !== $row['label']) {
                $wrong[] = sprintf('%sx%s at %s: PHP %s, SQL %s', $width ?? 'null', $height ?? 'null', $fps ?? 'null', $php ?? 'null', Cast::toStringOrNull($row['label']) ?? 'null');
            }
            $checked++;
        }
        self::assertGreaterThan(2_000_000, $checked);
        self::assertSame([], array_slice($wrong, 0, 20));
    }

    /** A cover image stored as a video track is never the picture whose resolution a file has. */
    public function testARecordsLabelIsItsMainVideoStreamsNeverItsCoverImage(): void
    {
        $record = new MediaInfoRecord(videoTracks: [
            new MediaInfoVideo(streamOrder: 0, format: 'HEVC', width: 1920, height: 1080, frameRate: 23.976),
            new MediaInfoVideo(streamOrder: 1, format: 'PNG', width: 3840, height: 2160),
        ]);
        self::assertSame('1080p', VideoResolution::ofRecord($record));

        $mimeCover = new MediaInfoRecord(videoTracks: [
            new MediaInfoVideo(streamOrder: 0, format: 'HEVC', width: 3840, height: 2160, extra: ['FILENAME' => 'cover.png', 'MIMETYPE' => 'image/png']),
            new MediaInfoVideo(streamOrder: 1, format: 'HEVC', width: 720, height: 540, frameRate: 29.97),
        ]);
        self::assertSame('480p', VideoResolution::ofRecord($mimeCover));

        self::assertNull(VideoResolution::ofRecord(new MediaInfoRecord()));
        self::assertNull(VideoResolution::ofRecord(new MediaInfoRecord(videoTracks: [new MediaInfoVideo(format: 'MJPEG', width: 600, height: 800, frameCount: 1)])));
    }

    /**
     * The SQL form gives the PHP form's label for the sizes the grid leaves out: odd widths and
     * heights, each size turned on its side as a rotated frame is stored, one side missing or zero,
     * negative sides, sides far past any picture up to the largest whole number, and frame rates
     * either side of the rounding that tells PAL from NTSC.
     */
    public function testTheSqlFormGivesThePhpFormsLabelForOddHugeAndOneSidedSizes(): void
    {
        $sizes = [];
        mt_srand(480);
        for ($i = 0; $i < 20_000; $i++) {
            $width = 2 * mt_rand(0, 4500) + 1;
            $height = 2 * mt_rand(0, 2500) + 1;
            $sizes[] = [$width, $height];
            $sizes[] = [$height, $width];
        }
        foreach ([100_000, 1 << 31, 1 << 40, 1 << 59, PHP_INT_MAX] as $huge) {
            foreach ([[$huge, 1080], [1080, $huge], [$huge, 0], [0, $huge], [$huge, null], [-5, $huge], [$huge, $huge]] as $size) {
                $sizes[] = $size;
            }
        }
        foreach ([[-1, -1], [-1920, 1080], [1920, -1080], [0, 0], [null, 0], [1, 1], [1, null]] as $size) {
            $sizes[] = $size;
        }

        $db = new SQLite3(':memory:');
        $db->exec('CREATE TABLE t (w INTEGER, h INTEGER, fps REAL)');
        $db->exec('BEGIN');
        $insert = $db->prepare('INSERT INTO t (w, h, fps) VALUES (:w, :h, :fps)');
        self::assertNotFalse($insert);
        foreach ($sizes as [$width, $height]) {
            foreach ([null, 24.5, 24.499999, 25.0, 49.5, 50.4999, 50.5, 29.97] as $fps) {
                $insert->bindValue(':w', $width, $width === null ? SQLITE3_NULL : SQLITE3_INTEGER);
                $insert->bindValue(':h', $height, $height === null ? SQLITE3_NULL : SQLITE3_INTEGER);
                $insert->bindValue(':fps', $fps, $fps === null ? SQLITE3_NULL : SQLITE3_FLOAT);
                $insert->execute();
                $insert->reset();
            }
        }
        $db->exec('COMMIT');

        $rows = $db->query('SELECT w, h, fps, ' . VideoResolution::labelSql('w', 'h', 'fps') . ' AS label FROM t');
        self::assertNotFalse($rows);
        $wrong = [];
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $width = $row['w'] === null ? null : Cast::toInt($row['w']);
            $height = $row['h'] === null ? null : Cast::toInt($row['h']);
            $fps = Cast::toFloatOrNull($row['fps']);
            try {
                $php = VideoResolution::label($width, $height, $fps);
            } catch (\Throwable $error) {
                $php = $error::class;
            }
            if ($php !== $row['label']) {
                $wrong[] = sprintf('%sx%s at %s: PHP %s, SQL %s', $width ?? 'null', $height ?? 'null', $fps ?? 'null', $php ?? 'null', Cast::toStringOrNull($row['label']) ?? 'null');
            }
        }
        self::assertSame([], array_slice($wrong, 0, 20));
        self::assertSame('8K', VideoResolution::label(PHP_INT_MAX, PHP_INT_MAX));
    }
}
