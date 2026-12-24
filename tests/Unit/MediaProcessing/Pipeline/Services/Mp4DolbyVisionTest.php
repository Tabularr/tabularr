<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Pipeline\Services;

use App\Core\Process\CommandLine;
use App\MediaProcessing\Pipeline\Services\LostDolbyVisionRecords;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Mp4DolbyVisionFactory;

/**
 * A Dolby Vision MOV is written by FFmpeg's MP4 writer, which writes the Dolby Vision record that its
 * MOV writer cannot, unless the MOV holds something the MP4 writer would lose. An H.265 video from a
 * container with no tag of an MP4 is tagged as Apple asks.
 */
final class Mp4DolbyVisionTest extends TestCase
{
    private const string MOV = '/media/a.mov';

    /** @return array<string, mixed> */
    private static function video(int $profile = 8, string $tag = 'hvc1', string $timecode = ''): array
    {
        return [
            'index' => 0, 'codec_type' => 'video', 'codec_name' => 'hevc', 'codec_tag_string' => $tag,
            'tags' => $timecode === '' ? [] : ['timecode' => $timecode],
            'side_data_list' => [['side_data_type' => 'DOVI configuration record', 'dv_profile' => $profile]],
        ];
    }

    /** @return array<string, mixed> */
    private static function stream(int $index, string $type, ?string $codec, string $tag, string $timecode = ''): array
    {
        return ['index' => $index, 'codec_type' => $type, 'codec_name' => $codec, 'codec_tag_string' => $tag, 'tags' => $timecode === '' ? [] : ['timecode' => $timecode]];
    }

    /**
     * The arguments between the source and the output of a copy, and whether the record was lost.
     *
     * @param list<array<string, mixed>> $streams
     * @param list<string> $arguments
     * @param array<string, string> $tags
     * @return array{list<string>, bool}
     */
    private static function copied(array $streams, array $arguments, string $container = 'mov', array $tags = [], bool $part = false): array
    {
        $lost = new LostDolbyVisionRecords();
        $command = CommandLine::create('ffmpeg')->with('-i', self::MOV)->withAll($arguments)->with('/media/out');
        $prepared = Mp4DolbyVisionFactory::reading($streams, $tags, $lost)->prepare($command, self::MOV, $container, $part);
        self::assertTrue($prepared->isSuccess());
        $argv = $prepared->getValue()->argv();
        self::assertSame(['ffmpeg', '-i', self::MOV], array_slice($argv, 0, 3));
        self::assertSame('/media/out', array_last($argv));

        return [array_slice($argv, 3, -1), $lost->take(self::MOV)];
    }

    public function testADolbyVisionMovIsWrittenByTheMp4WriterWhichKeepsItsRecord(): void
    {
        $streams = [self::video(), self::stream(1, 'audio', 'aac', 'mp4a'), self::stream(2, 'subtitle', 'mov_text', 'tx3g')];

        self::assertSame([['-strict', 'unofficial', '-f', 'mp4', '-map', '0', '-c', 'copy'], false], self::copied($streams, ['-map', '0', '-c', 'copy']));
        self::assertSame([['-strict', 'unofficial', '-f', 'mp4', '-map', '0'], false], self::copied($streams, ['-map', '0', '-f', 'mov']), 'The MOV writer a command names gives way.');
        self::assertSame(
            [['-segment_format_options', 'strict=unofficial', '-segment_format', 'mp4', '-map', '0', '-f', 'segment'], false],
            self::copied($streams, ['-map', '0', '-f', 'segment'], part: true),
        );
        // Convert Dolby Vision Profile 7 to 8.1 asks for the record and names the tag itself.
        self::assertSame(
            [['-f', 'mp4', '-map', '1:v:0', '-map', '0:a', '-strict', 'unofficial', '-tag:v:0', 'hvc1'], false],
            self::copied($streams, ['-map', '1:v:0', '-map', '0:a', '-strict', 'unofficial', '-tag:v:0', 'hvc1']),
        );
    }

