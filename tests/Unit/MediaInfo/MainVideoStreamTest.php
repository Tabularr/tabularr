<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo;

use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\MediaInfo\MainVideoStream;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaInfo\VideoResolution;
use PHPUnit\Framework\TestCase;
use SQLite3;

/**
 * A still-image track is a cover image only when it is an attached picture, holds a single frame,
 * or sits beside a video track of more frames, so a file whose only video is Motion JPEG is read as
 * video, in the PHP and the SQL form alike.
 */
final class MainVideoStreamTest extends TestCase
{
    /** An old camera AVI whose only video is Motion JPEG has that video and its resolution. */
    public function testAFileWhoseOnlyVideoIsMotionJpegIsReadAsVideo(): void
    {
        $camera = new MediaInfoRecord(videoTracks: [new MediaInfoVideo(streamOrder: 0, format: 'MJPEG', width: 640, height: 480, frameRate: 30.0, frameCount: 9_000)]);

        self::assertSame(640, MainVideoStream::of($camera)?->width);
        self::assertSame('480p', VideoResolution::ofRecord($camera));
    }

    /** A still image of one frame, or one beside a video of more frames, stays a cover image. */
    public function testAStillImageOfOneFrameOrBesideALongerVideoIsACover(): void
    {
        $single = new MediaInfoVideo(streamOrder: 0, format: 'JPEG', width: 600, height: 800, frameCount: 1);
        self::assertNull(MainVideoStream::of(new MediaInfoRecord(videoTracks: [$single])));

        $cover = new MediaInfoVideo(streamOrder: 0, format: 'MJPEG', width: 3840, height: 2160, frameCount: 2);
        $video = new MediaInfoVideo(streamOrder: 1, format: 'AVC', width: 1280, height: 720, frameCount: 30_000);
        self::assertSame('720p', VideoResolution::ofRecord(new MediaInfoRecord(videoTracks: [$cover, $video])));

        $attached = new MediaInfoVideo(streamOrder: 0, format: 'MJPEG', width: 3840, height: 2160, frameCount: 90_000, extra: ['MIMETYPE' => 'image/jpeg']);
        self::assertNull(MainVideoStream::of(new MediaInfoRecord(videoTracks: [$attached])));
    }

    /**
     * A still image beside a track in a video format is a cover image when MediaInfo reported no
     * frame count for either, because a video codec's track is the picture a person watches.
     */
    public function testAStillImageBesideAVideoCodecIsACoverWithoutFrameCounts(): void
    {
        $video = new MediaInfoVideo(streamOrder: 0, format: 'HEVC', width: 1440, height: 1080);
        $poster = new MediaInfoVideo(streamOrder: 1, format: 'PNG', width: 600, height: 900);

        self::assertTrue(MainVideoStream::isCoverImage($poster, [$video, $poster]));
        self::assertFalse(MainVideoStream::isCoverImage($video, [$video, $poster]));
    }

    /**
     * The SQL form finds the same cover images as the PHP form in every file of up to three video
     * tracks drawn from motion and still formats, frame counts of none, one, a few, and many, and
     * attached pictures.
     */
    public function testTheSqlFormFindsThePhpFormsCoverImages(): void
    {
        $db = new SQLite3(':memory:');
        $db->exec('CREATE TABLE mediainfo_video_tracks (id INTEGER PRIMARY KEY, media_file_id INTEGER, format TEXT, frame_count INTEGER, extra_json TEXT)');
        $insert = $db->prepare('INSERT INTO mediainfo_video_tracks (id, media_file_id, format, frame_count, extra_json) VALUES (:id, :file, :format, :frames, :extra)');
        self::assertNotFalse($insert);
        $formats = ['HEVC', 'MJPEG', 'V_MJPEG', ' png ', null];
        $counts = [null, 0, 1, 2, 9_000];
        $files = [];
        $id = 0;
        mt_srand(480);
        $db->exec('BEGIN');
        for ($file = 1; $file <= 4_000; $file++) {
            $tracks = [];
            for ($n = mt_rand(1, 3); $n > 0; $n--) {
                $format = $formats[mt_rand(0, 4)];
                $frames = $counts[mt_rand(0, 4)];
                $extra = mt_rand(0, 5) === 0 ? ['MIMETYPE' => 'image/png'] : [];
                $tracks[++$id] = new MediaInfoVideo(format: $format, frameCount: $frames, extra: $extra);
                $insert->bindValue(':id', $id, SQLITE3_INTEGER);
                $insert->bindValue(':file', $file, SQLITE3_INTEGER);
                $insert->bindValue(':format', $format, $format === null ? SQLITE3_NULL : SQLITE3_TEXT);
                $insert->bindValue(':frames', $frames, $frames === null ? SQLITE3_NULL : SQLITE3_INTEGER);
                $insert->bindValue(':extra', $extra === [] ? null : Json::encodeValue($extra), $extra === [] ? SQLITE3_NULL : SQLITE3_TEXT);
                $insert->execute();
                $insert->reset();
            }
            $files[$file] = $tracks;
        }
        $db->exec('COMMIT');

        $rows = $db->query('SELECT id, media_file_id, CASE WHEN ' . MainVideoStream::sqlCondition('v') . ' THEN 0 ELSE 1 END AS cover FROM mediainfo_video_tracks v');
        self::assertNotFalse($rows);
        $wrong = [];
        $covers = 0;
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $tracks = $files[Cast::toInt($row['media_file_id'])];
            $track = $tracks[Cast::toInt($row['id'])];
            $php = MainVideoStream::isCoverImage($track, array_values($tracks));
            $covers += $php ? 1 : 0;
            if ($php !== ($row['cover'] === 1)) {
                $wrong[] = sprintf('file %d track %d (%s, %s frames): PHP %s, SQL %s', Cast::toInt($row['media_file_id']), Cast::toInt($row['id']), $track->format ?? 'null', $track->frameCount ?? 'null', $php ? 'cover' : 'video', $row['cover'] === 1 ? 'cover' : 'video');
            }
        }
        self::assertGreaterThan(1_000, $covers);
        self::assertSame([], array_slice($wrong, 0, 20));
    }
}
