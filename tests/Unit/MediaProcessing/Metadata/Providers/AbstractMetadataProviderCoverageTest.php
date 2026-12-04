<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Metadata\Providers;

use App\Config\Config;
use App\Core\Files\WritePolicy;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Metadata\Cache\MkvMergeMetadataCache;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Json\JsonErrorText;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolPaths;

final class AbstractMetadataProviderCoverageTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @return iterable<string, array{string}> */
    public static function invalidJson(): iterable
    {
        yield 'truncated recording' => [(string) file_get_contents(__DIR__ . '/../../../../Fixtures/AdversarialParserInput/mediainfo/truncated.json')];
        yield 'null' => ['null'];
        yield 'scalar' => ['42'];
        yield 'empty object' => ['{}'];
        yield 'empty list' => ['[]'];
    }

    #[DataProvider('invalidJson')]
    public function testInvalidCachedJsonReturnsTypedFailure(string $json): void
    {
        [$provider, $file] = $this->cachedProvider($json);
        self::assertTrue($provider->getMetadataResult($file)->isInvalidJsonFailure());
    }

    public function testLegacyApiReturnsParsedCacheAndPreservesLargeIntegers(): void
    {
        [$provider, $file] = $this->cachedProvider('{"id":192495909934631237034160732006261390238,"duration":"12,018"}');
        self::assertSame(['id' => '192495909934631237034160732006261390238', 'duration' => '12,018'], $provider->getMetadata($file));
    }

    public function testLegacyApiLogsInvalidJsonBeforeReturningEmpty(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('log')->with(self::anything(), JsonErrorText::of('{'), self::anything(), self::anything(), self::anything());
        [$provider, $file] = $this->cachedProvider('{', $logger);
        self::assertSame([], $provider->getMetadata($file));
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function cacheStates(): iterable
    {
        yield 'current' => [true, true];
        yield 'stale' => [false, false];
    }

    #[DataProvider('cacheStates')]
    public function testCacheRequiresMatchingSourceTimestamp(bool $current, bool $expected): void
    {
        [$provider, $file] = $this->cachedProvider('{"tracks":[]}', current: $current);
        self::assertSame($expected, $provider->hasCache($file));
    }

    public function testDatabaseFailureFallsThroughAndCommandFailureKeepsItsSubtype(): void
    {
        $path = $this->createTemporaryFile('provider-failure', 'movie.mkv');
        $logger = self::createStub(LoggerInterface::class);
        $cache = self::createStub(MkvMergeMetadataCache::class);
        $cache->method('getCache')->willReturn(Result::databaseFailure('cache unavailable'));
        $runner = $this->createMock(CommandRunner::class);
        $runner->expects(self::once())->method('run')->willReturn(Result::commandFailure('early exit'));
        $runner->method('output')->willReturn('garbage');
        $provider = new MkvMergeProvider(self::createStub(Config::class), $logger, new ResultHandler($logger), $cache, $runner, ToolPaths::offPath(), FixedWritePolicy::readAndWrite());
        self::assertTrue($provider->getMetadataResult(new TaskRunFile($path))->isCommandFailure());
    }

    public function testFutureTimestampIsCorrectedBeforeCacheLookup(): void
    {
        $path = $this->createTemporaryFile('provider-future', 'movie.mkv');
        touch($path, time() + 3600);
        [$provider] = $this->cachedProvider('{"tracks":[]}');
        $before = time();
        $provider->checkAndCorrectFileDate($path);
        clearstatcache(true, $path);
        self::assertTrue(filemtime($path) >= $before && filemtime($path) <= time());
    }

    /** Another account's file keeps its date, and the run reads it all the same. */
    public function testAFutureTimestampThatCannotBeSetStays(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('An account may set the time of its own read-only file here.');
        }
        $path = $this->createTemporaryFile('provider-future-readonly', 'movie.mkv');
        $future = time() + 3600;
        touch($path, $future);
        chmod($path, 0444);
        [$provider] = $this->cachedProvider('{"tracks":[]}');

        $provider->checkAndCorrectFileDate($path);

        chmod($path, 0666);
        clearstatcache(true, $path);
        self::assertSame($future, filemtime($path));
    }


    /** A file the app may not edit where it stands keeps its date, because touch() reaches the file a link names. */
    public function testAFutureTimestampTheWritePolicyRefusesStays(): void
    {
        $path = $this->createTemporaryFile('provider-future-refused', 'movie.mkv');
        $future = time() + 3600;
        touch($path, $future);
        [$provider] = $this->cachedProvider('{"tracks":[]}', writePolicy: FixedWritePolicy::globallyReadOnly());

        $provider->checkAndCorrectFileDate($path);

        clearstatcache(true, $path);
        self::assertSame($future, filemtime($path));
    }

    /** @return array{MkvMergeProvider, TaskRunFile} */
    private function cachedProvider(string $json, ?LoggerInterface $logger = null, bool $current = true, ?WritePolicy $writePolicy = null): array
    {
        $path = $this->createTemporaryFile('provider-cache', 'movie.mkv');
        $file = new TaskRunFile($path);
        $logger ??= self::createStub(LoggerInterface::class);
        $cache = self::createStub(MkvMergeMetadataCache::class);
        $cache->method('getCache')->willReturn(Result::successWithArray(['modified' => $file->getModifiedTime() + ($current ? 0 : 1), 'json' => $json]));
        $runner = $this->createMock(CommandRunner::class);
        $runner->expects(self::never())->method('run');
        return [new MkvMergeProvider(self::createStub(Config::class), $logger, new ResultHandler($logger), $cache, $runner, ToolPaths::offPath(), $writePolicy ?? FixedWritePolicy::readAndWrite()), $file];
    }
}
