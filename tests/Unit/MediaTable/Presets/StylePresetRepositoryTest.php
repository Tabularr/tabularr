<?php

declare(strict_types=1);

namespace Tests\Unit\MediaTable\Presets;

use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaTable\Presets\StylePresetRepository;
use App\MediaTable\Presets\UiPresetRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `StylePresetRepository` had no test at all. Mutation testing reported every one of
 * its mutants uncovered.
 *
 * It is thin, and that is exactly why the missing test matters: the whole class *is* the
 * cache contract. Production runs FrankenPHP worker mode, so a style preset saved on one
 * worker stays invisible to the others until the `STYLE_PRESETS` namespace version is
 * bumped, and a read that skips the cache is a query on a hot path. Neither side had
 * anything holding it, so each bump could be deleted individually with the suite green.
 */
final class StylePresetRepositoryTest extends TestCase
{
    /** Reads go through the cache, under the style-preset namespace, not straight to SQL. */
    public function testReadsGoThroughTheStylePresetCacheNamespace(): void
    {
        $loaded = Result::successWithArray(['presets' => []], 'loaded');

        $inner = $this->createMock(UiPresetRepository::class);
        $inner->expects($this->once())->method('getStylePresets')->willReturn($loaded);

        $cache = $this->createMock(VersionedCache::class);
        $cache->expects($this->once())
            ->method('get')
            ->with(CacheNamespace::STYLE_PRESETS, 'state')
            // Run the loader, so the delegation is proven rather than just the call shape.
            ->willReturnCallback(static fn(string $ns, string $key, callable $loader): mixed => $loader());

        $repo = new StylePresetRepository($inner, $cache, self::createStub(ResultHandler::class));

        $result = $repo->getStylePresets();
        $this->assertTrue($result->isSuccess());
        $this->assertSame(['presets' => []], $result->getValue());
    }

    /** @return array<string, array{0: string, 1: non-empty-string}> */
    public static function writeMethods(): array
    {
        return [
            'save'      => ['save', 'saveStylePreset'],
            'duplicate' => ['duplicate', 'duplicateStylePreset'],
            'delete'    => ['delete', 'deleteStylePreset'],
            'hide'      => ['hide', 'setStylePresetHidden'],
        ];
    }

    /**
     * Every write bumps the namespace. Without the bump, the worker that wrote the
     * preset is the only one that can see it for as long as its cached copy lives.
     *
     * @param non-empty-string $innerMethod
     */
    #[DataProvider('writeMethods')]
    public function testEveryWriteBumpsTheCacheAndReturnsTheWritesOwnResult(string $verb, string $innerMethod): void
    {
        $written = Result::successWithArray(['id' => 'p1'], 'written');

        $inner = $this->createMock(UiPresetRepository::class);
        $inner->expects($this->once())->method($innerMethod)->willReturn($written);

        $cache = $this->createMock(VersionedCache::class);
        $cache->expects($this->once())
            ->method('bump')
            ->with(CacheNamespace::STYLE_PRESETS)
            ->willReturn(Result::success('bumped', LogLevel::Debug));

        $repo = new StylePresetRepository($inner, $cache, self::createStub(ResultHandler::class));

        $result = match ($verb) {
            'save'      => $repo->saveStylePreset('Neon', ['color' => 'blue']),
            'duplicate' => $repo->duplicateStylePreset('p1'),
            'hide'      => $repo->setStylePresetHidden('p1', true),
            default     => $repo->deleteStylePreset('p1'),
        };

        $this->assertTrue($result->isSuccess());
        $this->assertSame(['id' => 'p1'], $result->getValue(), "the write's own Result comes back, not the bump's");
    }

    /**
     * A failing write still bumps. It may have partially landed, and a stale cache is
     * the worse of the two failures. And the failure still reaches the caller.
     */
    public function testAFailedWriteStillBumpsAndStillReportsTheFailure(): void
    {
        $inner = self::createStub(UiPresetRepository::class);
        $inner->method('saveStylePreset')->willReturn(Result::databaseFailure('preset write failed'));

        $cache = $this->createMock(VersionedCache::class);
        $cache->expects($this->once())->method('bump')->willReturn(Result::success('bumped', LogLevel::Debug));

        $repo = new StylePresetRepository($inner, $cache, self::createStub(ResultHandler::class));

        $result = $repo->saveStylePreset('Neon', []);
        $this->assertFalse($result->isSuccess());
        $this->assertSame('preset write failed', $result->getMessage());
    }

    /**
     * The bump is best-effort and must never fail the write. But its Result is still
     * logged, because in this codebase every Result is logged before it dies.
     */
    public function testAFailingBumpIsLoggedAndNeverFailsTheWrite(): void
    {
        $bumpFailure = Result::databaseFailure('cache version write failed');

        $inner = self::createStub(UiPresetRepository::class);
        $inner->method('deleteStylePreset')->willReturn(Result::successWithArray([], 'deleted'));

        $cache = self::createStub(VersionedCache::class);
        $cache->method('bump')->willReturn($bumpFailure);

        $handler = $this->createMock(ResultHandler::class);
        $handler->expects($this->once())->method('log')->with($bumpFailure);

        $result = (new StylePresetRepository($inner, $cache, $handler))->deleteStylePreset('p1');
        $this->assertTrue($result->isSuccess(), 'a best-effort bump failure does not fail the delete');
    }

    /** `bumpCache()` is public too, for callers that write presets another way (import). */
    public function testBumpCacheIsCallableOnItsOwn(): void
    {
        $cache = $this->createMock(VersionedCache::class);
        $cache->expects($this->once())
            ->method('bump')
            ->with(CacheNamespace::STYLE_PRESETS)
            ->willReturn(Result::success('bumped', LogLevel::Debug));

        $repo = new StylePresetRepository(
            self::createStub(UiPresetRepository::class),
            $cache,
            self::createStub(ResultHandler::class),
        );

        $repo->bumpCache();
    }
}
