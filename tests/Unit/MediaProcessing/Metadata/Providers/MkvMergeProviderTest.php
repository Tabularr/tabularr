<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Metadata\Providers;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Metadata\Cache\MkvMergeMetadataCache;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolPaths;

/** Exercises fresh and cached metadata reads through fake command runners. */
final class MkvMergeProviderTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @return iterable<string, array{string}> */
    public static function invalidFreshJson(): iterable
    {
        yield 'syntax' => ['{'];
        yield 'empty' => [''];
        yield 'null' => ['null'];
        yield 'number' => ['42'];
        yield 'string' => ['"tracks"'];
    }

    #[DataProvider('invalidFreshJson')]
    public function testFreshReadsRejectInvalidJsonAndNonArrays(string $output): void
    {
        $result = $this->freshProvider($output)->readFresh('Movie 100%!.mkv');
        self::assertTrue($result->isInvalidJsonFailure());
    }

    public function testFreshReadPreservesLargeIntegerIdsAndBypassesTheCache(): void
    {
        $result = $this->freshProvider('{"tracks":[{"id":192495909934631237034160732006261390238}]}')->readFresh('Movie 100%!.mkv');
        self::assertTrue($result->isSuccess());
        self::assertSame(['tracks' => [['id' => '192495909934631237034160732006261390238']]], $result->getValue());
    }

    public function testFreshCommandFailureRetainsTheCauseAndIdentifyError(): void
    {
        $failure = Result::commandFailure('exit 2');
        $result = $this->freshProvider('{"errors":["Cannot open container"]}', $failure)->readFresh('Movie 100%!.mkv');
        self::assertTrue($result->isCommandFailure());
        self::assertSame($failure, $result->getCause());
        self::assertStringContainsString('Cannot open container', $result->getMessage());
    }

    public function testEmptyCommandOutputFailsBeforeCacheWrite(): void
    {
        $path = $this->createTemporaryFile('metadata-empty', 'movie.mkv');
        $logger = self::createStub(LoggerInterface::class);
        $cache = $this->createMock(MkvMergeMetadataCache::class);
        $cache->method('getCache')->willReturn(Result::successWithArray([]));
        $cache->expects(self::never())->method('add');
        $runner = $this->createMock(CommandRunner::class);
        $runner->expects(self::once())->method('run')->willReturn(Result::success());
        $runner->method('output')->willReturn('');
        $provider = new MkvMergeProvider(self::createStub(Config::class), $logger, new ResultHandler($logger), $cache, $runner, ToolPaths::offPath(), FixedWritePolicy::readAndWrite());
        self::assertTrue($provider->getMetadataResult(new TaskRunFile($path))->isCommandFailure());
    }

    public function testCachedReadCorrectsFutureTimestampBeforeLookup(): void
    {
        $path = $this->createTemporaryFile('metadata-future-read', 'movie.mkv');
        touch($path, time() + 3600);
        $before = time();
        $logger = self::createStub(LoggerInterface::class);
        $cache = $this->createMock(MkvMergeMetadataCache::class);
        $cache->expects(self::once())->method('getCache')->willReturnCallback(static function (TaskRunFile $file) use ($before): Result {
            self::assertGreaterThanOrEqual($before, $file->getModifiedTime());
            self::assertLessThanOrEqual(time(), $file->getModifiedTime());
            return Result::successWithArray(['modified' => $file->getModifiedTime(), 'json' => '{"tracks":[]}']);
        });
        $runner = $this->createMock(CommandRunner::class);
        $runner->expects(self::never())->method('run');
        $provider = new MkvMergeProvider(self::createStub(Config::class), $logger, new ResultHandler($logger), $cache, $runner, ToolPaths::offPath(), FixedWritePolicy::readAndWrite());
        $result = $provider->getMetadataResult(new TaskRunFile($path));
        self::assertTrue($result->isSuccess());
        self::assertSame(['tracks' => []], $result->getValue());
    }

    /** @param Result<null>|null $commandResult */
    private function freshProvider(string $output, ?Result $commandResult = null): MkvMergeProvider
    {
        $logger = self::createStub(LoggerInterface::class);
        $cache = $this->createMock(MkvMergeMetadataCache::class);
        $cache->expects(self::never())->method('getCache');
        $cache->expects(self::never())->method('add');
        $runner = $this->createMock(CommandRunner::class);
        $runner->expects(self::once())->method('run')
            ->with(self::callback(static fn(CommandLine $command): bool => $command->argv() === ['mkvmerge', '-J', 'Movie 100%!.mkv']))
            ->willReturn($commandResult ?? Result::success());
        $runner->method('output')->willReturn($output);
        return new MkvMergeProvider(self::createStub(Config::class), $logger, new ResultHandler($logger), $cache, $runner, ToolPaths::offPath(), FixedWritePolicy::readAndWrite());
    }
}
