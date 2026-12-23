<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Joining;

use App\MediaProcessing\Joining\StretchLineEnds;
use PHPUnit\Framework\TestCase;
use Tests\Support\MatroskaBytes as Mkv;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * mkvmerge appends a stretch where the longest track of the one before it ends, so a line of 3 seconds that
 * started a second before the end of a stretch held its last picture for 2 seconds.
 */
final class StretchLineEndsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $path;

    protected function setUp(): void
    {
        $this->path = $this->createTemporaryDirectory('stretch-line-ends') . '/stretch.mkv';
    }

    /** Only the length of a line that runs past the end changes, in as many bytes, and the picture's block keeps its own. */
    public function testALineThatRunsPastTheEndIsEndedThere(): void
    {
        $file = fn(int $across, int $long): string => $this->stretch([[3, 5000, 2000, 'WITHIN'], [3, 20000, $long, 'LONG'], [4, 31000, $across, 'ACROSS'], [1, 31500, 3000, 'a picture']]);
        file_put_contents($this->path, $file(3000, 60000));

        $ended = (new StretchLineEnds())->endAt($this->path, 32.0);

        self::assertTrue($ended->isSuccess(), $ended->getMessage());
        self::assertSame(2, $ended->getValue());
        self::assertSame(bin2hex($file(1000, 12000)), bin2hex((string) file_get_contents($this->path)));
        self::assertSame(0, (new StretchLineEnds())->endAt($this->path, 33.0)->getValue());
    }

    /** A file without an index holds no line with a length, and one whose index names another place fails with nothing changed. */
    public function testAFileWhoseIndexIsWrongFails(): void
    {
        file_put_contents($this->path, Mkv::file(Mkv::element(Mkv::INFO, ''), Mkv::element(Mkv::TRACKS, Mkv::track(3, 17))));
        self::assertSame(0, (new StretchLineEnds())->endAt($this->path, 32.0)->getValue());

        foreach (['no Matroska file', $this->stretch([[3, 31000, 3000, 'ACROSS']], 7)] as $bytes) {
            file_put_contents($this->path, $bytes);
            $ended = (new StretchLineEnds())->endAt($this->path, 32.0);
            self::assertTrue($ended->isFailure());
            self::assertStringStartsWith('Could not end the subtitle lines of a stretch where the stretch ends', $ended->getMessage());
            self::assertSame($bytes, file_get_contents($this->path));
        }
        self::assertTrue((new StretchLineEnds())->endAt($this->path . '-gone', 32.0)->isFailure());
    }

    /**
     * A stretch as mkvmerge writes it, with an index after its clusters that names each block's place.
     *
     * @param list<array{int, int, int, string}> $lines Each block's track, time, and length in milliseconds, and its data.
     * @param int $wrong How many bytes too far on the index names each place.
     */
    private function stretch(array $lines, int $wrong = 0): string
    {
        $tracks = Mkv::element(Mkv::TRACKS, Mkv::track(1, 1) . Mkv::track(3, 17) . Mkv::track(4, 17));
        $seekHead = static fn(int $at): string => Mkv::element(Mkv::SEEK_HEAD, Mkv::element("\x4D\xBB", Mkv::element("\x53\xAB", Mkv::CUES) . Mkv::element("\x53\xAC", pack('N', $at))));
        $at = strlen($seekHead(0)) + strlen($tracks);
        $clusters = $points = '';
        foreach ($lines as [$track, $time, $length, $data]) {
            $timestamp = Mkv::element("\xE7", pack('N', $time));
            $group = Mkv::element("\xA0", Mkv::element("\xA1", pack('Cn', 0x80 | $track, 0) . "\0" . $data) . Mkv::element("\x9B", pack('N', $length)));
            $place = Mkv::element("\xF7", pack('C', $track)) . Mkv::element("\xF1", pack('N', $at + strlen($clusters))) . Mkv::element("\xF0", pack('n', strlen($timestamp) + $wrong)) . Mkv::element("\xB2", pack('n', min(0xFFFF, max(3000, $length))));
            $points .= Mkv::element("\xBB", Mkv::element("\xB3", pack('N', $time)) . Mkv::element("\xB7", $place));
            $clusters .= Mkv::element(Mkv::CLUSTER, $timestamp . $group);
        }
        // The index keeps the lengths mkvmerge gave the lines, which mkvmerge does not read when it appends.
        $this->index ??= $points;

        return Mkv::file($seekHead($at + strlen($clusters)), $tracks, $clusters, Mkv::element(Mkv::CUES, $wrong === 0 ? $this->index : $points));
    }

    private ?string $index = null;
}
