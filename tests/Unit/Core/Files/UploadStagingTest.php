<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\ChunkReceipt;
use App\Core\Files\ChunkStatus;
use App\Core\Files\TempDirectoryNames;
use App\Core\Files\UploadStaging;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class UploadStagingTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $folder;
    private string $staging;
    private UploadStaging $subject;

    protected function setUp(): void
    {
        $this->folder = $this->createTemporaryDirectory('upload-staging');
        $this->staging = UploadStaging::pathFor($this->folder, '0123456789abcdef', 3);
        $this->subject = new UploadStaging(self::createStub(LoggerInterface::class), \Tests\Support\FileTransferFactory::sameDevice());
    }

    public function testTheStagingPathIsInsideTheFoldersTempDirectory(): void
    {
        self::assertTrue(TempDirectoryNames::isInsideOutputTemp($this->staging));
        self::assertSame('.upload-0123456789abcdef-0003.tabularr-part', basename($this->staging));
        self::assertTrue(TempDirectoryNames::isOutputTempDirectory(dirname($this->staging)));
        self::assertSame('0123456789abcdef', UploadStaging::stagingIdOf(basename($this->staging)));
        self::assertSame('0123456789abcdef', UploadStaging::stagingIdOf(basename(UploadStaging::markerPathFor($this->staging))));
    }

    /** An upload that an earlier version began goes on into the file it began, under that file's name. */
    public function testAnUploadAnEarlierVersionBeganKeepsItsFile(): void
    {
        $earlier = $this->folder . '/.tmp/upload-fedcba9876543210-0001.upload';
        mkdir(dirname($earlier));
        file_put_contents($earlier, 'abc');

        self::assertSame($earlier, UploadStaging::pathFor($this->folder, 'fedcba9876543210', 1));
        self::assertSame(3, $this->subject->receivedBytes(UploadStaging::pathFor($this->folder, 'fedcba9876543210', 1)));
        self::assertSame('fedcba9876543210', UploadStaging::stagingIdOf('upload-fedcba9876543210-0001.upload'));
        self::assertSame('fedcba9876543210', UploadStaging::stagingIdOf('upload-fedcba9876543210-0001.upload.complete'));
        self::assertNull(UploadStaging::stagingIdOf('upload-fedcba9876543210-0001.mkv'));
        self::assertSame('.upload-fedcba9876543210-0002.tabularr-part', basename(UploadStaging::pathFor($this->folder, 'fedcba9876543210', 2)));
    }

    public function testCreateMakesAnEmptyFileThatIsNotComplete(): void
    {
        self::assertTrue($this->subject->create($this->staging, 10)->isSuccess());

        self::assertSame(0, $this->subject->receivedBytes($this->staging));
        self::assertFalse($this->subject->isComplete($this->staging));
    }

    public function testCreateRefusesAStagingFileThatAlreadyExists(): void
    {
        $this->create($this->staging, 10);

        self::assertTrue($this->subject->create($this->staging, 10)->isFailure());
    }

    public function testAnEmptyFileIsCompleteAsSoonAsItIsCreated(): void
    {
        $this->create($this->staging, 0);

        self::assertTrue($this->subject->isComplete($this->staging));
    }

    public function testChunksInOrderAssembleTheFileAndTheLastOneMarksItComplete(): void
    {
        $this->create($this->staging, 10);

        $first = $this->append(0, 10, 'hello');
        self::assertSame(ChunkStatus::Accepted, $first->status);
        self::assertSame(5, $first->received);
        self::assertFalse($first->complete);
        self::assertFalse($this->subject->isComplete($this->staging));

        $second = $this->append(5, 10, 'world');
        self::assertSame(ChunkStatus::Accepted, $second->status);
        self::assertSame(10, $second->received);
        self::assertTrue($second->complete);
        self::assertTrue($this->subject->isComplete($this->staging));
        self::assertSame('helloworld', file_get_contents($this->staging));
    }

    public function testAChunkWhoseChecksumDoesNotMatchIsCutBackOff(): void
    {
        $this->create($this->staging, 10);
        $this->append(0, 10, 'hello');

        $receipt = $this->append(5, 10, 'world', checksum: hash('crc32b', 'WORLD'));

        self::assertSame(ChunkStatus::ChecksumMismatch, $receipt->status);
        self::assertSame(5, $receipt->received);
        self::assertSame('hello', file_get_contents($this->staging));
        self::assertFalse($this->subject->isComplete($this->staging));
    }

    public function testAChunkShorterThanItsDeclaredLengthIsCutBackOff(): void
    {
        $this->create($this->staging, 10);

        $receipt = $this->append(0, 10, 'hel', declaredLength: 5);

        self::assertSame(ChunkStatus::ChecksumMismatch, $receipt->status);
        self::assertSame(0, $this->subject->receivedBytes($this->staging));
    }

    public function testAChunkAtTheWrongOffsetWritesNothingAndSaysWhereTheFileEnds(): void
    {
        $this->create($this->staging, 10);
        $this->append(0, 10, 'hello');

        $receipt = $this->append(2, 10, 'xx');

        self::assertSame(ChunkStatus::OffsetMismatch, $receipt->status);
        self::assertSame(5, $receipt->received);
        self::assertSame('hello', file_get_contents($this->staging));
    }

    public function testAChunkThatRunsPastTheEndOfTheFileIsRefused(): void
    {
        $this->create($this->staging, 4);

        $result = $this->subject->append($this->staging, 4, 0, $this->stream('hello'), hash('crc32b', 'hello'), 5);

        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertSame(0, $this->subject->receivedBytes($this->staging));
    }

    public function testAChunkForAStagingFileThatIsGoneIsNotFound(): void
    {
        $result = $this->subject->append($this->staging, 4, 0, $this->stream('abcd'), hash('crc32b', 'abcd'), 4);

        self::assertTrue($result->isFileNotFoundFailure());
        self::assertSame(LogLevel::Notice, $result->getLogLevel());
    }

    public function testARetryOfTheLastChunkAfterCompletionReportsTheFileComplete(): void
    {
        $this->create($this->staging, 5);
        $this->append(0, 5, 'hello');

        $receipt = $this->append(0, 5, 'hello');

        self::assertSame(ChunkStatus::OffsetMismatch, $receipt->status);
        self::assertSame(5, $receipt->received);
        self::assertTrue($receipt->complete);
        self::assertSame('hello', file_get_contents($this->staging));
    }

    public function testDiscardRemovesTheFileTheMarkerAndTheEmptyTempDirectory(): void
    {
        $this->create($this->staging, 5);
        $this->append(0, 5, 'hello');

        $this->subject->discard($this->staging);

        self::assertFileDoesNotExist($this->staging);
        self::assertFileDoesNotExist(UploadStaging::markerPathFor($this->staging));
        self::assertDirectoryDoesNotExist(dirname($this->staging));
    }

    public function testDiscardLeavesATempDirectoryAnotherUploadIsStillUsing(): void
    {
        $other = UploadStaging::pathFor($this->folder, 'fedcba9876543210', 0);
        $this->create($this->staging, 5);
        $this->create($other, 5);

        $this->subject->discard($this->staging);

        self::assertFileExists($other);
    }

    /** The browser computes the same value, so the two implementations are pinned to one vector. */
    public function testTheChecksumIsTheStandardCrc32(): void
    {
        self::assertSame('cbf43926', hash('crc32b', '123456789'));
    }

    private function create(string $path, int $size): void
    {
        $result = $this->subject->create($path, $size);
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    private function append(int $offset, int $size, string $bytes, ?string $checksum = null, ?int $declaredLength = null): ChunkReceipt
    {
        $result = $this->subject->append(
            $this->staging,
            $size,
            $offset,
            $this->stream($bytes),
            $checksum ?? hash('crc32b', $bytes),
            $declaredLength ?? strlen($bytes),
        );
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $receipt = $result->getValue();
        self::assertInstanceOf(ChunkReceipt::class, $receipt);

        return $receipt;
    }

    /** @return resource */
    private function stream(string $bytes): mixed
    {
        $stream = fopen('php://memory', 'r+b');
        self::assertIsResource($stream);
        fwrite($stream, $bytes);
        rewind($stream);

        return $stream;
    }
}