    /** The chapters of a part come from a list whose own `-f` says what it is, and stays before it. */
    public function testTheKindOfAnInputIsNotTakenForTheWriter(): void
    {
        $command = CommandLine::create('ffmpeg')->with('-i', self::MOV, '-f', 'ffmetadata', '-i', 'chapters.txt', '-map', '0', '-map_chapters', '1', 'out');

        self::assertSame(
            ['ffmpeg', '-i', self::MOV, '-f', 'ffmetadata', '-i', 'chapters.txt', '-strict', 'unofficial', '-f', 'mp4', '-map', '0', '-map_chapters', '1', 'out'],
            Mp4DolbyVisionFactory::reading([self::video()])->prepare($command, self::MOV, 'mov')->getValue()->argv(),
        );
    }

    /** QuickTime's own tags, such as the camera of a phone's video, are written only when FFmpeg is told to. */
    public function testQuickTimesOwnTagsStay(): void
    {
        $tags = ['major_brand' => 'qt  ', 'com.apple.quicktime.make' => 'Apple'];
        $brands = ['-metadata', 'major_brand=', '-metadata', 'minor_version=', '-metadata', 'compatible_brands='];

        self::assertSame(
            ['-strict', 'unofficial', '-movflags', '+use_metadata_tags', ...$brands, '-f', 'mp4', '-map', '0'],
            self::copied([self::video()], ['-map', '0'], tags: $tags)[0],
        );
        self::assertSame(
            ['-segment_format_options', 'strict=unofficial:movflags=+use_metadata_tags', ...$brands, '-segment_format', 'mp4', '-map', '0', '-f', 'segment'],
            self::copied([self::video()], ['-map', '0', '-f', 'segment'], tags: $tags)[0],
        );
        self::assertNotContains('+use_metadata_tags', self::copied([self::video()], ['-map', '0'], 'mp4', $tags)[0]);
    }

    /**
     * The MOV writer drops a camera's tags too, whether the MOV is Dolby Vision or not, and in each part
     * of a split. The option stands beside the flags a command names itself, and a MOV without such tags
     * and a copy into another container do not get it.
     */
    public function testTheMovWriterKeepsACamerasTagsToo(): void
    {
        $brands = ['-metadata', 'major_brand=', '-metadata', 'minor_version=', '-metadata', 'compatible_brands='];
        $h264 = self::stream(0, 'video', 'h264', 'avc1');

        foreach (['com.apple.quicktime.model', 'com.apple.proapps.cameraName', 'com.android.version'] as $name) {
            self::assertSame(
                ['-movflags', '+use_metadata_tags', ...$brands, '-map', '0', '-movflags', '+faststart'],
                self::copied([$h264], ['-map', '0', '-movflags', '+faststart'], tags: [$name => 'x'])[0],
            );
        }
        self::assertSame(
            ['-segment_format_options', 'movflags=+use_metadata_tags', ...$brands, '-map', '0', '-f', 'segment'],
            self::copied([$h264], ['-map', '0', '-f', 'segment'], tags: ['com.apple.quicktime.model' => 'x'], part: true)[0],
        );
        self::assertSame(['-map', '0'], self::copied([$h264], ['-map', '0'], tags: ['title' => 'Film', 'encoder' => 'x'])[0]);
        self::assertSame(['-map', '0'], self::copied([$h264], ['-map', '0'], 'mp4', ['com.apple.quicktime.model' => 'x'])[0]);
    }

