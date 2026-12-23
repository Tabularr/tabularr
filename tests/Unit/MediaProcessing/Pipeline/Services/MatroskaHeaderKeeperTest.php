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
