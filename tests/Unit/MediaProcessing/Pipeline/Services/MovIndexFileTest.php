<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Pipeline\Services;

use App\Core\Models\RunStop;
use App\Core\Models\WorkStops;
use App\Core\Process\CommandDeadline;
use App\MediaProcessing\Pipeline\Services\MovIndexBytes;
use App\MediaProcessing\Pipeline\Services\MovIndexFile;
use App\MediaProcessing\Pipeline\Services\MovTrackEdit;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\FailingFileStream;
use Tests\Support\MovBytes;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The index of a MOV grows by what FFmpeg left out, every track still finds its samples then, and a
 * change can be taken back byte for byte.
 */
final class MovIndexFileTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private static function index(?float $left = null): MovIndexFile
    {
        $deadline = self::createStub(CommandDeadline::class);
        $deadline->method('secondsLeft')->willReturn($left);
        $deadline->method('nextStop')->willReturn($left === null ? null : RunStop::TimeLimit);

        return new MovIndexFile($deadline);
    }

    private function file(string $bytes): string
    {
        $path = $this->createTemporaryDirectory('mov-index') . '/copy.mov';
        file_put_contents($path, $bytes);

        return $path;
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function layouts(): iterable
    {
        yield 'the index at the end' => [false, false];
        yield 'the index at the start' => [true, false];
        yield 'the index at the end, in sizes of 64 bits' => [false, true];
        yield 'the index at the start, in sizes of 64 bits' => [true, true];
    }

    /** Two videos each get their own record, and the sound, a text of the movie, and every sample stay. */
    #[DataProvider('layouts')]
    public function testEachVideoGetsItsOwnRecordAndEveryTrackFindsItsSamples(bool $start, bool $wide): void
    {
        $tracks = [
            MovBytes::track('first', 'vide', MovBytes::video()),
            MovBytes::track('sound', 'soun', MovBytes::box('mp4a', str_repeat("\x00", 28))),
            MovBytes::track('second', 'vide', MovBytes::video()),
        ];
        $other = str_replace("\x10\x1d", "\x0a\x1d", MovBytes::RECORD);
        $path = $this->file(MovBytes::file($tracks, $start, $wide, MovBytes::box("\xA9swr", 'x')));

        $change = self::index()->write($path, [1 => new MovTrackEdit(MovBytes::RECORD), 3 => new MovTrackEdit($other, 'dvh1')], [MovBytes::box("\xA9nam", 'Film')]);

        self::assertTrue($change->isSuccess(), $change->getMessage());
        self::assertNull($change->getValue()->problem);
        $written = (string) file_get_contents($path);
        $after = self::index()->tracks($path)->getValue();
        self::assertSame([MovBytes::RECORD, null, $other], array_column($after, 'record'));
        self::assertSame(['hvc1', 'mp4a', 'dvh1'], array_column($after, 'entry'));
        self::assertSame([
            1 => ['first-0', 'first-1', 'first-2'],
            2 => ['sound-0', 'sound-1', 'sound-2'],
            3 => ['second-0', 'second-1', 'second-2'],
        ], MovBytes::samples($written));
        self::assertSame(['Film'], MovBytes::found($written, "\xA9nam"));
        self::assertSame(['x'], MovBytes::found($written, "\xA9swr"));
        // The record stands after the box that says how the video is decoded, and before the next.
        self::assertMatchesRegularExpression('/hvcCdecoder.{4}dvvC.{24}.{4}pasp/s', $written);
    }

    /** The sound and the picture stand in pieces of 8 MB, and the last place of each moves with its piece. */
    public function testAFileOfSeveralPiecesIsMovedAndTakenBackWhole(): void
    {
        $padding = str_repeat(implode('', array_map(chr(...), range(0, 250))), 70000);
        $path = $this->file(MovBytes::file([MovBytes::track('video', 'vide', MovBytes::video())], start: true, padding: $padding));
        $hash = hash_file('xxh128', $path);
        $index = self::index();

        $change = $index->write($path, [1 => new MovTrackEdit(MovBytes::RECORD)], [])->getValue();

        $written = (string) file_get_contents($path);
        self::assertSame(32, $change->by);
        self::assertSame([1 => ['video-0', 'video-1', 'video-2']], MovBytes::samples($written));
        self::assertStringContainsString($padding, $written);
        self::assertTrue($index->undo($path, $change)->isSuccess());
        self::assertSame($hash, hash_file('xxh128', $path));
    }

    #[DataProvider('layouts')]
    public function testAChangeIsTakenBackToTheSameBytes(bool $start, bool $wide): void
    {
        $bytes = MovBytes::file([MovBytes::track('video', 'vide', MovBytes::video())], $start, $wide);
        $path = $this->file($bytes);
        $change = self::index()->write($path, [1 => new MovTrackEdit(MovBytes::RECORD)], [])->getValue();
        self::assertNotSame($bytes, file_get_contents($path));

        self::assertTrue(self::index()->undo($path, $change)->isSuccess());

        self::assertSame($bytes, file_get_contents($path));
    }

    /**
     * A write that fails, wherever it does, is taken back, so the copy is again what FFmpeg wrote. The
     * first bytes written are those of the last piece, and the last are the index.
     */
    #[DataProvider('whereTheDiskFails')]
    public function testAWriteThatFailsLeavesTheFileAsItWas(float $share): void
    {
        $bytes = MovBytes::file([MovBytes::track('video', 'vide', MovBytes::video())], start: true, padding: str_repeat('0123456789', 900000));
        $path = FailingFileStream::start($bytes, (int) (strlen($bytes) * $share));

        $written = self::index()->write($path, [1 => new MovTrackEdit(MovBytes::RECORD)], []);

        self::assertTrue($written->isSuccess(), $written->getMessage());
        self::assertNotNull($written->getValue()->problem);
        self::assertSame(hash('xxh128', $bytes), hash('xxh128', FailingFileStream::bytes()));
    }

    /** @return iterable<string, array{float}> */
    public static function whereTheDiskFails(): iterable
    {
        yield 'in the last piece' => [0.3];
        yield 'in the first piece' => [0.97];
        yield 'in the index' => [1.0];
    }

    /**
     * A file just under 4 GB has places a table of 32 bits holds until its index grows. The table then
     * becomes one of 64 bits, and each place moves by all the index grew, the wider table included.
     */
    public function testPlacesThatPassFourGigabytesGetAWiderTable(): void
    {
        $gap = 0xFFFFFFFF - 594;
        $file = MovBytes::file([MovBytes::track('video', 'vide', MovBytes::video())], start: true, gap: $gap);
        $moov = pack('N', 8 + strlen(MovBytes::found($file, 'moov')[0])) . 'moov' . MovBytes::found($file, 'moov')[0];
        $before = array_map(intval(...), MovBytes::samples($file)[1]);
        self::assertGreaterThan(0xFFFFFFFF - 32, $before[2]);
        self::assertLessThanOrEqual(0xFFFFFFFF, $before[2]);

        $written = MovIndexBytes::edited($moov, 20 + strlen($moov), [1 => new MovTrackEdit(MovBytes::RECORD)], []);

        self::assertSame([], MovBytes::found($written, 'stco'));
        $by = strlen($written) - strlen($moov);
        self::assertSame(32 + 12, $by);
        self::assertSame(array_map(static fn(int $place): int => $place + $by, $before), array_values(unpack('J*', substr(MovBytes::found($written, 'co64')[0], 8)) ?: []));
    }

    /** A time limit ends the work, and the failure says so, because the file is not to be used then. */
    public function testATimeLimitEndsTheMove(): void
    {
        $path = $this->file(MovBytes::file([MovBytes::track('video', 'vide', MovBytes::video())], start: true));

        $written = self::index(0.0)->write($path, [1 => new MovTrackEdit(MovBytes::RECORD)], []);

        self::assertTrue($written->isFailure());
        self::assertSame(RunStop::TimeLimit, WorkStops::in($written));
    }

    /** @return iterable<string, array{string, string}> */
    public static function whatIsNoWholeMov(): iterable
    {
        yield 'no index' => [MovBytes::box('ftyp', 'qt  '), 'its index could not be read'];
        yield 'a box past the end' => [MovBytes::box('ftyp', 'qt  ') . "\x00\x00\xFF\xFFmdat", 'its boxes could not be read'];
        yield 'a MOV in fragments' => [MovBytes::file([]) . MovBytes::box('moof', ''), 'it is written in fragments, whose places no index holds'];
    }

    #[DataProvider('whatIsNoWholeMov')]
    public function testAFileWhoseIndexCannotBeWrittenStaysAsItIs(string $bytes, string $problem): void
    {
        $path = $this->file($bytes);

        $written = self::index()->write($path, [1 => new MovTrackEdit(MovBytes::RECORD)], []);

        self::assertTrue($written->isSuccess());
        self::assertSame($problem, $written->getValue()->problem);
        self::assertSame($bytes, file_get_contents($path));
        self::assertTrue(self::index()->tracks($path)->isFailure());
    }
}