    /** A new title replaces the camera's own names of it, which a player shows first, and an empty one takes them away. */
    public function testANewTitleReplacesTheTitleACameraWrote(): void
    {
        $tags = ['com.apple.quicktime.displayname' => 'Old', 'title' => 'Old', 'com.apple.quicktime.make' => 'x'];
        $h264 = self::stream(0, 'video', 'h264', 'avc1');

        foreach (['New = better', ''] as $title) {
            $arguments = self::copied([$h264], ['-map', '0', '-metadata', 'title=' . $title], tags: $tags)[0];
            self::assertContains('com.apple.quicktime.displayname=' . $title, $arguments);
            self::assertNotContains('com.apple.quicktime.title=' . $title, $arguments, 'The camera wrote no such tag.');
        }
        self::assertNotContains('com.apple.quicktime.displayname=', self::copied([$h264], ['-map', '0'], tags: $tags)[0]);
    }

    /**
     * The MP4 writer refuses to copy a timecode track and makes one from the timecode the video
     * is given, so the track is left out and the options of the tracks after it follow their tracks.
     */
    public function testTheTimecodeTrackIsMadeAgainFromTheVideosTimecode(): void
    {
        $streams = [self::video(timecode: '01:00:00:00'), ['avg_frame_rate' => '24/1'] + self::stream(1, 'data', null, 'tmcd', '01:00:00:00'), self::stream(2, 'audio', 'aac', 'mp4a')];

        self::assertSame(
            [['-strict', 'unofficial', '-metadata:s:v:0', 'timecode=01:00:00:00', '-r:v:0', '24/1', '-f', 'mp4', '-metadata:s:0', 'title=Picture', '-metadata:s:1', 'title=English', '-map', '0', '-c', 'copy', '-map', '-0:1'], false],
            self::copied($streams, ['-metadata:s:0', 'title=Picture', '-metadata:s:1', 'handler_name=', '-metadata:s:2', 'title=English', '-map', '0', '-c', 'copy']),
        );
    }

    /** FFmpeg reads a timecode track as a tag of the file too, from which a later part of a split would get a track of its own. */
    public function testTheTimecodeOfATrackIsNotWrittenAsATagOfTheFile(): void
    {
        $tags = ['com.apple.quicktime.make' => 'x', 'timecode' => '01:00:00:00'];
        $h264 = self::stream(0, 'video', 'h264', 'avc1', '01:00:00:00');

        self::assertContains('timecode=', self::copied([$h264, self::stream(1, 'data', null, 'tmcd', '01:00:00:00')], ['-map', '0'], tags: $tags, part: true)[0]);
        self::assertNotContains('timecode=', self::copied([$h264], ['-map', '0'], tags: $tags)[0], 'A MOV with the tag alone keeps it.');
    }

    /** @return iterable<string, array{list<array<string, mixed>>, 1?: bool}> */
    public static function whatTheMp4WriterWouldLose(): iterable
    {
        yield 'PCM sound' => [[self::video(), self::stream(1, 'audio', 'pcm_s24le', 'in24')]];
        yield 'QuickTime\'s own text' => [[self::video(), self::stream(1, 'subtitle', 'mov_text', 'text')]];
        yield 'a track of a phone\'s sensors' => [[self::video(), self::stream(1, 'data', null, 'mebx')]];
        yield 'a timecode the video does not carry' => [[self::video(), self::stream(1, 'data', null, 'tmcd', '01:00:00:00')]];
        yield 'a second timecode' => [[self::video(timecode: '01:00:00:00'), self::stream(1, 'data', null, 'tmcd', '01:00:00:00'), self::stream(2, 'data', null, 'tmcd', '02:00:00:00')]];
        yield 'the timecode of a later part' => [[self::video(timecode: '01:00:00:00'), self::stream(1, 'data', null, 'tmcd', '01:00:00:00')], true];
    }

    /** @param list<array<string, mixed>> $streams */
    #[DataProvider('whatTheMp4WriterWouldLose')]
    public function testAMovWhoseOtherTracksWouldBeLostKeepsTheMovWriterAndOwesItsRecord(array $streams, bool $part = false): void
    {
        self::assertSame([['-map', '0', '-c', 'copy'], true], self::copied($streams, ['-map', '0', '-c', 'copy'], part: $part));
    }

