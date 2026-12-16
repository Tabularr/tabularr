<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\FileRead;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FailsReads;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** A file that cannot be read is a failure with its reason, and never empty or a PHP diagnostic. */
final class FileReadTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use FailsReads;

    private string $path;

    protected function setUp(): void
    {
        $this->path = $this->createTemporaryDirectory('file-read') . '/file';
    }

    protected function tearDown(): void
    {
        $this->letReadsThrough();
    }

    public function testAFileAnswersItsSizeAndItsBytes(): void
    {
        file_put_contents($this->path, 'text');

        self::assertSame(4, FileRead::size($this->path)->getValue());
        self::assertSame('text', FileRead::contents($this->path, 4)->getValue());
    }

    /** A size read before another process wrote the file is not answered again. */
    public function testTheSizeIsTheOneTheFileHasNow(): void
    {
        file_put_contents($this->path, 'text');
        self::assertSame(4, filesize($this->path));
        $writer = fopen($this->path, 'ab');
        self::assertIsResource($writer);
        fwrite($writer, ' more');
        fclose($writer);

        self::assertSame(9, FileRead::size($this->path)->getValue());
    }

    public function testAMissingFileIsAFailureWithTheReason(): void
    {
        $this->assertUnreadable(FileRead::size($this->path), 'The size of the file could not be read');
        $this->assertUnreadable(FileRead::contents($this->path, 10), 'The file could not be read');
    }

    public function testAFileOverTheLimitIsAFailure(): void
    {
        file_put_contents($this->path, 'text');

        $this->assertUnreadable(FileRead::contents($this->path, 3), 'The file could not be read', 'it is too large');
    }

    public function testAReadThatFailsIsAFailureWithTheReason(): void
    {
        $this->failReads($this->path);

        $this->assertUnreadable(FileRead::contents($this->path, 100), 'The file could not be read', 'Read of ');
    }

    public function testBytesEndWhereTheFileDoes(): void
    {
        file_put_contents($this->path, str_repeat('x', 2_000_000) . 'end');
        $handle = fopen($this->path, 'rb');
        self::assertIsResource($handle);

        self::assertSame(str_repeat('x', 10), FileRead::bytes($handle, 10));
        self::assertSame(1_999_993, strlen((string) FileRead::bytes($handle, 5_000_000)));
        self::assertSame('', FileRead::bytes($handle, 10));
        fclose($handle);
    }

    public function testBytesOfAReadThatFailsAreNull(): void
    {
        $this->failReads($this->path);
        $handle = fopen($this->path, 'rb');
        self::assertIsResource($handle);

        self::assertNull(FileRead::bytes($handle, 10));
        fclose($handle);
    }

    /** @param Result<int>|Result<string> $result */
    private function assertUnreadable(Result $result, string $message, string $reason = ''): void
    {
        self::assertTrue($result->isFailure());
        self::assertStringStartsWith($message . "\n" . PathNormalizer::forDisplay($this->path) . ': ' . $reason, $result->getMessage());
        self::assertStringNotContainsString('the system gave no reason', $result->getMessage());
    }
}
