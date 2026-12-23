<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Splitting;

use App\MediaProcessing\Splitting\SubtitleLinesAtCuts;
use App\MediaProcessing\Subtitles\Timing\VobSubCutter;
use App\Streaming\EbmlReader;
use App\Streaming\MatroskaBlock;
use PHPUnit\Framework\TestCase;
use Tests\Support\MatroskaBytes as Mkv;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The lines an exact part shows at its cuts. FFmpeg leaves out a line that starts before the cut, and
 * the packet that clears a PGS picture when it comes after the cut, so on a lab guest a line of 3.5
 * seconds was missing from the part it ran into and a picture stayed on the screen for 28 seconds.
 */
final class SubtitleLinesAtCutsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $path;

    protected function setUp(): void
    {
        $this->path = $this->createTemporaryDirectory('lines-at-cuts') . '/lines.mkv';
    }

    /** Each line still shown at the cut starts at it for as long as it had left, and one that ended or starts there does not. */
    public function testALineOfTextStartsAtTheCutForAsLongAsItHadLeft(): void
    {
        $this->lines([1, 20.0, 'over', 5.3], [1, 24.0, 'ACROSS', 3.5], [1, 24.5, 'ACROSS TOO', 1.0], [1, 25.3, 'at the cut', 2.0], [2, 25.0, 'THE OTHER TRACK', 40.0]);

        $clusters = $this->clusters([self::text(4, 25.3), self::text(6, 25.3)], 25.3, 40.0);

        self::assertSame([[0, [[4, 'ACROSS', 2200], [4, 'ACROSS TOO', 200], [6, 'THE OTHER TRACK', 14700]]]], $clusters, 'a line that outlasts the part ends with it');
        self::assertSame([[0, [[4, 'ACROSS', 2200], [4, 'ACROSS TOO', 200], [6, 'THE OTHER TRACK', 39700]]]], $this->clusters([self::text(4, 25.3), self::text(6, 25.3)], 25.3, null));
    }

    /** A line that starts less than a thousandth before the cut is one FFmpeg left out, and the times read tell it. */
    public function testALineATickOfATransportStreamBeforeTheCutIsToldFromOneAtIt(): void
    {
        $this->lines([1, 25.29998, 'BEFORE', 2.0], [1, 25.3, 'at the cut', 2.0]);

        self::assertSame([[0, [[2, 'BEFORE', 2000]]]], $this->clusters([self::text(2, 25.3)], 25.3, null));
    }

    /** What a line's group holds besides its text, such as the settings of a WebVTT line, goes with it. */
    public function testALineKeepsWhatItsGroupHoldsBesides(): void
    {
        $this->lines([1, 24.0, 'ACROSS', 3.5, Mkv::element("\x75\xA1", 'settings')]);

        $read = (new SubtitleLinesAtCuts())->clusters($this->path, [self::text(3, 25.0)], 25.0, null);

        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertStringContainsString('settings', $read->getValue()[0]['bytes']);
    }

    /** The picture on the screen at the cut that starts a part is drawn at it with the sets it leans on, and the one at the cut that ends it is cleared there. */
    public function testAPgsPictureIsDrawnAtTheCutBeforeThePartAndClearedAtTheOneAfterIt(): void
    {
        $first = self::pgs(1, 0x80, 1);
        $palette = self::pgs(2, 0x00, 1);
        $last = self::pgs(5, 0x80, 1);
        $this->lines([1, 10.0, self::pgs(0, 0x80, 1)], [1, 24.0, $first], [1, 25.0, $palette], [1, 28.0, self::pgs(3, 0x00, 0)], [1, 38.0, $last], [1, 42.0, self::pgs(6, 0x00, 0)]);
        $track = ['number' => 7, 'codec' => SubtitleLinesAtCuts::PGS, 'from' => 25.3];

        $clear = "\x16\0\x0B" . "\x02\x80\x01\x68\x10\0\x06\0\0\0\0" . "\x17\0\x02wd" . "\x80\0\0";
        self::assertSame([[0, [[7, $first, null], [7, $palette, null]]], [14740, [[7, $clear, null]]]], $this->clusters([$track], 25.3, 40.04));
        // The first part starts with the file, and the screen is empty at 30 seconds and at 9.
        self::assertSame([[25300, [[7, "\x16\0\x0B" . "\x02\x80\x01\x68\x10\0\x03\0\0\0\0" . "\x17\0\x02wd" . "\x80\0\0", null]]]], $this->clusters([['from' => null] + $track], 0.0, 25.3));
        self::assertSame([], $this->clusters([['from' => 30.0] + $track], 30.0, 37.0));
        self::assertSame([], $this->clusters([['from' => null] + $track], 0.0, 9.0));
    }

    /** A set after the cut that draws with the palette and the pictures of a set before it gets those, though the screen is empty at the cut. */
    public function testAPgsSetThatLeansOnOneBeforeTheCutGetsIt(): void
    {
        $sets = [self::pgs(1, 0x80, 1), self::pgs(2, 0x00, 0)];
        $this->lines([1, 24.0, $sets[0]], [1, 25.0, $sets[1]], [1, 27.0, self::pgs(3, 0x00, 1)]);

        self::assertSame([[0, [[2, $sets[0], null], [2, $sets[1], null]]]], $this->clusters([['number' => 2, 'codec' => SubtitleLinesAtCuts::PGS, 'from' => 26.0]], 26.0, null));
    }

    /** A VobSub picture says itself when it is cleared, which is brought forward by as long as it had been shown, and only the last one before the cut can be on the screen. */
    public function testAVobSubPictureIsClearedAsLongAfterTheCutAsItHadLeft(): void
    {
        $this->lines([1, 20.0, self::vobSub(9000), 9.0], [1, 24.0, self::vobSub(3500), 3.5]);
        $track = ['number' => 5, 'codec' => SubtitleLinesAtCuts::VOBSUB, 'from' => 25.0];

        [[$time, [[$number, $picture, $left]]]] = $this->clusters([$track], 25.0, null);

        self::assertSame([0, 5, 2500], [$time, $number, (int) round($left / 10) * 10]);
        self::assertEqualsWithDelta(2500, VobSubCutter::shownFor($picture), 12);
        self::assertSame(strlen(self::vobSub(3500)), strlen($picture));
        self::assertSame([], $this->clusters([['from' => 28.0] + $track], 28.0, null), 'it was cleared');
    }

    /** A picture's sample in an MP4 lasts until the next one, so only the picture tells whether it is shown at the cut, and it is changed where it stands. */
    public function testAVobSubPictureOfAnMp4IsReadAndChangedInPlace(): void
    {
        $this->lines([1, 24.0, self::vobSub(3500), 14.5], [2, 24.0, self::vobSub(500), 14.5]);
        $lines = new SubtitleLinesAtCuts();
        $tracks = [['number' => 1, 'codec' => SubtitleLinesAtCuts::VOBSUB, 'from' => 25.0], ['number' => 2, 'codec' => SubtitleLinesAtCuts::VOBSUB, 'from' => 25.0]];

        $pictures = $lines->vobSubPictures($this->path, $tracks)->getValue();

        self::assertSame([0], array_keys($pictures), 'the second was cleared after half a second');
        ['was' => $was, 'becomes' => $becomes] = $pictures[0];
        self::assertSame(self::vobSub(3500), $was);
        self::assertEqualsWithDelta(2500, VobSubCutter::shownFor($becomes), 12);
        file_put_contents($this->path, 'before' . $was . 'after');
        $replaced = [$lines->replace($this->path, 6, $was, $becomes)->isSuccess()];
        self::assertSame('before' . $becomes . 'after', file_get_contents($this->path));
        $replaced[] = $lines->replace($this->path, 6, $was, $becomes)->isSuccess();
        self::assertSame([true, false], $replaced, 'the second time the part holds another picture there');
        self::assertSame('before' . $becomes . 'after', file_get_contents($this->path));
    }

    /** A file cut short or that is no Matroska file fails, so the caller cuts on keyframes, and one without a line gives none. */
    public function testAFileThatCannotBeReadWholeFails(): void
    {
        $track = [self::text(1, 25.0)];
        foreach (['no Matroska file', substr(Mkv::file(self::line(1, 24.0, 'ACROSS', 3.5)), 0, -4)] as $bytes) {
            file_put_contents($this->path, $bytes);
            self::assertTrue((new SubtitleLinesAtCuts())->clusters($this->path, $track, 25.0, null)->isFailure());
        }
        unlink($this->path);
        self::assertTrue((new SubtitleLinesAtCuts())->clusters($this->path, $track, 25.0, null)->isFailure());
        file_put_contents($this->path, Mkv::file(Mkv::element(Mkv::INFO, '')));
        self::assertSame([], $this->clusters($track, 25.0, null));
    }

    /** @return array{number: int, codec: string, from: float} */
    private static function text(int $number, float $from): array
    {
        return ['number' => $number, 'codec' => 'subrip', 'from' => $from];
    }

    /** @param array{0: int, 1: float, 2: string, 3?: float, 4?: string} ...$lines Each line's track, time, data, length, and what its group holds besides. */
    private function lines(array ...$lines): void
    {
        file_put_contents($this->path, Mkv::file(Mkv::element(Mkv::INFO, ''), ...array_map(static fn(array $line): string => self::line(...$line), $lines)));
    }

    private static function line(int $track, float $at, string $data, ?float $length = null, string $besides = ''): string
    {
        $times = 1000 * SubtitleLinesAtCuts::FINER;
        $block = Mkv::element("\xA1", pack('C', 0x80 | $track) . "\0\0\0" . $data);
        $group = $block . ($length === null ? '' : Mkv::element("\x9B", pack('N', (int) round($length * $times)))) . $besides;

        return Mkv::element(Mkv::CLUSTER, Mkv::element("\xE7", pack('N', (int) round($at * $times))) . Mkv::element("\xA0", $group));
    }

    /**
     * @param list<array{number: int, codec: string, from: float|null}> $tracks
     * @return list<array{int, list<array{int, string, int|null}>}> Each cluster's time, and the track, the data, and the length of each block in it.
     */
    private function clusters(array $tracks, float $start, ?float $end): array
    {
        $result = (new SubtitleLinesAtCuts())->clusters($this->path, $tracks, $start, $end);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $read = [];
        foreach ($result->getValue() as $cluster) {
            [$element] = iterator_to_array(EbmlReader::children($cluster['bytes']), false);
            self::assertSame(MatroskaBlock::ID_CLUSTER, $element['id']);
            $blocks = [];
            foreach (EbmlReader::children($element['data']) as $child) {
                if ($child['id'] === MatroskaBlock::ID_CLUSTER_TIMESTAMP) {
                    self::assertSame($cluster['time'], EbmlReader::unsignedInt($child['data']));
                    continue;
                }
                $fields = array_column(iterator_to_array(EbmlReader::children($child['data']), false), 'data', 'id');
                $header = MatroskaBlock::header($fields[MatroskaBlock::ID_BLOCK], strlen($fields[MatroskaBlock::ID_BLOCK]));
                self::assertNotNull($header);
                self::assertSame([0, 0], [$header['offset'], $header['flags']]);
                $length = $fields[MatroskaBlock::ID_BLOCK_DURATION] ?? null;
                $blocks[] = [$header['track'], substr($fields[MatroskaBlock::ID_BLOCK], $header['headerBytes']), $length === null ? null : EbmlReader::unsignedInt($length)];
            }
            $read[] = [$cluster['time'], $blocks];
        }

        return $read;
    }

    /** A PGS display set of 640 by 360 with composition `$number` in state `$state`, `$pictures` pictures, and a window. */
    private static function pgs(int $number, int $state, int $pictures): string
    {
        $composition = "\x02\x80\x01\x68\x10" . pack('n', $number) . pack('C', $state) . "\0\0" . pack('C', $pictures) . str_repeat('PICTURE.', $pictures);

        return "\x16" . pack('n', strlen($composition)) . $composition . "\x17\0\x02wd" . "\x80\0\0";
    }

    /** A VobSub picture shown for `$ms` milliseconds: its data, a sequence that shows it at once, and one that clears it. */
    private static function vobSub(int $ms): string
    {
        $control = pack('nn', 0, 13) . "\x01\xFF\xFF" . pack('nn', (int) round($ms * 90 / 1024), 13) . "\x02\xFF";

        return pack('nn', 6 + strlen($control), 6) . 'px' . $control;
    }
}
