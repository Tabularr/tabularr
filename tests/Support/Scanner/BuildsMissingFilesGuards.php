<?php

declare(strict_types=1);

namespace Tests\Support\Scanner;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Core\Models\Result;
use App\Library\Cleanup\BulkDeletionGuard;
use App\Library\Cleanup\MissingFilesGuard;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Files\RecentlyMissingFileRepository;

/** Builds the guard over a scan's missing files for a test with no database. */
trait BuildsMissingFilesGuards
{
    /**
     * A guard set to `$percent`, over a library where no scan has marked a file missing lately.
     *
     * @param (\Closure(): int)|null $stillMissing Asked for the files automatic scans marked instead.
     * @param array<string, mixed> $state What the guard remembers.
     * @param (\Closure(array<mixed>): void)|null $onStore Given what the guard stores.
     * @param (\Closure(): int)|null $markedMeanwhile Asked for the files another scan marked since the judgment.
     */
    private static function missingFilesGuardAt(int $percent, MediaFileScopeRepository $scope, ?\Closure $stillMissing = null, array $state = [], ?\Closure $markedMeanwhile = null, ?\Closure $onStore = null): MissingFilesGuard
    {
        $stillMissing ??= static fn(): int => 0;
        $markedMeanwhile ??= static fn(): int => 0;
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturn($percent);
        $recent = self::createStub(RecentlyMissingFileRepository::class);
        $recent->method('countDeletedBetween')->willReturnCallback(static fn(): Result => Result::successWithInt($stillMissing()));
        $recent->method('countMarkedSince')->willReturnCallback(static fn(): Result => Result::successWithInt($markedMeanwhile()));
        $recent->method('countStillMissing')->willReturnCallback(static fn(): Result => Result::successWithInt($stillMissing()));
        $recent->method('countLiveAmong')->willReturnCallback(static fn(array $paths): Result => Result::successWithInt(count($paths)));
        $recent->method('anyMissingAt')->willReturn(Result::successWithBool(false));
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturn(Result::successWithArray(['value' => $state]));
        $settings->method('upsertJson')->willReturnCallback(static function (string $key, array $value) use ($onStore): Result {
            $onStore !== null && $onStore($value);

            return Result::successWithBool(true);
        });

        return new MissingFilesGuard(new BulkDeletionGuard($config), $scope, $recent, $settings);
    }
}
