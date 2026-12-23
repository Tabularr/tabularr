<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Pipeline\Services;

use App\Core\Files\FileTransfer;
use App\Core\Models\Result;
use App\Core\Models\RunStop;
use App\Core\Models\WorkStops;
use App\Core\Process\StopHold;
use App\MediaProcessing\Pipeline\Models\HeaderLoss;
use App\MediaProcessing\Pipeline\Services\MatroskaHeaderKeeper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\MatroskaBytes as Mkv;
use Tests\Support\MatroskaHeaderKeeperFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** An edit of a person's own MKV that fails leaves the file byte for byte as it was. */
final class MatroskaHeaderKeeperTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const int DATED = 1_700_000_000;

    private string $file;

    private string $bytes;

    protected function setUp(): void
    {
        $this->file = $this->createTemporaryDirectory('matroska-keeper') . '/My Movie.mkv';
        $front = [Mkv::element(Mkv::TRACKS, Mkv::track(1, 1) . Mkv::track(2, 2)), Mkv::element(Mkv::VOID, str_repeat("\0", 40)), Mkv::element(Mkv::ATTACHMENTS, str_repeat('font', 600_000)), Mkv::cluster(0, str_repeat('picture', 200))];
        $seekHead = static fn(int $position): string => Mkv::element(Mkv::SEEK_HEAD, Mkv::element("\x4D\xBB", Mkv::element("\x53\xAB", Mkv::TAGS) . Mkv::element("\x53\xAC", pack('N', $position))));
        $this->bytes = Mkv::file($seekHead(strlen($seekHead(0) . implode('', $front))), ...[...$front, Mkv::element(Mkv::TAGS, 'tags of the file')]);
        file_put_contents($this->file, $this->bytes);
        touch($this->file, self::DATED);
    }

    /** @return iterable<string, array{\Closure(string, string): mixed}> What a failed edit left of the file. */
    public static function torn(): iterable
    {
        yield 'the tracks gone, as on a full disk' => [static fn(string $file, string $bytes): int|false => file_put_contents($file, substr_replace($bytes, str_repeat("\0", 60), (int) strpos($bytes, Mkv::TRACKS), 60))];
        yield 'the tracks half written at the end' => [static fn(string $file, string $bytes): int|false => file_put_contents($file, substr_replace($bytes, "\xEC", (int) strpos($bytes, Mkv::TRACKS), 1) . Mkv::TRACKS . 'half')];
        yield 'the tags cut off the end' => [static fn(string $file, string $bytes): int|false => file_put_contents($file, substr($bytes, 0, (int) strrpos($bytes, Mkv::TAGS)))];
        yield 'the attachments moved' => [static fn(string $file, string $bytes): int|false => file_put_contents($file, substr_replace($bytes, str_repeat("\0", 2_400_000), (int) strpos($bytes, Mkv::ATTACHMENTS), 2_400_000) . str_repeat('font', 600_000))];
    }

    /** @param \Closure(string, string): mixed $tear */
    #[DataProvider('torn')]
    public function testAFailedEditLeavesTheFileAsItWas(\Closure $tear): void
    {
        $result = MatroskaHeaderKeeperFactory::create()->edit($this->file, function () use ($tear): Result {
            $tear($this->file, $this->bytes);

            return Result::commandFailure('mkvpropedit exited with code 2');
        });

        self::assertTrue($result->isFailure());
        $this->assertFileAsItWas();
        self::assertSame('The edit failed, and the file was put back as it was before it.', $result->getMessage());
        self::assertSame('mkvpropedit exited with code 2', $result->getCause()?->getMessage());
        self::assertNull($result->getFailureReason());
    }

    public function testAnEditThatReportsSuccessAndLostATrackIsPutBack(): void
    {
        $result = MatroskaHeaderKeeperFactory::create()->edit($this->file, function (): Result {
            file_put_contents($this->file, substr_replace($this->bytes, "\xEC", (int) strpos($this->bytes, Mkv::TRACKS), 1));

            return Result::success();
        });

        self::assertTrue($result->isFailure());
        $this->assertFileAsItWas();
    }

    public function testAnEditThatSucceedsStays(): void
    {
        $edited = str_replace('tags of the file', 'TAGS OF THE FILE', $this->bytes);

        $result = MatroskaHeaderKeeperFactory::create()->edit($this->file, function () use ($edited): Result {
            file_put_contents($this->file, $edited);

            return Result::success();
        });

        self::assertTrue($result->isSuccess());
        self::assertSame(md5($edited), md5_file($this->file));
    }

    /** A time limit that ended the edit is still found as what stopped it, once the file is as it was. */
    public function testAStopStaysTheReasonOfAnEditThatWasPutBack(): void
    {
        $stopped = Result::commandFailure('Command timed out')->withFailureReason(RunStop::TimeLimit);
        $result = MatroskaHeaderKeeperFactory::create()->edit($this->file, function () use ($stopped): Result {
            file_put_contents($this->file, substr_replace($this->bytes, "\0\0\0\0", (int) strpos($this->bytes, Mkv::TRACKS), 4));

            return Result::commandFailure('Applying track properties failed: Command timed out')->withCause($stopped);
        });

        $this->assertFileAsItWas();
        self::assertSame(RunStop::TimeLimit, WorkStops::in($result));
    }

    /** A file that cannot be written again is named as damaged, and no stop is read as its reason. */
    public function testAFileThatCannotBePutBackIsNamedAsDamaged(): void
    {
        $fullDisk = FileTransferFactory::crossDeviceWritingWith(static fn($out, string $chunk): false => false);
        $stopped = Result::commandFailure('Command timed out')->withFailureReason(RunStop::TimeLimit);

        $result = MatroskaHeaderKeeperFactory::create($fullDisk)->edit($this->file, function () use ($stopped): Result {
            file_put_contents($this->file, substr_replace($this->bytes, "\0\0\0\0", (int) strpos($this->bytes, Mkv::TRACKS), 4));

            return Result::commandFailure('Applying track properties failed: Command timed out')->withCause($stopped);
        });
        self::assertTrue($result->isFailure());
        $row = MatroskaHeaderKeeper::failureOf('Could not write the track titles', $result);

        self::assertStringStartsWith('The edit failed and left this file damaged, because what it held before could not be put back: ', $row->getMessage());
        self::assertStringContainsString('My Movie.mkv', explode("\n", $row->getMessage())[0]);
        self::assertSame(HeaderLoss::NotPutBack, $row->getFailureReason());
        self::assertNull(WorkStops::in($row));
    }

    /** A full disk can refuse to cut a file inside a block, so up to a block of the edit stays after the file's end. */
    public function testBytesThatCouldNotBeCutOffAreNamed(): void
    {
        $transfer = $this->createStub(FileTransfer::class);
        $transfer->method('putBackPieces')->willReturn(Result::successWithInt(636));

        $result = MatroskaHeaderKeeperFactory::create($transfer)->edit($this->file, function (): Result {
            file_put_contents($this->file, $this->bytes . str_repeat('x', 636));

            return Result::commandFailure('mkvpropedit exited with code 2');
        });

        self::assertTrue($result->isFailure());
        self::assertSame('The edit failed, and the file was put back as it was before it, except for 636 bytes that the edit added at its end and that could not be cut off.', $result->getMessage());
        self::assertNull($result->getFailureReason());
    }

    /** A file whose header does not read is still edited, and a failure that changed it says so. */
    public function testAFileWhoseHeaderDoesNotReadIsEditedAndItsFailureSaysSo(): void
    {
        file_put_contents($this->file, 'no Matroska file');
        $keeper = MatroskaHeaderKeeperFactory::create();

        self::assertSame('refused', $keeper->edit($this->file, static fn(): Result => Result::commandFailure('refused'))->getMessage());
        $changed = $keeper->edit($this->file, function (): Result {
            file_put_contents($this->file, 'half');

            return Result::commandFailure('refused');
        });

        self::assertStringStartsWith('The edit failed, and this file may be damaged, because Tabularr could not read all of its header before the edit: ', $changed->getMessage());
    }

    /** @return iterable<string, array{\Closure(string, string): mixed, Result<null>}> What another program did to the file while it was edited, and how the edit ended. */
    public static function replacedMeanwhile(): iterable
    {
        $renamed = static function (string $file, string $other): void {
            file_put_contents($file . '.new', $other);
            rename($file . '.new', $file);
        };
        yield 'another file under its name, and mkvpropedit failed' => [$renamed, Result::commandFailure('mkvpropedit exited with code 2')];
        yield 'another file under its name, and mkvpropedit never started' => [$renamed, Result::commandFailure('mkvpropedit was not found')];
        yield 'another file with fewer tracks, and mkvpropedit edited the old one' => [$renamed, Result::success()];
        yield 'another file written over it' => [static fn(string $file, string $other): int|false => file_put_contents($file, $other), Result::commandFailure('mkvpropedit exited with code 2')];
    }

    /**
     * Sonarr puts a better file under the name while mkvpropedit runs. The header of the old file would
     * damage it, and nothing else holds it.
     *
     * @param \Closure(string, string): mixed $replace
     * @param Result<null> $ended
     */
    #[DataProvider('replacedMeanwhile')]
    public function testAFileThatReplacedTheEditedOneIsLeftAlone(\Closure $replace, Result $ended): void
    {
        $other = Mkv::file(Mkv::element(Mkv::TRACKS, Mkv::track(1, 1)), Mkv::cluster(0, str_repeat('another picture', 900)), Mkv::cluster(40, str_repeat('and more', 300_000)));

        $result = MatroskaHeaderKeeperFactory::create()->edit($this->file, function () use ($replace, $ended, $other): Result {
            $replace($this->file, $other);

            return $ended;
        });

        self::assertTrue($result->isFailure());
        self::assertSame(md5($other), md5_file($this->file));
        self::assertSame('The edit failed, and another program replaced, moved, or changed the file meanwhile, so Tabularr put nothing back into it.', $result->getMessage());
        self::assertNull($result->getFailureReason());
    }

    /** A recording in progress has no size of its own yet, and its picture and sound go on past the end that was read. */
    public function testAFileThatIsStillWrittenKeepsWhatWasAddedToIt(): void
    {
        $front = Mkv::element(Mkv::EBML, Mkv::element("\x42\x82", 'matroska')) . Mkv::SEGMENT . "\x01\xFF\xFF\xFF\xFF\xFF\xFF\xFF" . Mkv::element(Mkv::TRACKS, Mkv::track(1, 1) . Mkv::track(2, 2));
        $written = $front . Mkv::cluster(0, str_repeat('picture', 200)) . Mkv::cluster(40, str_repeat('sound', 200));
        $added = Mkv::cluster(80, str_repeat('later', 200));
        file_put_contents($this->file, $written);

        $result = MatroskaHeaderKeeperFactory::create()->edit($this->file, function () use ($written, $added): Result {
            file_put_contents($this->file, substr_replace($written, "\0\0\0\0", (int) strpos($written, Mkv::TRACKS), 4) . $added);

            return Result::commandFailure('mkvpropedit exited with code 2');
        });

        self::assertTrue($result->isFailure());
        self::assertSame(md5($written . $added), md5_file($this->file));
        self::assertSame('The edit failed, and the file was put back as it was before it, while another program went on writing at its end.', $result->getMessage());
    }

    /** What the edit itself added to such a file is still cut off. */
    public function testWhatAnEditAddedToAFileWithoutASizeIsCutOff(): void
    {
        $this->bytes = Mkv::element(Mkv::EBML, Mkv::element("\x42\x82", 'matroska')) . Mkv::SEGMENT . "\x01\xFF\xFF\xFF\xFF\xFF\xFF\xFF" . Mkv::element(Mkv::TRACKS, Mkv::track(1, 1)) . Mkv::cluster(0, str_repeat('picture', 200));
        file_put_contents($this->file, $this->bytes);
        touch($this->file, self::DATED);

        $result = MatroskaHeaderKeeperFactory::create()->edit($this->file, function (): Result {
            file_put_contents($this->file, $this->bytes . Mkv::element(Mkv::TRACKS, 'half'));

            return Result::commandFailure('mkvpropedit exited with code 2');
        });

        self::assertTrue($result->isFailure());
        $this->assertFileAsItWas();
    }

    /**
     * An anime episode can carry 80 MB of fonts, and a task worker has 128 MB of memory. A process that
     * runs out of it ends, and the run with it, at the same file each time.
     */
    public function testAHeaderWithLargeAttachmentsIsKeptInLittleMemory(): void
    {
        $file = fopen($this->file, 'wb');
        self::assertIsResource($file);
        $size = 80 * 1024 * 1024;
        fwrite($file, Mkv::element(Mkv::EBML, Mkv::element("\x42\x82", 'matroska')) . Mkv::SEGMENT . "\x01\xFF\xFF\xFF\xFF\xFF\xFF\xFF" . Mkv::element(Mkv::TRACKS, Mkv::track(1, 1)) . Mkv::ATTACHMENTS . pack('N', 0x10000000 | $size));
        fseek($file, $size, SEEK_CUR);
        fwrite($file, Mkv::cluster(0, str_repeat('picture', 200)));
        fclose($file);
        $before = memory_get_usage(true);
        memory_reset_peak_usage();

        $result = MatroskaHeaderKeeperFactory::create()->edit($this->file, static fn(): Result => Result::commandFailure('refused'));

        self::assertTrue($result->isFailure());
        self::assertSame('refused', $result->getMessage());
        self::assertLessThan(48 * 1024 * 1024, memory_get_peak_usage(true) - $before);
    }

    public function testAStopIsHeldBackWhileAnEditRuns(): void
    {
        $held = false;
        $result = MatroskaHeaderKeeperFactory::create()->edit($this->file, static function () use (&$held): Result {
            $held = StopHold::isHolding();

            return Result::success();
        });

        self::assertTrue($result->isSuccess());
        self::assertTrue($held);
        self::assertFalse(StopHold::isHolding());
    }

    private function assertFileAsItWas(): void
    {
        clearstatcache();
        self::assertSame(
            [strlen($this->bytes), self::DATED, md5($this->bytes)],
            [filesize($this->file), filemtime($this->file), md5_file($this->file)],
        );
    }
}
