<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\ChunkStatus;
use App\Core\Files\UploadStaging;
use App\Core\Files\WaitingFolders;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Pins incomplete uploads, rollback of oversized chunks, and vanished destinations. */
final class UploadStagingCoverageTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testOversizedChunkAfterAValidPartialUploadPreservesOnlyVerifiedBytes(): void
    {
        $path = UploadStaging::pathFor($this->createTemporaryDirectory('oversized-upload'), 'test', 0);
        $subject = new UploadStaging(self::createStub(LoggerInterface::class), \Tests\Support\FileTransferFactory::sameDevice());
        $created = $subject->create($path, 1048578);
        self::assertTrue($created->isSuccess());
        $body = $this->body('ok');
        try {
            $partial = $subject->append($path, 1048578, 0, $body, hash('crc32b', 'ok'), null);
            self::assertTrue($partial->isSuccess());
            $receipt = $partial->getValue();
            self::assertSame([ChunkStatus::Accepted, 2, false, false], [
                $receipt->status, $receipt->received, $receipt->complete, $subject->isComplete($path),
            ]);
        } finally {
            fclose($body);
        }
        $body = $this->body(str_repeat('x', 1048577));
        try {
            $oversized = $subject->append($path, 1048578, 2, $body, hash('crc32b', str_repeat('x', 1048577)), null);
            self::assertTrue($oversized->isInvalidArgumentFailure());
            self::assertSame(['ok', 2, false], [file_get_contents($path), $subject->receivedBytes($path), $subject->isComplete($path)]);
        } finally {
            fclose($body);
        }
    }

    public function testAppendToAVanishedDestinationDoesNotRecreateTheDirectory(): void
    {
        $folder = $this->createTemporaryDirectory('vanished-upload');
        $path = UploadStaging::pathFor($folder, 'test', 0);
        $subject = new UploadStaging(self::createStub(LoggerInterface::class), \Tests\Support\FileTransferFactory::sameDevice());
        $created = $subject->create($path, 2);
        self::assertTrue($created->isSuccess());
        unlink($path);
        unlink(dirname($path) . '/' . WaitingFolders::IGNORE_FILE);
        rmdir(dirname($path));
        rmdir($folder);
        $body = $this->body('ok');
        try {
            $result = $subject->append($path, 2, 0, $body, hash('crc32b', 'ok'), 2);
            self::assertTrue($result->isFileNotFoundFailure());
            self::assertSame([null, false], [$subject->receivedBytes($path), is_dir($folder)]);
        } finally {
            fclose($body);
        }
    }

    public function testMissingBodyLeavesThePartialUploadUntouched(): void
    {
        $path = UploadStaging::pathFor($this->createTemporaryDirectory('missing-body'), 'test', 0);
        $subject = new UploadStaging(self::createStub(LoggerInterface::class), \Tests\Support\FileTransferFactory::sameDevice());
        $created = $subject->create($path, 10);
        self::assertTrue($created->isSuccess());
        file_put_contents($path, 'partial');
        $append = new \ReflectionMethod(UploadStaging::class, 'append');
        $result = $append->invoke($subject, $path, 10, 7, null, '', null);
        if (!$result instanceof Result) {
            self::fail('Append must return a Result for a missing body.');
        }
        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertSame('partial', file_get_contents($path));
    }

    public function testMarkerWriteFailureDoesNotReportTheUploadComplete(): void
    {
        $path = UploadStaging::pathFor($this->createTemporaryDirectory('blocked-marker'), 'test', 0);
        $subject = new UploadStaging(self::createStub(LoggerInterface::class), \Tests\Support\FileTransferFactory::sameDevice());
        $created = $subject->create($path, 2);
        self::assertTrue($created->isSuccess());
        mkdir(UploadStaging::markerPathFor($path));
        $body = $this->body('ok');
        try {
            $result = $subject->append($path, 2, 0, $body, strtoupper(hash('crc32b', 'ok')), null);
            self::assertTrue($result->isFileSystemFailure());
            self::assertSame(['ok', false], [file_get_contents($path), $subject->isComplete($path)]);
        } finally {
            fclose($body);
        }
    }

    public function testFailedEmptyUploadMarkerDiscardsTheStagingFile(): void
    {
        $path = UploadStaging::pathFor($this->createTemporaryDirectory('empty-marker'), 'test', 0);
        mkdir(dirname($path));
        mkdir(UploadStaging::markerPathFor($path));
        $subject = new UploadStaging(self::createStub(LoggerInterface::class), \Tests\Support\FileTransferFactory::sameDevice());
        $result = $subject->create($path, 0);
        self::assertTrue($result->isFileSystemFailure());
        self::assertFileDoesNotExist($path);
    }

    public function testAFileBlockingTheStagingDirectoryReturnsAFilesystemFailure(): void
    {
        $folder = $this->createTemporaryDirectory('blocked-upload-directory');
        file_put_contents($folder . '/.tmp', 'obstruction');
        $subject = new UploadStaging(self::createStub(LoggerInterface::class), \Tests\Support\FileTransferFactory::sameDevice());
        $result = $subject->create(UploadStaging::pathFor($folder, 'test', 0), 2);
        self::assertTrue($result->isFileSystemFailure());
    }

    /** @return resource */
    private function body(string $bytes): mixed
    {
        $body = fopen('php://temp', 'w+b');
        if ($body === false) {
            self::fail('Cannot open the temporary upload body.');
        }
        fwrite($body, $bytes);
        rewind($body);
        return $body;
    }
}