    /** A track the copy leaves out holds nothing back, and a cover is written by neither writer. */
    public function testOnlyTheTracksTheCopyKeepsAreAskedAbout(): void
    {
        $cover = ['disposition' => ['attached_pic' => 1]] + self::stream(2, 'video', 'png', '[0][0][0][0]');
        $streams = [self::video(), self::stream(1, 'audio', 'pcm_s24le', 'in24'), $cover];

        self::assertContains('mp4', self::copied($streams, ['-map', '0', '-map', '-0:1'])[0]);
        self::assertNotContains('mp4', self::copied($streams, ['-map', '0'])[0]);
    }

    /** Remove Dolby Vision Layer asks for no record, and a MOV with no Dolby Vision loses none. */
    public function testAMovWithNoRecordToKeepIsLeftToTheMovWriter(): void
    {
        self::assertSame([['-map', '0', '-strict', 'normal', '-tag:v:0', 'hvc1'], false], self::copied([self::video(5, 'dvh1')], ['-map', '0', '-strict', 'normal', '-tag:v:0', 'hvc1']));
        self::assertSame([['-map', '0'], false], self::copied([self::stream(0, 'video', 'hevc', 'hvc1')], ['-map', '0']));
    }

    /**
     * The arguments of a copy of the video and a picture beside it, which no tag of a video fits.
     *
     * @param array<string, mixed> $video
     * @return list<string>
     */
    private static function besideAPicture(array $video, string $container): array
    {
        return self::copied([$video, self::stream(1, 'video', 'mjpeg', '[0][0][0][0]')], ['-map', '0:v?'], $container)[0];
    }

    /**
     * FFmpeg tags H.265 from an MKV `hev1`, which Apple advises against. A video that has a tag of an
     * MP4 keeps it, except `dvh1` in a MOV, which FFmpeg's MOV writer refuses.
     */
    public function testH265IsTaggedAsAppleAsks(): void
    {
        $plain = self::stream(0, 'video', 'hevc', '[0][0][0][0]');

        foreach (['mp4', 'M4V', 'mov'] as $container) {
            self::assertSame(['-tag:0', 'hvc1', '-map', '0:v?'], self::besideAPicture($plain, $container));
            self::assertSame(['-map', '0:v?'], self::besideAPicture(self::stream(0, 'video', 'hevc', 'hev1'), $container));
            self::assertSame(['-map', '0:v?'], self::besideAPicture(self::stream(0, 'video', 'h264', '[0][0][0][0]'), $container));
        }
        self::assertSame(['-map', '0:v?'], self::besideAPicture($plain, 'mkv'));
        self::assertSame(['-strict', 'unofficial', '-tag:0', 'dvh1', '-map', '0:v?'], self::besideAPicture(self::video(5, '[0][0][0][0]'), 'mp4'));
        self::assertSame(['-strict', 'unofficial', '-tag:0', 'hvc1', '-map', '0:v?'], self::besideAPicture(self::video(8, '[0][0][0][0]'), 'mp4'));
        self::assertSame(['-strict', 'unofficial', '-map', '0:v?'], self::besideAPicture(self::video(5, 'dvh1'), 'mp4'));
        self::assertSame(['-tag:0', 'hvc1', '-map', '0:v?'], self::besideAPicture(self::video(5, 'dvh1'), 'mov'), 'The picture beside it keeps the MOV writer here.');
        // A header with no parameter set leaves them among the frames, which hvc1 says they are not.
        self::assertSame(['-map', '0:v?'], self::besideAPicture(['extradata_size' => 23] + $plain, 'mp4'));
        self::assertSame(['-tag:0', 'hvc1', '-map', '0:v?'], self::besideAPicture(['extradata_size' => 120] + $plain, 'mp4'));
        self::assertSame(['-map', '0', '-tag:v:0', 'hev1'], self::copied([$plain], ['-map', '0', '-tag:v:0', 'hev1'], 'mp4')[0]);
    }
}
