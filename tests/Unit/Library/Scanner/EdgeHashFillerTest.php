<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Scanner\EdgeHashFill;
use App\Library\Scanner\EdgeHashFiller;
use App\Library\Scanner\EdgeHashProcessor;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * An empty edge hash is written only for a file that matches its row on both sides of the read.
 */
final class EdgeHashFillerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $file;
    private int $size;
    private int $mtime;
    private SpyLogger $logger;

    /** @var list<array{int, int, int, string}> */
    private array $written = [];

    protected function setUp(): void
    {
        $this->file = $this->createTemporaryDirectory('edge-hash-fill') . '/Movie.mkv';
        file_put_contents($this->file, 'the bytes');
        $this->size = (int) filesize($this->file);
        $this->mtime = (int) filemtime($this->file);
        $this->logger = new SpyLogger();
    }

    public function testAFileThatMatchesItsRowIsHashedAndWritten(): void
    {
        $outcome = $this->filler(static fn(): Result => Result::successWithString('hash'))
            ->fill(7, $this->file, $this->size, $this->mtime);

        self::assertSame(EdgeHashFill::Filled, $outcome);
        self::assertSame([[7, $this->size, $this->mtime, 'hash']], $this->written);
    }

    /** A file that already differs from its row is not read. */
    public function testAFileThatNoLongerMatchesItsRowIsNotRead(): void
    {
        $outcome = $this->filler(static fn(): Result => self::fail('The file was read.'))
            ->fill(7, $this->file, $this->size, $this->mtime - 1);

        self::assertSame(EdgeHashFill::Changed, $outcome);
        self::assertSame([], $this->written);
    }

    /** The hash of a file replaced while it was read belongs to neither version, so it is dropped. */
    public function testAFileReplacedDuringTheReadIsNotWritten(): void
    {
        $outcome = $this->filler(function (): Result {
            file_put_contents($this->file, 'other bytes, longer');

            return Result::successWithString('hash');
        })->fill(7, $this->file, $this->size, $this->mtime);

        self::assertSame(EdgeHashFill::Changed, $outcome);
        self::assertSame([], $this->written);
    }

    public function testAFileRemovedDuringTheReadIsChanged(): void
    {
        $outcome = $this->filler(function (): Result {
            unlink($this->file);

            return Result::fileSystemFailure('gone', LogLevel::Warning);
        })->fill(7, $this->file, $this->size, $this->mtime);

        self::assertSame(EdgeHashFill::Changed, $outcome);
    }

    /** The same file fails at every scan, so its line stays below the Events page and the normal log. */
    public function testAFileThatCannotBeReadStaysEmptyAndIsLoggedAtDebug(): void
    {
        $outcome = $this->filler(static fn(): Result => Result::fileSystemFailure('Failed to open file for edge hash', LogLevel::Warning))
            ->fill(7, $this->file, $this->size, $this->mtime);

        self::assertSame(EdgeHashFill::Unreadable, $outcome);
        self::assertSame([], $this->written);
        self::assertCount(1, $this->logger->messagesAt(LogLevel::Debug));
        foreach ([LogLevel::Notice, LogLevel::Warning, LogLevel::Error] as $level) {
            self::assertSame([], $this->logger->messagesAt($level));
        }
    }

    /** A row another writer filled or retired first is left as it is. */
    public function testARowThatIsNoLongerEmptyIsNotWritten(): void
    {
        $outcome = $this->filler(static fn(): Result => Result::successWithString('hash'), Result::successWithInt(0))
            ->fill(7, $this->file, $this->size, $this->mtime);

        self::assertSame(EdgeHashFill::NotWritten, $outcome);
    }

    public function testAFailedWriteLeavesTheRowEmptyAndIsLogged(): void
    {
        $outcome = $this->filler(static fn(): Result => Result::successWithString('hash'), Result::databaseFailure('locked'))
            ->fill(7, $this->file, $this->size, $this->mtime);

        self::assertSame(EdgeHashFill::NotWritten, $outcome);
        self::assertNotSame([], $this->logger->messagesAt(LogLevel::Error));
    }

    /**
     * @param \Closure(): Result<string> $read
     * @param Result<int>|null $write What the repository answers, one row written when null.
     */
    private function filler(\Closure $read, ?Result $write = null): EdgeHashFiller
    {
        $processor = self::createStub(EdgeHashProcessor::class);
        $processor->method('calculate')->willReturnCallback($read);
        $repository = self::createStub(MediaFileLifecycleRepository::class);
        $repository->method('fillEmptyEdgeHash')->willReturnCallback(
            function (int $id, int $size, int $mtime, string $hash) use ($write): Result {
                $this->written[] = [$id, $size, $mtime, $hash];

                return $write ?? Result::successWithInt(1);
            },
        );

        return new EdgeHashFiller($processor, $repository, new ResultHandler($this->logger));
    }
}
