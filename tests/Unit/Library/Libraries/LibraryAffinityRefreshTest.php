<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Libraries;

use App\Config\AppSettingsRepository;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryAffinityRefresh;
use App\Library\Libraries\LibraryRepository;
use PHPUnit\Framework\TestCase;

/** A scan launch recomputes the file library affinity only after a library path moved. */
final class LibraryAffinityRefreshTest extends TestCase
{
    private const array PATHS = [['library_id' => 1, 'path' => '/media/movies'], ['library_id' => 2, 'path' => '/media/tv']];

    /** @var array<string, string> the app_settings rows the stub holds */
    private array $stored = [];
    private int $recomputes = 0;

    public function testTheFirstLaunchRecomputesAndTheNextSkips(): void
    {
        $first = $this->refresh(self::PATHS)->recomputeIfPathsMoved();
        $second = $this->refresh(self::PATHS)->recomputeIfPathsMoved();

        self::assertTrue($first->isSuccess());
        self::assertArrayHasKey(LibraryAffinityRefresh::STAMP_KEY, $this->stored);
        self::assertTrue($second->isNoOp());
        self::assertSame(1, $this->recomputes);
    }

    public function testAMovedPathRecomputesAgain(): void
    {
        self::assertTrue($this->refresh(self::PATHS)->recomputeIfPathsMoved()->isSuccess());
        $moved = [self::PATHS[0], ['library_id' => 3, 'path' => '/media/tv']];

        $result = $this->refresh($moved)->recomputeIfPathsMoved();

        self::assertTrue($result->isSuccess());
        self::assertSame(2, $this->recomputes);
    }

    /** A failed recompute leaves the stamp alone, so the next launch tries again. */
    public function testAFailedRecomputeKeepsNoStamp(): void
    {
        $result = $this->refresh(self::PATHS, Result::databaseFailure('locked'))->recomputeIfPathsMoved();

        self::assertTrue($result->isDatabaseFailure());
        self::assertSame([], $this->stored);
    }

    public function testAFailedPathReadRefusesBeforeAnyRecompute(): void
    {
        $result = $this->refresh(Result::databaseFailure('no table'))->recomputeIfPathsMoved();

        self::assertTrue($result->isDatabaseFailure());
        self::assertSame(0, $this->recomputes);
    }

    /**
     * @param list<array{library_id: int, path: string}>|Result<mixed> $paths
     * @param Result<mixed>|null $recompute
     */
    private function refresh(array|Result $paths, ?Result $recompute = null): LibraryAffinityRefresh
    {
        $libraries = self::createStub(LibraryRepository::class);
        $libraries->method('affinityInputs')->willReturnCallback(
            static fn(): Result => $paths instanceof Result ? $paths : Result::successWithArray($paths),
        );
        $libraries->method('recomputeMediaFileLibraryAffinity')->willReturnCallback(function () use ($recompute): Result {
            $this->recomputes++;

            return $recompute ?? Result::successWithArray(['updated_rows' => 0]);
        });
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturnCallback(
            fn(string $key): Result => Result::successWithArray(isset($this->stored[$key]) ? ['key' => $key, 'value' => $this->stored[$key]] : []),
        );
        $settings->method('upsertRaw')->willReturnCallback(function (string $key, string $value): Result {
            $this->stored[$key] = $value;

            return Result::successWithBool(true);
        });

        return new LibraryAffinityRefresh($libraries, $settings, new ResultHandler(self::createStub(LoggerInterface::class)));
    }
}
