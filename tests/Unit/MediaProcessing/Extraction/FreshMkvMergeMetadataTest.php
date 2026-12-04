<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Extraction;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Metadata\Cache\MkvMergeMetadataCache;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolPaths;

/** Confirms extraction probes bypass cache reuse and leave source timestamps untouched. */
final class FreshMkvMergeMetadataTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testFreshProbeReadsCurrentFileWithoutChangingFutureTimestamp(): void
    {
        $path = $this->createTemporaryFile('fresh-probe', 'Movie 100%!.mkv');
        $mtime = time() + 86400;
        touch($path, $mtime);
        $runner = $this->createMock(CommandRunner::class);
        $runner->expects(self::once())->method('run')->with(self::callback(static fn(CommandLine $command): bool => $command->argv() === ['mkvmerge', '-J', $path]))->willReturn(Result::success());
        $runner->method('output')->willReturn('{"tracks":[]}');
        $cache = $this->createMock(MkvMergeMetadataCache::class);
        $cache->expects(self::never())->method('getCache');
        $cache->expects(self::never())->method('add');
        $provider = new MkvMergeProvider(self::createStub(Config::class), self::createStub(LoggerInterface::class), self::createStub(ResultHandler::class), $cache, $runner, ToolPaths::offPath(), FixedWritePolicy::readAndWrite());
        $result = $provider->readFresh($path);
        self::assertTrue($result->isSuccess());
        self::assertSame(['tracks' => []], $result->getValue());
        clearstatcache(true, $path);
        self::assertSame($mtime, filemtime($path));
    }
}
