<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Splitting;

use App\Core\Models\RunStop;
use App\Core\Models\WorkStops;
use App\Core\Process\CommandDeadline;
use App\MediaProcessing\Splitting\MatroskaVideoMerge;
use App\Streaming\EbmlReader;
use App\Streaming\MatroskaSegment;
use PHPUnit\Framework\TestCase;
use Tests\Support\MatroskaBytes as Mkv;
use Tests\Support\Process\NoCommandDeadline;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The merge that stores a part's picture beside its sound. FFmpeg stored them 1,791 seconds apart on a
 * lab guest when it copied them from two inputs, one of which had a subtitle track with no line yet.
 */
final class MatroskaVideoMergeTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('matroska-merge');
    }

    /** The clusters of both files follow each other in time, the picture first at the same time, however the two came. */
    public function testThePictureStandsAmongTheSoundOfItsMoment(): void
    {
        $sound = array_map(static fn(int $at): string => Mkv::cluster($at, 'sound ' . $at), range(0, 60000, 500));
        $picture = array_map(static fn(int $at): string => Mkv::cluster($at, 'picture ' . $at), range(0, 60000, 750));

        self::assertTrue($this->merged($this->tracksFile(...$sound), $this->videoFile(...$picture)));

        $times = [];
        $blocks = 0;
        foreach ($this->segment() as $element) {
            if ($element['id'] !== 0x1F43B675) {
                continue;
            }
            $fields = iterator_to_array(EbmlReader::children($element['data']), false);
            $time = EbmlReader::unsignedInt($fields[1]['data']);
            $isPicture = str_starts_with($fields[2]['data'], 'picture');
            self::assertSame(($isPicture ? 'picture ' : 'sound ') . $time, $fields[2]['data']);
            $times[] = $time * 2 + ($isPicture ? 0 : 1);
            $blocks++;
        }
        $sorted = $times;
        sort($sorted);
        self::assertSame($sorted, $times);
        self::assertSame(121 + 81, $blocks);
    }

    /** The video's entry comes from the video's file, in the place the source has it, with its tags, and nothing of either file's own layout. */
    public function testEveryTrackKeepsItsPlaceAndTheVideoTakesItsOwnEntry(): void
    {
        self::assertTrue($this->merged($this->tracksFile(Mkv::cluster(0, 'sound')), $this->videoFile(Mkv::cluster(0, 'picture'))));

        $elements = $this->segment();
        self::assertSame(
            [MatroskaSegment::ID_INFO, MatroskaSegment::ID_TRACKS, 0x1941A469, MatroskaSegment::ID_TAGS, MatroskaSegment::ID_TAGS, 0x1F43B675, 0x1F43B675],
            array_column($elements, 'id'),
        );
        self::assertSame(['of the tracks', 'of the video'], [$elements[3]['data'], $elements[4]['data']]);
        $names = [];
        foreach (EbmlReader::children($elements[1]['data']) as $entry) {
            $fields = iterator_to_array(EbmlReader::children($entry['data']), false);
            $names[] = $fields[2]['data'];
        }
        self::assertSame(['Sound', 'From the pieces', 'Lines'], $names);
    }

    /** Clusters neither file has stand before those of their moment, and one at the end of the part after all of them. */
    public function testTheClustersBesidesStandAtTheirTimes(): void
    {
        file_put_contents($this->dir . '/tracks.mkv', $this->tracksFile(Mkv::cluster(0, 'sound'), Mkv::cluster(500, 'sound')));
        file_put_contents($this->dir . '/video.mkv', $this->videoFile(Mkv::cluster(0, 'picture'), Mkv::cluster(500, 'picture')));
        $besides = array_map(static fn(int $time): array => ['time' => $time, 'bytes' => Mkv::cluster($time, 'line')], [0, 300, 900]);

        self::assertTrue($this->merge()->merge($this->dir . '/tracks.mkv', $this->dir . '/video.mkv', 2, $this->dir . '/out.mkv', false, $besides)->isSuccess());

        $held = [];
        foreach ($this->segment() as $element) {
            if ($element['id'] === 0x1F43B675) {
                $fields = iterator_to_array(EbmlReader::children($element['data']), false);
                $held[] = $fields[2]['data'] . ' ' . EbmlReader::unsignedInt($fields[1]['data']);
            }
        }
        self::assertSame(['line 0', 'picture 0', 'sound 0', 'line 300', 'picture 500', 'sound 500', 'line 900'], $held);
    }

    /**
     * The merged file has no index, so the merge says where its last five seconds start, and only those are
     * read again. A block of sound is stored later than its sound by as long as the encoder's lead-in, and
     * a line says how long it is.
     */
    public function testTheEndOfTheMergedFileIsReadFromThePlaceTheMergeGives(): void
    {
        $block = static fn(int $track, int $after): string => pack('Cn', 0x80 | $track, $after) . "\x80data";
        $cluster = static fn(int $time, string $blocks): string => Mkv::element(Mkv::CLUSTER, Mkv::element("\xE7", pack('N', $time)) . $blocks);
        $simple = static fn(int $track, int $after): string => Mkv::element("\xA3", $block($track, $after));
        $line = static fn(int $after, ?int $length): string => Mkv::element("\xA0", Mkv::element("\xA1", $block(3, $after)) . ($length === null ? '' : Mkv::element("\x9B", pack('N', $length))));
        $tracks = Mkv::file(
            Mkv::element(Mkv::INFO, ''),
            Mkv::element(Mkv::TRACKS, Mkv::track(1, 2, ["\x56\xAA" => pack('N', 21_000_000)]) . Mkv::track(2, 1) . Mkv::track(3, 17)),
            $cluster(0, $simple(1, 21)),
            $cluster(20000, $simple(1, 21) . $line(100, 1500) . $line(200, null)),
        );
        $video = Mkv::file(
            Mkv::element(Mkv::INFO, ''),
            Mkv::element(Mkv::TRACKS, Mkv::track(1, 1) . Mkv::track(2, 1)),
            $cluster(0, $simple(2, 0)),
            $cluster(16000, $simple(2, 0) . $simple(2, 80) . $simple(2, 40)),
        );
        file_put_contents($this->dir . '/tracks.mkv', $tracks);
        file_put_contents($this->dir . '/video.mkv', $video);
        $merged = $this->merge()->merge($this->dir . '/tracks.mkv', $this->dir . '/video.mkv', 2, $this->dir . '/out.mkv');
        self::assertTrue($merged->isSuccess(), $merged->getMessage());

        $end = $this->merge()->packetsFrom($this->dir . '/out.mkv', $merged->getValue());

        self::assertTrue($end->isSuccess(), $end->getMessage());
        self::assertSame(['video' => [16.0, 16.08, 16.04], 'audio' => [[20.0]], 'lines' => [[20.1, 1.5], [20.2, null]]], $end->getValue());
        self::assertSame([[0.0, 20.0]], $this->merge()->packetsFrom($this->dir . '/out.mkv', 0)->getValue()['audio'], 'and the whole file from its start');
        file_put_contents($this->dir . '/out.mkv', substr((string) file_get_contents($this->dir . '/out.mkv'), 0, -6));
        self::assertTrue($this->merge()->packetsFrom($this->dir . '/out.mkv', $merged->getValue())->isFailure());
    }

    /** The lines of one part are a file with the tracks of the file they came from and clusters of their own, and no index, tag, or length of that file. */
    public function testAFileOfOtherClustersKeepsTheTracks(): void
    {
        file_put_contents($this->dir . '/tracks.mkv', $this->tracksFile(Mkv::cluster(0, 'sound')));
        $written = $this->merge()->withClusters($this->dir . '/tracks.mkv', $this->dir . '/out.mkv', static function (\Closure $write): \App\Core\Models\Result {
            $write(Mkv::cluster(0, 'first line'));
            $write(Mkv::cluster(700, 'second line'));

            return \App\Core\Models\Result::success();
        });

        self::assertTrue($written->isSuccess(), $written->getMessage());
        $elements = $this->segment();
        self::assertSame([MatroskaSegment::ID_INFO, MatroskaSegment::ID_TRACKS, 0x1F43B675, 0x1F43B675], array_column($elements, 'id'));
        self::assertSame(1_000_000, MatroskaSegment::timestampScale($elements[0]['data']));
        self::assertStringContainsString('second line', $elements[3]['data']);
        self::assertSame([3], $this->merge()->subtitleTrackNumbers($this->dir . '/out.mkv')->getValue());

        @unlink($this->dir . '/out.mkv');
        $failed = $this->merge()->withClusters($this->dir . '/tracks.mkv', $this->dir . '/out.mkv', static fn(): \App\Core\Models\Result => \App\Core\Models\Result::parsingFailure('no line could be read'));
        self::assertTrue($failed->isFailure());
        self::assertSame('no line could be read', $failed->getMessage());
        self::assertTrue($this->merge()->withClusters($this->dir . '/tracks.mkv', $this->dir . '/out.mkv', static fn(): \App\Core\Models\Result => \App\Core\Models\Result::success())->isFailure(), 'a file that stands there is not written over');
    }

    public function testTheVideosNumberIsReadFromTheFileOfTheTracks(): void
    {
        file_put_contents($this->dir . '/tracks.mkv', $this->tracksFile());
        self::assertSame([3], $this->merge()->subtitleTrackNumbers($this->dir . '/tracks.mkv')->getValue());
        self::assertSame(2, $this->merge()->videoTrackNumber($this->dir . '/tracks.mkv')->getValue());

        file_put_contents($this->dir . '/none.mkv', Mkv::file(Mkv::element(Mkv::TRACKS, Mkv::track(1, 2))));
        $none = $this->merge()->videoTrackNumber($this->dir . '/none.mkv');
        self::assertTrue($none->isFailure());
        self::assertStringContainsString('it lists no video track', $none->getMessage());
    }

    /** A file cut short, one that is no Matroska file, and one without the track fail, so the caller cuts on keyframes. */
    public function testAFileThatCannotBeReadWholeFails(): void
    {
        $whole = $this->videoFile(Mkv::cluster(0, 'picture'), Mkv::cluster(500, 'picture'));

        self::assertFalse($this->merged($this->tracksFile(Mkv::cluster(0, 'sound')), substr($whole, 0, -20)));
        self::assertFalse($this->merged($this->tracksFile(Mkv::cluster(0, 'sound')), 'no Matroska file'));
        self::assertFalse($this->merged(Mkv::file(Mkv::element(Mkv::TRACKS, Mkv::track(1, 2))), $whole));
        // A cluster that says it is longer than what is left of the file.
        self::assertFalse($this->merged($this->tracksFile(Mkv::cluster(0, 'sound')), Mkv::file(Mkv::element(Mkv::TRACKS, Mkv::track(1, 1) . Mkv::track(2, 1)), Mkv::cluster(0, 'picture') . substr(Mkv::cluster(500, 'picture'), 0, -3))));
        @unlink($this->dir . '/out.mkv');
        self::assertStringContainsString('the element at byte ', $this->merge()->merge($this->dir . '/tracks.mkv', $this->dir . '/video.mkv', 2, $this->dir . '/out.mkv')->getMessage());
        // A cluster that says no time cannot be placed.
        self::assertFalse($this->merged($this->tracksFile(Mkv::element(Mkv::CLUSTER, Mkv::element("\xA3", 'sound'))), $whole));
    }

    /**
     * The merge of a large part takes minutes on a slow disk, where no command runs whose time limit
     * could end it, so it ends itself once the limit has passed, as a command does.
     */
    public function testAMergeEndsWhenTheTimeLimitHasPassed(): void
    {
        file_put_contents($this->dir . '/tracks.mkv', $this->tracksFile(Mkv::cluster(0, 'sound'), Mkv::cluster(500, 'sound')));
        file_put_contents($this->dir . '/video.mkv', $this->videoFile(Mkv::cluster(0, 'picture'), Mkv::cluster(500, 'picture')));
        $left = [30.0, 5.0, 0.0];
        $deadline = self::createStub(CommandDeadline::class);
        $deadline->method('secondsLeft')->willReturnCallback(static function () use (&$left): float {
            return (float) array_shift($left);
        });
        $deadline->method('nextStop')->willReturn(RunStop::TimeLimit);

        $result = (new MatroskaVideoMerge($deadline))->merge($this->dir . '/tracks.mkv', $this->dir . '/video.mkv', 2, $this->dir . '/out.mkv');

        self::assertTrue($result->isFailure());
        self::assertSame(RunStop::TimeLimit, WorkStops::in($result));
        self::assertSame([], $left, 'the clusters after the limit are not copied');
    }

    /**
     * FFmpeg puts the parameter sets an H.265 track's entry names in front of every keyframe of a
     * transport stream, so a part made of re-encoded and of copied frames was decoded with the sets of
     * its first frames alone, and the entry names none for such a part. An H.264 track, whose own sets
     * FFmpeg leaves as they are, and every other part keep the entry whole.
     */
    public function testTheEntryNamesNoParameterSetsForAPartThatTakesThemFromItsFrames(): void
    {
        $settings = str_repeat("\x11", 22) . "\x03";
        foreach ([['V_MPEGH/ISO/HEVC', true, str_repeat("\x11", 22) . "\0"], ['V_MPEGH/ISO/HEVC', false, $settings . 'the sets'], ['V_MPEG4/ISO/AVC', true, $settings . 'the sets']] as [$codec, $setsFromTheFrames, $expected]) {
            file_put_contents($this->dir . '/tracks.mkv', $this->tracksFile(Mkv::cluster(0, 'sound')));
            file_put_contents($this->dir . '/video.mkv', Mkv::file(
                Mkv::element(Mkv::INFO, ''),
                Mkv::element(Mkv::TRACKS, Mkv::track(1, 1) . Mkv::track(2, 1, ["\x86" => $codec, "\x63\xA2" => $settings . 'the sets', "\x53\x6E" => 'From the pieces'])),
                Mkv::cluster(0, 'picture'),
            ));
            @unlink($this->dir . '/out.mkv');
            self::assertTrue($this->merge()->merge($this->dir . '/tracks.mkv', $this->dir . '/video.mkv', 2, $this->dir . '/out.mkv', $setsFromTheFrames)->isSuccess());

            $entry = iterator_to_array(EbmlReader::children($this->segment()[1]['data']), false)[1];
            $fields = array_column(iterator_to_array(EbmlReader::children($entry['data']), false), 'data', 'id');
            self::assertSame([2, 1, $codec, $expected, 'From the pieces'], [EbmlReader::unsignedInt($fields[0xD7]), EbmlReader::unsignedInt($fields[0x83]), $fields[0x86], $fields[0x63A2], $fields[0x536E]]);
        }
    }

    private function merge(): MatroskaVideoMerge
    {
        return new MatroskaVideoMerge(new NoCommandDeadline());
    }

    private function merged(string $tracks, string $video): bool
    {
        file_put_contents($this->dir . '/tracks.mkv', $tracks);
        file_put_contents($this->dir . '/video.mkv', $video);
        @unlink($this->dir . '/out.mkv');

        return $this->merge()->merge($this->dir . '/tracks.mkv', $this->dir . '/video.mkv', 2, $this->dir . '/out.mkv')->isSuccess();
    }

    /** The source's tracks as FFmpeg copies them, the video's without a block. */
    private function tracksFile(string ...$clusters): string
    {
        return Mkv::file(
            Mkv::element(Mkv::SEEK_HEAD, 'places'),
            Mkv::element(Mkv::VOID, str_repeat("\0", 30)),
            Mkv::element(Mkv::INFO, Mkv::element("\x2A\xD7\xB1", "\x0F\x42\x40")),
            Mkv::element(Mkv::TRACKS, Mkv::element(Mkv::CRC, 'abcd')
                . Mkv::track(1, 2, ["\x53\x6E" => 'Sound']) . Mkv::track(2, 1, ["\x53\x6E" => 'From the source']) . Mkv::track(3, 17, ["\x53\x6E" => 'Lines'])),
            Mkv::element(Mkv::ATTACHMENTS, 'fonts'),
            Mkv::element(Mkv::TAGS, 'of the tracks'),
            ...[...$clusters, Mkv::element(Mkv::CUES, 'places')],
        );
    }

    /** The pieces joined, whose video FFmpeg numbered 2, after a track without a block. */
    private function videoFile(string ...$clusters): string
    {
        return Mkv::file(
            Mkv::element(Mkv::INFO, ''),
            Mkv::element(Mkv::TRACKS, Mkv::track(1, 1, ["\x53\x6E" => 'Empty']) . Mkv::track(2, 1, ["\x53\x6E" => 'From the pieces'])),
            Mkv::element(Mkv::TAGS, 'of the video'),
            ...[...$clusters, Mkv::element(Mkv::CUES, 'places')],
        );
    }

    /** @return list<array{id: int, data: string}> what the Segment holds, whose size is the rest of the file */
    private function segment(): array
    {
        $file = (string) file_get_contents($this->dir . '/out.mkv');
        $header = EbmlReader::elementHeaderAt($file, 0);
        self::assertNotNull($header);
        $at = $header['length'] + (int) $header['size'];
        $segment = EbmlReader::elementHeaderAt($file, $at);
        self::assertNotNull($segment);
        self::assertSame(MatroskaSegment::ID_SEGMENT, $segment['id']);
        self::assertSame(strlen($file) - $at - $segment['length'], $segment['size']);

        return iterator_to_array(EbmlReader::children(substr($file, $at + $segment['length'])), false);
    }
}
