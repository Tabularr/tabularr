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
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolPaths;

final class AbstractMetadataProviderTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testMissingFileExceptionFromCacheLookupBecomesFailureResult(): void
    {
        $logger = self::createStub(LoggerInterface::class);
        $cache = self::createStub(MkvMergeMetadataCache::class);
        $cache->method('getCache')->willReturnCallback(static function (TaskRunFile $item): Result {
            $item->getModifiedTime();
            return Result::successWithArray([]);
        });
        $provider = new MkvMergeProvider(
            self::createStub(Config::class),
            $logger,
            new ResultHandler($logger),
            $cache,
            self::createStub(CommandRunner::class),
            ToolPaths::offPath(),
            FixedWritePolicy::readAndWrite(),
        );
        $missingPath = $this->createTemporaryDirectory('missing-metadata-provider') . '/missing-metadata-provider.mkv';
        $item = new TaskRunFile($missingPath);

        $result = $provider->getMetadataResult($item);

        self::assertTrue($result->isFileNotFoundFailure());
        self::assertStringContainsString('Metadata source is unavailable', $result->getMessage());
    }

    public function testMkvMergeJsonIsParsedAndCachedWithoutDebugLogging(): void
    {
        $path = $this->createTemporaryDirectory('mkvmerge-provider') . '/movie.mkv';
        file_put_contents($path, 'x');
        $logger = self::createStub(LoggerInterface::class);
        $cache = $this->createMock(MkvMergeMetadataCache::class);
        $cache->method('getCache')->willReturn(Result::successWithArray([]));
        $cache->expects(self::once())->method('add')
            ->with(self::anything(), '{"tracks":[]}')
            ->willReturn(Result::successWithInt(1));
        $runner = $this->createMock(CommandRunner::class);
        $runner->expects(self::once())->method('run')
            ->with(self::callback(static fn(CommandLine $command): bool => $command->argv() === ['mkvmerge', '-J', $path]), null, false)
            ->willReturn(Result::success());
        $runner->method('output')->willReturn('{"tracks":[]}');
        $provider = new MkvMergeProvider(
            self::createStub(Config::class),
            $logger,
            new ResultHandler($logger),
            $cache,
            $runner,
            ToolPaths::offPath(),
            FixedWritePolicy::readAndWrite(),
        );

        $result = $provider->getMetadataResult(new TaskRunFile($path));

        self::assertTrue($result->isSuccess());
        self::assertSame(['tracks' => []], $result->getValue());
    }
}
